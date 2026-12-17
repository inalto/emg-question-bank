//! The Rust API must answer exactly like the Laravel application.
//!
//! `parity.json` is recorded by `node scripts/prepare.mjs` from the Laravel app (every question's
//! public view, one scored submission per question, the browser filters, detail views, error
//! cases) against the same SQLite file that is bundled with the desktop app.

use std::path::PathBuf;

use emgbank::bank::{score, Bank};
use serde_json::Value;

fn dir() -> PathBuf {
    PathBuf::from(env!("CARGO_MANIFEST_DIR"))
}

fn open() -> Bank {
    let db = dir().join("resources").join("bank.sqlite");
    Bank::open(&db).unwrap_or_else(|e| panic!("cannot open {} ({e}) — run `node scripts/prepare.mjs` first", db.display()))
}

fn fixture() -> Vec<Value> {
    let p = dir().join("tests").join("parity.json");
    let text = std::fs::read_to_string(&p).unwrap_or_else(|e| panic!("cannot read {} ({e}) — run `node scripts/prepare.mjs` first", p.display()));
    let v: Value = serde_json::from_str(&text).expect("parity.json is valid JSON");
    v["cases"].as_array().expect("cases").clone()
}

/// First difference between two JSON values, as a path, for readable failures.
fn diff(a: &Value, b: &Value, path: &str) -> Option<String> {
    match (a, b) {
        (Value::Object(x), Value::Object(y)) => {
            for k in x.keys().chain(y.keys()) {
                match (x.get(k), y.get(k)) {
                    (Some(p), Some(q)) => {
                        if let Some(d) = diff(p, q, &format!("{path}.{k}")) {
                            return Some(d);
                        }
                    }
                    (p, q) => return Some(format!("{path}.{k}: expected {p:?}, got {q:?}")),
                }
            }
            None
        }
        (Value::Array(x), Value::Array(y)) => {
            if x.len() != y.len() {
                return Some(format!("{path}: expected {} items, got {}", x.len(), y.len()));
            }
            x.iter().zip(y).enumerate().find_map(|(i, (p, q))| diff(p, q, &format!("{path}[{i}]")))
        }
        (Value::Number(x), Value::Number(y)) if x.as_f64() == y.as_f64() => None,
        _ if a == b => None,
        _ => Some(format!("{path}: expected {a}, got {b}")),
    }
}

#[test]
fn answers_like_the_laravel_application() {
    let bank = open();
    let cases = fixture();
    assert!(cases.len() > 250, "fixture looks truncated: {} cases", cases.len());
    let (mut ok, mut errors) = (0, 0);
    for c in &cases {
        let path = c["path"].as_str().unwrap();
        let body = if c["body"].is_null() { None } else { Some(&c["body"]) };
        let want_status = c["status"].as_u64().unwrap() as u16;
        match bank.handle(path, body) {
            Ok(got) => {
                assert_eq!(want_status, 200, "{path} {}: Laravel answered {want_status}, Rust answered 200", c["body"]);
                if let Some(d) = diff(&c["response"], &got, "") {
                    panic!("{path} {}\n  differs at {d}", c["body"].to_string().chars().take(300).collect::<String>());
                }
                ok += 1;
            }
            Err(e) => {
                assert_eq!(want_status, e.status, "{path} {}: Laravel answered {want_status}, Rust answered {} ({})", c["body"], e.status, e.message);
                errors += 1;
            }
        }
    }
    assert!(ok > 250 && errors >= 3, "ok {ok}, errors {errors}");
}

#[test]
fn answers_never_leak_before_submission() {
    let bank = open();
    let index = bank.handle("/index", None).unwrap();
    let ids: Vec<Value> = index["questions"].as_array().unwrap().iter().map(|q| q["id"].clone()).collect();
    assert_eq!(ids.len() as u64, index["count"].as_u64().unwrap());
    let mut seen = 0;
    for chunk in ids.chunks(500) {
        let r = bank.handle("/questions", Some(&serde_json::json!({ "ids": chunk }))).unwrap();
        assert!(r["missing"].as_array().unwrap().is_empty());
        seen += r["questions"].as_array().unwrap().len();
        let text = r.to_string();
        for needle in ["training_answer", "medically_supported", "correct_option", "answer_explanation", "source_answer_summary", "original_answer_indications", "marked_original_labels", "\"explanation\""] {
            assert!(!text.contains(needle), "public view contains {needle}");
        }
    }
    assert_eq!(seen, ids.len(), "every question is served");
    let plain = bank.handle("/question/Q-000001", None).unwrap();
    assert!(plain["reveal"].is_null());
    assert!(!plain.to_string().contains("correct_option_ids"));
    assert!(bank.handle("/question/Q-000001?reveal=1", None).unwrap()["reveal"]["correct_option_ids"].is_array());
}

#[test]
fn scoring_is_by_option_id_and_independent_of_order() {
    let q = serde_json::json!({
        "scoring_tier": "trusted",
        "options_with_stable_ids": [{"id": "o1"}, {"id": "o2"}, {"id": "o3"}, {"id": "o4"}],
        "training_answer_option_ids": ["o2", "o4"],
    });
    let s = |sel: &[&str]| score(&q, &sel.iter().map(|x| x.to_string()).collect::<Vec<_>>());
    assert_eq!(s(&["o4", "o2"]).correct, Some(true));
    assert_eq!(s(&["o2", "o4", "o2"]).correct, Some(true));
    assert_eq!(s(&["o2"]).correct, Some(false));
    assert_eq!(s(&["o2", "o4", "o1"]).correct, Some(false));
    assert_eq!(s(&[]).correct, Some(false));
    assert_eq!(s(&["o2", "o4", "o99"]).correct, Some(true), "unknown ids are ignored");
    let mut unscorable = q.clone();
    unscorable["scoring_tier"] = "unscorable".into();
    let r = score(&unscorable, &["o1".to_string()]);
    assert!(!r.scorable && r.correct.is_none(), "never marked wrong without a usable answer");
    let mut nokey = q.clone();
    nokey["training_answer_option_ids"] = serde_json::json!([]);
    assert!(score(&nokey, &["o1".to_string()]).correct.is_none());
}

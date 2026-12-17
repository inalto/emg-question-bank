//! Read-only API over the question bank, a port of the Laravel `BankController`.
//!
//! The desktop app ships the SQLite file produced by `php artisan bank:import`, so both
//! applications read exactly the same data. `tests/parity.rs` replays requests recorded from
//! the Laravel application and requires identical JSON.
//!
//! As in the web version, answers are never returned before a submission: `/questions` gives
//! stems and options only; `/answer` scores by stable option IDs (independent of the order in
//! which the options were displayed) and only then reveals the answer.

use std::collections::HashMap;
use std::path::Path;

use rusqlite::types::{Value as Sql, ValueRef};
use rusqlite::{params_from_iter, Connection, OpenFlags};
use serde_json::{json, Map, Value};

const APP_NAME: &str = "EndoMet & Gastro";
const MIN_ATTEMPTS_FOR_RANKING: i64 = 5;

#[derive(Debug)]
pub struct ApiError {
    pub status: u16,
    pub message: String,
}

impl ApiError {
    fn new(status: u16, message: &str) -> Self {
        Self { status, message: message.to_string() }
    }
}

impl From<rusqlite::Error> for ApiError {
    fn from(e: rusqlite::Error) -> Self {
        Self { status: 500, message: format!("database error: {e}") }
    }
}

type Res<T> = Result<T, ApiError>;
type Row = Map<String, Value>;

pub struct Bank {
    conn: Connection,
}

impl Bank {
    pub fn open(path: &Path) -> rusqlite::Result<Self> {
        let conn = Connection::open_with_flags(path, OpenFlags::SQLITE_OPEN_READ_ONLY | OpenFlags::SQLITE_OPEN_NO_MUTEX)?;
        // fail early with a clear error if the file is not the expected database
        conn.query_row("select count(*) from questions", [], |r| r.get::<_, i64>(0))?;
        Ok(Self { conn })
    }

    /// `path` is the part after `/api`, e.g. `/meta`, `/question/Q-000001?reveal=1`.
    pub fn handle(&self, path: &str, body: Option<&Value>) -> Res<Value> {
        let (route, query) = match path.split_once('?') {
            Some((r, q)) => (r, q),
            None => (path, ""),
        };
        let empty = Value::Object(Map::new());
        let body = match body {
            Some(b) if b.is_object() => b,
            _ => &empty,
        };
        match route {
            "/meta" => self.meta(),
            "/index" => self.index(),
            "/questions" => self.questions(body),
            "/answer" => self.answer(body),
            "/browse" => self.browse(body),
            _ => match route.strip_prefix("/question/") {
                Some(id) if !id.is_empty() && !id.contains('/') => {
                    let reveal = query.split('&').filter_map(|kv| kv.split_once('=')).any(|(k, v)| k == "reveal" && truthy_str(v));
                    self.detail(&percent_decode(id), reveal)
                }
                _ => Err(ApiError::new(404, "Not found")),
            },
        }
    }

    // ---------- database helpers ----------

    fn rows(&self, sql: &str, params: &[Sql]) -> Res<Vec<Row>> {
        let mut stmt = self.conn.prepare(sql)?;
        let names: Vec<String> = stmt.column_names().iter().map(|s| s.to_string()).collect();
        let mut out = Vec::new();
        let mut rows = stmt.query(params_from_iter(params.iter()))?;
        while let Some(r) = rows.next()? {
            let mut m = Map::new();
            for (i, n) in names.iter().enumerate() {
                let v = match r.get_ref(i)? {
                    ValueRef::Null | ValueRef::Blob(_) => Value::Null,
                    ValueRef::Integer(x) => json!(x),
                    ValueRef::Real(x) => json!(x),
                    ValueRef::Text(t) => Value::String(String::from_utf8_lossy(t).into_owned()),
                };
                m.insert(n.clone(), v);
            }
            out.push(m);
        }
        Ok(out)
    }

    fn count(&self, sql: &str, params: &[Sql]) -> Res<i64> {
        Ok(self.conn.query_row(sql, params_from_iter(params.iter()), |r| r.get(0))?)
    }

    /// Full canonical records for the given ids, keyed by id.
    fn payloads(&self, ids: &[String]) -> Res<HashMap<String, Value>> {
        let mut out = HashMap::new();
        for chunk in ids.chunks(400) {
            let sql = format!("select id, payload from questions where id in ({})", placeholders(chunk.len()));
            let params: Vec<Sql> = chunk.iter().map(|s| Sql::Text(s.clone())).collect();
            for r in self.rows(&sql, &params)? {
                let id = str_of(&r["id"]).to_string();
                let payload: Value = serde_json::from_str(str_of(&r["payload"])).map_err(|e| ApiError { status: 500, message: format!("corrupt record {id}: {e}") })?;
                out.insert(id, payload);
            }
        }
        Ok(out)
    }

    // ---------- endpoints ----------

    /// Taxonomy, sources, bank statistics.
    fn meta(&self) -> Res<Value> {
        let mut meta: HashMap<String, String> = HashMap::new();
        for r in self.rows("select key, value from bank_meta", &[])? {
            meta.insert(str_of(&r["key"]).to_string(), str_of(&r["value"]).to_string());
        }
        let topics = self.rows("select * from topics order by position", &[])?;
        let subtopics = self.rows("select * from subtopics order by position", &[])?;
        let mut tree = Vec::new();
        for s in self.rows("select * from subjects order by position", &[])? {
            let mut ts = Vec::new();
            for t in topics.iter().filter(|t| t["subject_id"] == s["id"]) {
                let sts: Vec<Value> = subtopics.iter().filter(|st| st["topic_id"] == t["id"])
                    .map(|st| json!({"id": st["id"], "name": st["name"], "official": st["official"].as_i64().unwrap_or(0) != 0}))
                    .collect();
                ts.push(json!({"id": t["id"], "name": t["name"], "note": t["note"], "subtopics": sts}));
            }
            tree.push(json!({"id": s["id"], "name": s["name"], "official": s["official"].as_i64().unwrap_or(0) != 0, "topics": ts}));
        }
        let parse = |key: &str, default: Value| -> Value {
            meta.get(key).and_then(|v| serde_json::from_str(v).ok()).unwrap_or(default)
        };
        let tier = |t: &str| self.count("select count(*) from questions where scoring_tier = ?", &[Sql::Text(t.to_string())]);
        Ok(json!({
            "app": APP_NAME,
            "bank_version": meta.get("version"),
            "bank_generated": meta.get("generated"),
            "imported_at": meta.get("imported_at"),
            "statistics": parse("statistics", Value::Null),
            "notes": parse("notes", json!([])),
            "subjects": tree,
            "sources": self.rows("select * from sources order by id", &[])?,
            "import_issues": self.rows("select * from import_issues", &[])?,
            "min_attempts_for_ranking": MIN_ATTEMPTS_FOR_RANKING,
            "totals": {
                "archived": self.count("select count(*) from questions", &[])?,
                "trusted": tier("trusted")?,
                "provisional": tier("provisional")?,
                "unscorable": tier("unscorable")?,
                "self_assessed": tier("self_assessed")?,
            },
        }))
    }

    /// Compact index of EVERY canonical question (no stems, no answers).
    fn index(&self) -> Res<Value> {
        let mut tags: HashMap<String, Vec<Value>> = HashMap::new();
        for r in self.rows("select question_id, tag from question_tags where is_primary = 0 order by id", &[])? {
            tags.entry(str_of(&r["question_id"]).to_string()).or_default().push(r["tag"].clone());
        }
        let mut srcs: HashMap<String, Vec<Value>> = HashMap::new();
        for r in self.rows("select question_id, source_id from question_sources order by id", &[])? {
            srcs.entry(str_of(&r["question_id"]).to_string()).or_default().push(r["source_id"].clone());
        }
        let rows = self.rows(
            "select id, type, subject_id, topic_id, subtopic_id, scoring_tier, answer_status, completeness, shuffle_safety, \
             has_options, exam_sessions, occurrence_count, source_count, variant_group from questions order by position",
            &[],
        )?;
        let list: Vec<Value> = rows.iter().map(|q| {
            let id = str_of(&q["id"]);
            json!({
                "id": q["id"], "type": q["type"], "s": q["subject_id"], "t": q["topic_id"], "st": q["subtopic_id"],
                "x": tags.get(id).cloned().unwrap_or_default(), "tier": q["scoring_tier"], "status": q["answer_status"],
                "comp": q["completeness"], "opt": q["has_options"].as_i64().unwrap_or(0) != 0, "ses": q["exam_sessions"],
                "occ": q["occurrence_count"], "nsrc": q["source_count"], "vg": q["variant_group"],
                "src": srcs.get(id).cloned().unwrap_or_default(),
            })
        }).collect();
        Ok(json!({"count": list.len(), "questions": list}))
    }

    /// What a student may see BEFORE answering.
    fn public_view(&self, q: &Value) -> Res<Value> {
        let self_assessed = q["scoring_tier"] == "self_assessed";
        // for a self-assessed card any listed items ARE the answer, so they are only revealed afterwards
        let options: Vec<Value> = if self_assessed { vec![] } else {
            arr(&q["options_with_stable_ids"]).iter().map(|o| json!({"id": o["id"], "text": o["text"], "label": o["original_label"]})).collect()
        };
        // only media that does not show ticked answers may be displayed before submission
        let mut media_ids: Vec<Sql> = strings(&q["associated_media"]).into_iter().map(Sql::Text).collect();
        if media_ids.is_empty() {
            media_ids.push(Sql::Text("-".into()));
        }
        let media: Vec<Value> = self.rows(
            &format!("select id from media where id in ({}) and reveals_answer_marks = 0 and missing = 0 and role = 'question_figure' order by id", placeholders(media_ids.len())),
            &media_ids,
        )?.into_iter().map(|r| r["id"].clone()).collect();
        let completeness = str_of(&q["completeness_status"]);
        let mut warnings = Vec::new();
        if ["incomplete", "partially_illegible", "illegible"].contains(&completeness) {
            warnings.push("This question is incomplete in the source documents.");
        }
        if has_flag(q, "defect:depends_on_missing_image") {
            warnings.push("This question refers to an image that is not available.");
        }
        Ok(json!({
            "id": q["question_id"],
            "type": q["question_type"],
            "stem": q["display_question_text"],
            "negative_stem": q["negative_stem"],
            "options": options,
            "multiple": q["question_type"] == "multiple_correct",
            "shuffle": q["shuffle_safety_status"],
            "pinned_last": q["shuffle_pinned_last_option_ids"],
            "tier": q["scoring_tier"],
            "status": q["answer_status"],
            "completeness": q["completeness_status"],
            "subject": q["primary_subject"], "topic": q["primary_topic"], "subtopic": q["primary_subtopic"],
            "exam_sessions": q["independently_identified_exam_sessions"],
            "occurrences": q["source_occurrence_count"],
            "media": media,
            "pre_answer_warnings": warnings,
        }))
    }

    fn questions(&self, body: &Value) -> Res<Value> {
        let ids: Vec<String> = php_array_strings(body.get("ids")).into_iter().take(500).collect();
        let rows = self.payloads(&ids)?;
        let mut out = Vec::new();
        let mut missing = Vec::new();
        for id in &ids {
            match rows.get(id) {
                Some(q) => out.push(self.public_view(q)?),
                None => missing.push(id.clone()),
            }
        }
        Ok(json!({"questions": out, "missing": missing}))
    }

    /// Everything revealed AFTER answering (or on explicit request in the question bank browser).
    fn reveal(&self, q: &Value) -> Res<Map<String, Value>> {
        let st = str_of(&q["answer_status"]);
        let mut warnings: Vec<String> = Vec::new();
        match st {
            "conflicting" => warnings.push("Answer conflict: the source documents disagree with each other or with the medical review. Treat the answer below as provisional.".into()),
            "potentially_outdated" => warnings.push("Potentially outdated: the historical exam answer may differ from current recommendations.".into()),
            "ambiguous_or_defective" => warnings.push("This question is ambiguous or defective; the answer shown is a best judgement.".into()),
            "ai_proposed" => warnings.push("No answer was marked in the source documents: the answer is AI-proposed and has not been independently verified.".into()),
            "unknown" => warnings.push("No reliable answer is available for this question.".into()),
            _ => {}
        }
        if has_flag(q, "ai_reviewers_disagreed") {
            warnings.push("The two independent AI reviews initially disagreed on this question.".into());
        }
        if q["scoring_tier"] == "provisional" && warnings.is_empty() {
            warnings.push(format!("Provisional answer (confidence: {}).", str_of(&q["answer_confidence"])));
        }

        let mut sources: HashMap<String, Row> = HashMap::new();
        let source_ids: Vec<Sql> = strings(&q["source_ids"]).into_iter().map(Sql::Text).collect();
        if !source_ids.is_empty() {
            for r in self.rows(&format!("select id, filename, exam_session from sources where id in ({})", placeholders(source_ids.len())), &source_ids)? {
                sources.insert(str_of(&r["id"]).to_string(), r);
            }
        }
        let occ_ids: Vec<Sql> = strings(&q["source_occurrence_ids"]).into_iter().map(Sql::Text).collect();
        let mut occurrences = Vec::new();
        if !occ_ids.is_empty() {
            for r in self.rows(&format!("select id, payload from occurrences where id in ({}) order by id", placeholders(occ_ids.len())), &occ_ids)? {
                let p: Value = serde_json::from_str(str_of(&r["payload"])).map_err(|e| ApiError { status: 500, message: format!("corrupt occurrence: {e}") })?;
                let src = sources.get(str_of(&p["source_id"]));
                occurrences.push(json!({
                    "occurrence_id": p["occurrence_id"],
                    "source_id": p["source_id"],
                    "filename": src.map(|s| s["filename"].clone()).unwrap_or(Value::Null),
                    "exam_session": src.map(|s| s["exam_session"].clone()).unwrap_or(Value::Null),
                    "location": p["source_location_details"]["description"],
                    "original_number": p["original_question_number"],
                    "media": p["associated_media"],
                }));
            }
        }
        // a study-note list whose items are the answer: hidden before the reveal, shown here
        let recalled: Vec<Value> = if q["scoring_tier"] == "self_assessed" {
            arr(&q["options_with_stable_ids"]).iter().map(|o| o["text"].clone()).collect()
        } else { vec![] };

        let v = json!({
            "correct_option_ids": q["training_answer_option_ids"],
            "medically_supported_option_ids": q["medically_supported_answer_option_ids"],
            "model_answer_text": q["medically_supported_answer_text"],
            "recalled_items": recalled,
            "source_summary": q["source_answer_summary"],
            "answer_status": q["answer_status"],
            "answer_confidence": q["answer_confidence"],
            "scoring_tier": q["scoring_tier"],
            "explanation": q["answer_explanation"],
            "explanation_provenance": q["explanation_provenance"],
            "source_explanations": q["source_explanations"],
            "source_annotations": q["source_annotations"],
            "warnings": warnings,
            "review_notes": q["review_notes"],
            "quality_flags": q["quality_flags"],
            "variant_group": q["variant_group_id"],
            "occurrences": occurrences,
            "original_question_text": q["original_question_text"],
        });
        match v {
            Value::Object(m) => Ok(m),
            _ => unreachable!(),
        }
    }

    /// Score one or many submissions: `{answers: [{id, selected: [optionId…]}]}` or `{id, selected}`.
    fn answer(&self, body: &Value) -> Res<Value> {
        let single;
        let answers: &Vec<Value> = match body.get("answers") {
            Some(Value::Array(a)) => a,
            _ => {
                single = vec![json!({"id": body.get("id").cloned().unwrap_or(Value::Null), "selected": body.get("selected").cloned().unwrap_or_else(|| json!([]))})];
                &single
            }
        };
        // never truncate silently: the client sends batches of 200
        if answers.len() > 500 {
            return Err(ApiError::new(422, "Too many answers in one request (maximum 500)."));
        }
        let ids: Vec<String> = answers.iter().filter_map(|a| a.get("id").and_then(Value::as_str).map(str::to_string)).collect();
        let rows = self.payloads(&ids)?;
        let mut out = Vec::new();
        for a in answers {
            let id = a.get("id").cloned().unwrap_or(Value::Null);
            let q = match id.as_str().and_then(|s| rows.get(s)) {
                Some(q) => q,
                None => {
                    out.push(json!({"id": id, "error": "unknown question"}));
                    continue;
                }
            };
            let selected = php_array_strings(a.get("selected"));
            let mut m = Map::new();
            m.insert("id".into(), id);
            let s = score(q, &selected);
            m.insert("selected".into(), json!(s.selected));
            m.insert("scorable".into(), json!(s.scorable));
            m.insert("correct".into(), json!(s.correct));
            m.extend(self.reveal(q)?);
            out.push(Value::Object(m));
        }
        Ok(json!({"results": out}))
    }

    /// Searchable browser: every canonical record is reachable here.
    fn browse(&self, body: &Value) -> Res<Value> {
        let mut wh: Vec<String> = Vec::new();
        let mut params: Vec<Sql> = Vec::new();

        let tags = php_array_strings(body.get("tags"));
        if !tags.is_empty() {
            wh.push(format!("id in (select question_id from question_tags where tag in ({}))", placeholders(tags.len())));
            params.extend(tags.into_iter().map(Sql::Text));
        }
        if let Some(Value::String(s)) = body.get("q") {
            let s: String = s.chars().take(200).collect();
            let s = s.trim_matches(|c| matches!(c, ' ' | '\t' | '\n' | '\r' | '\0' | '\x0b'));
            if !s.is_empty() {
                // literal substring match on the lower-cased search text (no wildcards)
                for word in s.to_lowercase().split(|c| matches!(c, ' ' | '\t' | '\n' | '\r' | '\x0b' | '\x0c')).filter(|w| !w.is_empty()) {
                    wh.push("instr(search_text, ?) > 0".into());
                    params.push(Sql::Text(word.to_string()));
                }
            }
        }
        if let Some(src) = nonempty_str(body.get("source")) {
            wh.push("id in (select source_ids.question_id from question_sources as source_ids where source_ids.source_id = ?)".into());
            params.push(Sql::Text(src));
        }
        for (param, col) in [("tier", "scoring_tier"), ("status", "answer_status"), ("completeness", "completeness"), ("type", "type")] {
            if let Some(v) = nonempty_str(body.get(param)) {
                wh.push(format!("{col} = ?"));
                params.push(Sql::Text(v));
            }
        }
        if php_filled(body.get("min_sessions")) {
            wh.push("exam_sessions >= ?".into());
            params.push(Sql::Integer(php_int(body.get("min_sessions"))));
        }
        if php_bool(body.get("variants")) {
            wh.push("variant_group is not null".into());
        }
        if let Some(vg) = nonempty_str(body.get("variant_group")) {
            wh.push("variant_group = ?".into());
            params.push(Sql::Text(vg));
        }
        if let Some(ids) = body.get("ids") {
            // bookmark / progress filters resolved in the front end
            let ids: Vec<String> = php_array_strings(Some(ids)).into_iter().take(2000).collect();
            if ids.is_empty() {
                wh.push("0 = 1".into());
            } else {
                wh.push(format!("id in ({})", placeholders(ids.len())));
                params.extend(ids.into_iter().map(Sql::Text));
            }
        }
        let where_sql = if wh.is_empty() { String::new() } else { format!(" where {}", wh.join(" and ")) };
        let total = self.count(&format!("select count(*) from questions{where_sql}"), &params)?;
        let per = php_int_or(body.get("per_page"), 25).clamp(10, 100);
        let page = php_int_or(body.get("page"), 1).max(1);
        let mut p2 = params.clone();
        p2.push(Sql::Integer(per));
        p2.push(Sql::Integer((page - 1).saturating_mul(per)));
        let rows = self.rows(
            &format!(
                "select id, type, subject_id, topic_id, subtopic_id, scoring_tier, answer_status, completeness, exam_sessions, \
                 occurrence_count, source_count, variant_group, stem, has_options from questions{where_sql} order by position limit ? offset ?"
            ),
            &p2,
        )?;
        Ok(json!({"total": total, "page": page, "per_page": per, "questions": rows}))
    }

    /// Record for the detail view. The answer is only included when explicitly requested.
    fn detail(&self, id: &str, reveal: bool) -> Res<Value> {
        let rows = self.payloads(&[id.to_string()])?;
        let q = rows.get(id).ok_or_else(|| ApiError::new(404, "Unknown question"))?;
        let variants = match q["variant_group_id"].as_str().filter(|s| !s.is_empty() && *s != "0") {
            Some(vg) => self.rows("select id, stem from questions where variant_group = ? and id != ? order by position", &[Sql::Text(vg.to_string()), Sql::Text(id.to_string())])?,
            None => vec![],
        };
        Ok(json!({
            "question": self.public_view(q)?,
            "reveal": if reveal { Value::Object(self.reveal(q)?) } else { Value::Null },
            "variants": variants,
            "variant_group": q["variant_group_id"],
            "classification": {
                "confidence": q["classification_confidence"], "rationale": q["classification_rationale"],
                "secondary_subjects": q["secondary_subjects"], "secondary_tags": q["secondary_tags"],
            },
        }))
    }
}

pub struct Score {
    pub selected: Vec<String>,
    pub scorable: bool,
    pub correct: Option<bool>,
}

/// Pure scoring rule: exact match of the selected option-ID set with the training answer set.
pub fn score(q: &Value, selected: &[String]) -> Score {
    let valid = arr(&q["options_with_stable_ids"]).iter().filter_map(|o| o["id"].as_str()).collect::<Vec<_>>();
    let mut sel: Vec<String> = Vec::new();
    for s in selected {
        if valid.contains(&s.as_str()) && !sel.contains(s) {
            sel.push(s.clone());
        }
    }
    sel.sort();
    let mut key = strings(&q["training_answer_option_ids"]);
    key.sort();
    let tier = str_of(&q["scoring_tier"]);
    let scorable = (tier == "trusted" || tier == "provisional") && !key.is_empty();
    Score { correct: if scorable { Some(sel == key) } else { None }, selected: sel, scorable }
}

// ---------- small helpers ----------

fn placeholders(n: usize) -> String {
    vec!["?"; n].join(",")
}

fn str_of(v: &Value) -> &str {
    v.as_str().unwrap_or("")
}

fn arr(v: &Value) -> &[Value] {
    v.as_array().map(Vec::as_slice).unwrap_or(&[])
}

fn strings(v: &Value) -> Vec<String> {
    arr(v).iter().filter_map(|x| x.as_str().map(str::to_string)).collect()
}

fn has_flag(q: &Value, flag: &str) -> bool {
    arr(&q["quality_flags"]).iter().any(|f| f == flag)
}

/// PHP `array_filter((array) $value, 'is_string')`: a list keeps its strings, a lone string becomes a one-item list.
fn php_array_strings(v: Option<&Value>) -> Vec<String> {
    match v {
        Some(Value::Array(a)) => a.iter().filter_map(|x| x.as_str().map(str::to_string)).collect(),
        Some(Value::Object(o)) => o.values().filter_map(|x| x.as_str().map(str::to_string)).collect(),
        Some(Value::String(s)) => vec![s.clone()],
        _ => vec![],
    }
}

fn nonempty_str(v: Option<&Value>) -> Option<String> {
    v.and_then(Value::as_str).filter(|s| !s.is_empty()).map(str::to_string)
}

/// Laravel `$request->filled()`.
fn php_filled(v: Option<&Value>) -> bool {
    match v {
        None | Some(Value::Null) => false,
        Some(Value::String(s)) => !s.trim().is_empty(),
        Some(Value::Array(a)) => !a.is_empty(),
        Some(Value::Object(o)) => !o.is_empty(),
        Some(_) => true,
    }
}

/// PHP `(int) $value`.
fn php_int(v: Option<&Value>) -> i64 {
    match v {
        Some(Value::Number(n)) => n.as_i64().unwrap_or_else(|| n.as_f64().map(|f| f.trunc() as i64).unwrap_or(0)),
        Some(Value::Bool(b)) => *b as i64,
        Some(Value::String(s)) => {
            let t = s.trim_start();
            let mut end = 0;
            for (i, c) in t.char_indices() {
                if c.is_ascii_digit() || (i == 0 && (c == '-' || c == '+')) { end = i + 1; } else { break; }
            }
            t[..end].parse::<i64>().unwrap_or(0)
        }
        Some(Value::Array(a)) => !a.is_empty() as i64,
        Some(Value::Object(o)) => !o.is_empty() as i64,
        _ => 0,
    }
}

/// Laravel `(int) $request->input($key, $default)`: the default applies only when the key is absent
/// (an explicit null is cast to 0).
fn php_int_or(v: Option<&Value>, default: i64) -> i64 {
    match v {
        None => default,
        some => php_int(some),
    }
}

/// Laravel `$request->boolean()`.
fn php_bool(v: Option<&Value>) -> bool {
    match v {
        Some(Value::Bool(b)) => *b,
        Some(Value::Number(n)) => n.as_i64() == Some(1),
        Some(Value::String(s)) => truthy_str(s),
        _ => false,
    }
}

fn truthy_str(s: &str) -> bool {
    matches!(s.to_ascii_lowercase().as_str(), "1" | "true" | "on" | "yes")
}

fn percent_decode(s: &str) -> String {
    let b = s.as_bytes();
    let mut out = Vec::with_capacity(b.len());
    let mut i = 0;
    while i < b.len() {
        if b[i] == b'%' && i + 2 < b.len() {
            if let Some(x) = std::str::from_utf8(&b[i + 1..i + 3]).ok().and_then(|h| u8::from_str_radix(h, 16).ok()) {
                out.push(x);
                i += 3;
                continue;
            }
        }
        out.push(b[i]);
        i += 1;
    }
    String::from_utf8_lossy(&out).into_owned()
}

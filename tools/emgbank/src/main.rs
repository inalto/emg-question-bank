//! emgbank — deterministic tooling for the EndoMet & Gastro question bank.
//!
//!   emgbank inventory <root> <bank-dir>     Phase 1: hash + describe every source file, dump documents
//!   emgbank dump <file.docx> <out-dir>      dump a single docx
//!
//! Further subcommands (validate, build-db, reports) live in their own modules.

mod docx;
mod pdf;

use anyhow::{bail, Result};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use std::collections::BTreeMap;
use std::path::{Path, PathBuf};

fn sha256_file(p: &Path) -> Result<String> {
    let data = std::fs::read(p)?;
    let mut h = Sha256::new();
    h.update(&data);
    Ok(hex::encode(h.finalize()))
}

/// Name of the project specification document (not a question source).
const SPEC_FILE: &str = "EndoMet_Gastro_Master_Prompt.docx";

fn inventory(root: &Path, bank: &Path) -> Result<()> {
    let work = bank.join("work");
    let dumps = work.join("dumps");
    std::fs::create_dir_all(&dumps)?;

    // Reuse stable IDs from an existing inventory (keyed by sha256 + filename).
    let src_path = bank.join("sources.json");
    let mut known: BTreeMap<(String, String), String> = BTreeMap::new();
    let mut max_id = 0usize;
    if let Ok(s) = std::fs::read_to_string(&src_path) {
        if let Ok(v) = serde_json::from_str::<Value>(&s) {
            for e in v["sources"].as_array().cloned().unwrap_or_default() {
                let id = e["source_id"].as_str().unwrap_or("").to_string();
                if let Some(n) = id.strip_prefix("SRC-").and_then(|n| n.parse::<usize>().ok()) {
                    max_id = max_id.max(n);
                }
                known.insert(
                    (
                        e["sha256"].as_str().unwrap_or("").to_string(),
                        e["original_filename"].as_str().unwrap_or("").to_string(),
                    ),
                    id,
                );
            }
        }
    }

    let mut files: Vec<PathBuf> = std::fs::read_dir(root)?
        .filter_map(|e| e.ok())
        .map(|e| e.path())
        .filter(|p| p.is_file())
        .collect();
    files.sort_by_key(|p| p.file_name().unwrap().to_string_lossy().to_lowercase());

    let mut sources = Vec::new();
    let mut aux = Vec::new();
    let mut by_hash: BTreeMap<String, Vec<String>> = BTreeMap::new();

    for f in &files {
        let name = f.file_name().unwrap().to_string_lossy().to_string();
        let size = std::fs::metadata(f)?.len();
        let hash = sha256_file(f)?;
        let ext = f
            .extension()
            .map(|e| e.to_string_lossy().to_lowercase())
            .unwrap_or_default();

        if name.starts_with("._") {
            let head = std::fs::read(f)?;
            let is_apple = head.len() >= 4 && head[..4] == [0x00, 0x05, 0x16, 0x07];
            aux.push(json!({
                "filename": name, "bytes": size, "sha256": hash,
                "kind": if is_apple { "AppleDouble metadata sidecar (macOS resource fork / extended attributes)" } else { "hidden sidecar file" },
                "contains_document_content": false,
                "note": "Created by macOS when copying files to a non-Apple filesystem. Holds Finder metadata only; the document itself is the same-named file without the '._' prefix."
            }));
            continue;
        }
        if name == SPEC_FILE {
            aux.push(json!({
                "filename": name, "bytes": size, "sha256": hash,
                "kind": "project specification (master prompt)",
                "contains_document_content": false,
                "note": "Authoritative project instructions and syllabus. Contains only fictional mock-up figures, no examination questions; not treated as a question source."
            }));
            continue;
        }
        if ext != "docx" && ext != "pdf" {
            aux.push(json!({
                "filename": name, "bytes": size, "sha256": hash, "kind": format!("unrecognised file type .{}", ext),
                "contains_document_content": serde_json::Value::Null,
                "note": "Not processed automatically: inspect manually."
            }));
            continue;
        }

        let id = match known.get(&(hash.clone(), name.clone())) {
            Some(id) => id.clone(),
            None => {
                max_id += 1;
                format!("SRC-{:03}", max_id)
            }
        };
        by_hash.entry(hash.clone()).or_default().push(id.clone());
        let ddir = dumps.join(&id);
        std::fs::create_dir_all(&ddir)?;

        let mut rec = json!({
            "source_id": id,
            "original_filename": name,
            "file_type": ext,
            "bytes": size,
            "sha256": hash,
            "dump_dir": format!("work/dumps/{}", id),
        });

        if ext == "docx" {
            match docx::dump(f, Some(&ddir.join("media"))) {
                Ok(r) => {
                    std::fs::write(ddir.join("dump.txt"), docx::render_txt(&r.blocks))?;
                    std::fs::write(ddir.join("dump.json"), serde_json::to_string(&r.blocks)?)?;
                    let s = &r.summary;
                    rec["accessible"] = json!(true);
                    rec["paragraphs_total"] = json!(s.paragraphs_total);
                    rec["paragraphs_nonempty"] = json!(s.paragraphs_nonempty);
                    rec["tables"] = json!(s.tables);
                    rec["estimated_pages"] = json!(s.estimated_pages);
                    rec["pages_note"] = json!("DOCX has no fixed pagination; estimate from page-break hints. Paragraph index is the authoritative locator.");
                    rec["images_referenced"] = json!(s.images_referenced);
                    rec["media_files"] = json!(s.media_files);
                    rec["text_chars"] = json!(s.chars);
                    rec["formatting_marks"] = json!(s.has_formatting_marks);
                    rec["has_comments"] = json!(s.has_comments);
                    rec["has_footnotes"] = json!(s.has_footnotes);
                    rec["has_tracked_changes"] = json!(s.has_tracked_changes);
                    rec["zip_parts"] = json!(s.parts.len());
                    rec["content_modes"] = json!({
                        "selectable_text": s.chars > 0,
                        "embedded_images": s.images_referenced > 0,
                    });
                    // content fingerprint: text only, whitespace-normalised
                    let mut h = Sha256::new();
                    for b in r.blocks.iter().filter(|b| !b.empty && b.part == "body") {
                        h.update(b.text.split_whitespace().collect::<Vec<_>>().join(" ").as_bytes());
                        h.update(b"\n");
                    }
                    rec["body_text_sha256"] = json!(hex::encode(h.finalize()));
                }
                Err(e) => {
                    rec["accessible"] = json!(false);
                    rec["access_error"] = json!(format!("{:#}", e));
                }
            }
        } else {
            match pdf::extract_images(f, Some(&ddir.join("pages"))) {
                Ok(s) => {
                    rec["accessible"] = json!(true);
                    rec["pages"] = json!(s.pages);
                    rec["images_per_page"] = json!(s.images_per_page);
                    rec["extracted_page_images"] = json!(s.extracted);
                    rec["pdf_notes"] = json!(s.notes);
                }
                Err(e) => {
                    rec["accessible"] = json!(false);
                    rec["access_error"] = json!(format!("{:#}", e));
                }
            }
        }
        sources.push(rec);
    }

    // duplicate detection
    let mut text_groups: BTreeMap<String, Vec<String>> = BTreeMap::new();
    for s in &sources {
        if let Some(h) = s["body_text_sha256"].as_str() {
            text_groups
                .entry(h.to_string())
                .or_default()
                .push(s["source_id"].as_str().unwrap().to_string());
        }
    }
    for s in sources.iter_mut() {
        let id = s["source_id"].as_str().unwrap().to_string();
        let h = s["sha256"].as_str().unwrap().to_string();
        let same: Vec<String> = by_hash[&h].iter().filter(|x| **x != id).cloned().collect();
        s["byte_identical_to"] = json!(same);
        if let Some(th) = s["body_text_sha256"].as_str() {
            let same: Vec<String> = text_groups[th].iter().filter(|x| **x != id).cloned().collect();
            s["identical_body_text_to"] = json!(same);
        }
    }

    let out = json!({
        "schema": "emgbank.sources/1",
        "root": ".",
        "total_source_documents": sources.len(),
        "sources": sources,
        "auxiliary_files": aux,
    });
    std::fs::write(&src_path, serde_json::to_string_pretty(&out)?)?;
    println!("{} sources, {} auxiliary files -> {}", out["total_source_documents"], out["auxiliary_files"].as_array().unwrap().len(), src_path.display());
    for s in out["sources"].as_array().unwrap() {
        println!(
            "{}  {:<6} {:>9}B  paras={} pages={} imgs={}  dup_bytes={} dup_text={}  {}",
            s["source_id"].as_str().unwrap(),
            s["file_type"].as_str().unwrap(),
            s["bytes"],
            s["paragraphs_nonempty"],
            if s["pages"].is_null() { &s["estimated_pages"] } else { &s["pages"] },
            if s["images_referenced"].is_null() { json!(s["extracted_page_images"].as_array().map(|a| a.len())) } else { s["images_referenced"].clone() },
            s["byte_identical_to"], s["identical_body_text_to"],
            s["original_filename"].as_str().unwrap()
        );
    }
    Ok(())
}

fn main() -> Result<()> {
    let args: Vec<String> = std::env::args().collect();
    match args.get(1).map(|s| s.as_str()) {
        Some("inventory") if args.len() >= 4 => inventory(Path::new(&args[2]), Path::new(&args[3])),
        Some("dump") if args.len() >= 4 => {
            let out = Path::new(&args[3]);
            std::fs::create_dir_all(out)?;
            let r = docx::dump(Path::new(&args[2]), Some(&out.join("media")))?;
            std::fs::write(out.join("dump.txt"), docx::render_txt(&r.blocks))?;
            std::fs::write(out.join("dump.json"), serde_json::to_string(&r.blocks)?)?;
            println!("{}", serde_json::to_string_pretty(&r.summary)?);
            Ok(())
        }
        _ => bail!("usage: emgbank inventory <root> <bank-dir> | dump <file.docx> <out-dir>"),
    }
}

//! PDF helpers: page count and extraction of embedded page images (for scanned PDFs).

use anyhow::{Context, Result};
use lopdf::{Document, Object};
use serde::Serialize;
use std::path::Path;

#[derive(Serialize, Default)]
pub struct PdfSummary {
    pub pages: usize,
    pub images_per_page: Vec<usize>,
    pub extracted: Vec<PdfImage>,
    pub notes: Vec<String>,
}

#[derive(Serialize, Clone)]
pub struct PdfImage {
    pub page: usize,
    pub file: String,
    pub width: i64,
    pub height: i64,
    pub filter: String,
}

fn filters(dict: &lopdf::Dictionary) -> Vec<String> {
    match dict.get(b"Filter") {
        Ok(Object::Name(n)) => vec![String::from_utf8_lossy(n).to_string()],
        Ok(Object::Array(a)) => a
            .iter()
            .filter_map(|o| match o {
                Object::Name(n) => Some(String::from_utf8_lossy(n).to_string()),
                _ => None,
            })
            .collect(),
        _ => vec![],
    }
}

pub fn page_count(path: &Path) -> Result<usize> {
    let doc = Document::load(path).with_context(|| format!("load pdf {:?}", path))?;
    Ok(doc.get_pages().len())
}

/// Extract embedded raster images per page. JPEG (DCTDecode) and JPEG2000 streams are
/// written byte-for-byte; other encodings are reported but not converted.
pub fn extract_images(path: &Path, out: Option<&Path>) -> Result<PdfSummary> {
    let doc = Document::load(path).with_context(|| format!("load pdf {:?}", path))?;
    let pages = doc.get_pages();
    let mut sum = PdfSummary { pages: pages.len(), ..Default::default() };
    if let Some(o) = out {
        std::fs::create_dir_all(o)?;
    }
    for (pno, pid) in pages.iter() {
        let mut n = 0;
        let imgs = doc.get_page_images(*pid).unwrap_or_default();
        for (k, img) in imgs.iter().enumerate() {
            n += 1;
            let fl = img.filters.clone().unwrap_or_default();
            let last = fl.last().cloned().unwrap_or_default();
            let ext = match last.as_str() {
                "DCTDecode" => Some("jpg"),
                "JPXDecode" => Some("jp2"),
                _ => None,
            };
            let single = fl.len() == 1;
            match (ext, single, out) {
                (Some(ext), true, Some(o)) => {
                    let name = format!("page-{:03}-img{:02}.{}", pno, k + 1, ext);
                    std::fs::write(o.join(&name), img.content)?;
                    sum.extracted.push(PdfImage {
                        page: *pno as usize,
                        file: name,
                        width: img.width,
                        height: img.height,
                        filter: last,
                    });
                }
                (Some(_), true, None) => {}
                _ => sum.notes.push(format!(
                    "page {} image {}: filters {:?} ({}x{}) not directly extractable",
                    pno, k + 1, fl, img.width, img.height
                )),
            }
        }
        sum.images_per_page.push(n);
    }
    let _ = filters; // kept for diagnostics
    Ok(sum)
}

//! Deterministic DOCX dumper.
//!
//! Produces a paragraph-indexed dump of a Word document that preserves everything
//! an extractor needs to find questions and answer indications: run formatting
//! (bold, highlight, colour, underline, strike), computed auto-numbering labels,
//! table coordinates, image positions, page-break hints, tracked changes,
//! headers/footers/footnotes/comments.

use anyhow::{Context, Result};
use roxmltree::{Document, Node};
use serde::Serialize;
use std::collections::{BTreeMap, HashMap};
use std::io::Read;
use std::path::Path;

#[derive(Serialize, Clone, Default)]
pub struct Block {
    /// Global sequential index (1-based) across the whole document dump.
    pub i: usize,
    /// Human locator, e.g. "P0012" or "T03.R02.C01/P0456" or "header1/P0003".
    pub loc: String,
    pub part: String,
    pub style: Option<String>,
    pub num_id: Option<String>,
    pub num_level: Option<u32>,
    /// Auto-numbering label computed from numbering.xml (not present in the text itself).
    pub auto_label: Option<String>,
    /// Formatting of the paragraph mark (affects how an auto-number label is rendered).
    pub mark_fmt: Option<String>,
    pub text: String,
    pub marked: String,
    pub images: Vec<String>,
    /// Estimated page (1-based) from explicit and last-rendered page breaks.
    pub page_est: u32,
    pub empty: bool,
}

#[derive(Serialize, Default)]
pub struct DocxSummary {
    pub parts: Vec<String>,
    pub paragraphs_total: usize,
    pub paragraphs_nonempty: usize,
    pub tables: usize,
    pub images_referenced: usize,
    pub media_files: Vec<String>,
    pub estimated_pages: u32,
    pub has_formatting_marks: BTreeMap<String, usize>,
    pub has_comments: bool,
    pub has_footnotes: bool,
    pub has_tracked_changes: bool,
    pub chars: usize,
}

#[derive(Default, Clone)]
struct Level {
    start: i64,
    fmt: String,
    text: String,
}

#[derive(Default)]
struct Numbering {
    abstracts: HashMap<String, HashMap<u32, Level>>,
    nums: HashMap<String, (String, HashMap<u32, i64>)>,
    counters: HashMap<(String, u32), i64>,
    seen_override: HashMap<(String, u32), bool>,
}

fn attr<'a>(n: Node<'a, 'a>, name: &str) -> Option<&'a str> {
    n.attributes()
        .find(|a| a.name() == name)
        .map(|a| a.value())
}

fn child<'a>(n: Node<'a, 'a>, name: &str) -> Option<Node<'a, 'a>> {
    n.children()
        .find(|c| c.is_element() && c.tag_name().name() == name)
}

fn roman(mut n: i64) -> String {
    let t = [
        (1000, "m"), (900, "cm"), (500, "d"), (400, "cd"), (100, "c"), (90, "xc"),
        (50, "l"), (40, "xl"), (10, "x"), (9, "ix"), (5, "v"), (4, "iv"), (1, "i"),
    ];
    let mut s = String::new();
    for (v, r) in t {
        while n >= v {
            s.push_str(r);
            n -= v;
        }
    }
    s
}

fn letter(n: i64) -> String {
    if n <= 0 {
        return n.to_string();
    }
    let c = (b'a' + ((n - 1) % 26) as u8) as char;
    let reps = ((n - 1) / 26 + 1) as usize;
    std::iter::repeat(c).take(reps).collect()
}

fn fmt_num(n: i64, fmt: &str) -> String {
    match fmt {
        "lowerLetter" => letter(n),
        "upperLetter" => letter(n).to_uppercase(),
        "lowerRoman" => roman(n),
        "upperRoman" => roman(n).to_uppercase(),
        "decimalZero" => format!("{:02}", n),
        "none" => String::new(),
        _ => n.to_string(),
    }
}

impl Numbering {
    fn parse(xml: &str) -> Numbering {
        let mut nb = Numbering::default();
        let Ok(doc) = Document::parse(xml) else { return nb };
        for n in doc.root_element().children().filter(|c| c.is_element()) {
            match n.tag_name().name() {
                "abstractNum" => {
                    let id = attr(n, "abstractNumId").unwrap_or("").to_string();
                    let mut lv = HashMap::new();
                    for l in n.children().filter(|c| c.tag_name().name() == "lvl") {
                        let il: u32 = attr(l, "ilvl").and_then(|v| v.parse().ok()).unwrap_or(0);
                        let start = child(l, "start")
                            .and_then(|s| attr(s, "val"))
                            .and_then(|v| v.parse().ok())
                            .unwrap_or(1);
                        let fmt = child(l, "numFmt")
                            .and_then(|s| attr(s, "val"))
                            .unwrap_or("decimal")
                            .to_string();
                        let text = child(l, "lvlText")
                            .and_then(|s| attr(s, "val"))
                            .unwrap_or("")
                            .to_string();
                        lv.insert(il, Level { start, fmt, text });
                    }
                    nb.abstracts.insert(id, lv);
                }
                "num" => {
                    let id = attr(n, "numId").unwrap_or("").to_string();
                    let abs = child(n, "abstractNumId")
                        .and_then(|s| attr(s, "val"))
                        .unwrap_or("")
                        .to_string();
                    let mut ov = HashMap::new();
                    for o in n.children().filter(|c| c.tag_name().name() == "lvlOverride") {
                        let il: u32 = attr(o, "ilvl").and_then(|v| v.parse().ok()).unwrap_or(0);
                        if let Some(s) = child(o, "startOverride")
                            .and_then(|s| attr(s, "val"))
                            .and_then(|v| v.parse().ok())
                        {
                            ov.insert(il, s);
                        }
                    }
                    nb.nums.insert(id, (abs, ov));
                }
                _ => {}
            }
        }
        nb
    }

    /// Advance the counter for (numId, ilvl) and return the rendered label.
    fn next_label(&mut self, num_id: &str, ilvl: u32) -> Option<String> {
        let (abs, overrides) = self.nums.get(num_id)?.clone();
        let levels = self.abstracts.get(&abs)?.clone();
        let lvl = levels.get(&ilvl)?.clone();
        // startOverride applies the first time this numId is used at this level.
        let ov_key = (num_id.to_string(), ilvl);
        let key = (abs.clone(), ilvl);
        if let Some(s) = overrides.get(&ilvl) {
            if !self.seen_override.contains_key(&ov_key) {
                self.seen_override.insert(ov_key, true);
                self.counters.insert(key.clone(), *s - 1);
            }
        }
        let cur = self.counters.entry(key).or_insert(lvl.start - 1);
        *cur += 1;
        // reset deeper levels
        for (il, l) in &levels {
            if *il > ilvl {
                self.counters.insert((abs.clone(), *il), l.start - 1);
            }
        }
        if lvl.fmt == "bullet" {
            return Some("•".to_string());
        }
        let mut out = lvl.text.clone();
        for k in 0..=8u32 {
            let ph = format!("%{}", k + 1);
            if out.contains(&ph) {
                let lf = levels.get(&k).cloned().unwrap_or_default();
                let v = *self
                    .counters
                    .get(&(abs.clone(), k))
                    .unwrap_or(&(lf.start.max(1)));
                let v = if v < lf.start { lf.start } else { v };
                out = out.replace(&ph, &fmt_num(v, &lf.fmt));
            }
        }
        Some(out)
    }
}

struct Ctx<'a> {
    rels: HashMap<String, String>,
    numbering: &'a mut Numbering,
    style_num: &'a HashMap<String, (String, u32)>,
    blocks: Vec<Block>,
    part: String,
    page: u32,
    tables: usize,
    tracked: bool,
    fmt_counts: BTreeMap<String, usize>,
    images: usize,
}

fn on(n: Node, name: &str) -> bool {
    match child(n, name) {
        Some(e) => !matches!(attr(e, "val"), Some("0") | Some("false") | Some("none")),
        None => false,
    }
}

fn rpr_attrs(rpr: Option<Node>) -> Vec<String> {
    let mut a = Vec::new();
    let Some(r) = rpr else { return a };
    if on(r, "b") {
        a.push("b".into());
    }
    if on(r, "i") {
        a.push("i".into());
    }
    if on(r, "u") {
        a.push("u".into());
    }
    if on(r, "strike") || on(r, "dstrike") {
        a.push("strike".into());
    }
    if let Some(h) = child(r, "highlight").and_then(|h| attr(h, "val")) {
        if h != "none" {
            a.push(format!("hl={}", h));
        }
    }
    if let Some(c) = child(r, "color").and_then(|h| attr(h, "val")) {
        if c != "auto" && c != "000000" {
            a.push(format!("color={}", c));
        }
    }
    if let Some(c) = child(r, "shd").and_then(|h| attr(h, "fill")) {
        if c != "auto" && !c.eq_ignore_ascii_case("FFFFFF") {
            a.push(format!("bg={}", c));
        }
    }
    if let Some(v) = child(r, "vertAlign").and_then(|h| attr(h, "val")) {
        if v != "baseline" {
            a.push(v.to_string());
        }
    }
    if let Some(v) = child(r, "rStyle").and_then(|h| attr(h, "val")) {
        a.push(format!("rs={}", v));
    }
    a
}

#[derive(Default)]
struct ParaOut {
    plain: String,
    marked: String,
    images: Vec<String>,
    /// nested paragraphs found in text boxes (emitted after the host paragraph)
    nested: Vec<Node<'static, 'static>>,
}

impl<'a> Ctx<'a> {
    fn push_text(&mut self, out: &mut ParaOut, attrs: &[String], t: &str) {
        if t.is_empty() {
            return;
        }
        out.plain.push_str(t);
        if attrs.is_empty() {
            out.marked.push_str(t);
        } else {
            for a in attrs {
                let k = a.split('=').next().unwrap_or(a).to_string();
                *self.fmt_counts.entry(k).or_insert(0) += 1;
            }
            let tag = attrs.join(",");
            // merge with previous identical span
            let open = format!("⟦{}|", tag);
            if out.marked.ends_with('⟧') {
                if let Some(pos) = out.marked.rfind('⟦') {
                    if out.marked[pos..].starts_with(&open) {
                        out.marked.pop();
                        out.marked.push_str(t);
                        out.marked.push('⟧');
                        return;
                    }
                }
            }
            out.marked.push_str(&open);
            out.marked.push_str(t);
            out.marked.push('⟧');
        }
    }

    fn image_for(&mut self, rid: &str) -> String {
        self.images += 1;
        self.rels
            .get(rid)
            .cloned()
            .unwrap_or_else(|| format!("unresolved-rel:{}", rid))
    }

    fn run<'d>(&mut self, r: Node<'d, 'd>, out: &mut ParaOut, deleted: bool, boxes: &mut Vec<Node<'d, 'd>>) {
        let mut attrs = rpr_attrs(child(r, "rPr"));
        if deleted {
            attrs.push("DELETED".into());
        }
        for c in r.children().filter(|c| c.is_element()) {
            match c.tag_name().name() {
                "t" | "delText" => {
                    let t = c.text().unwrap_or("");
                    self.push_text(out, &attrs, t);
                }
                "tab" => self.push_text(out, &[], "\t"),
                "noBreakHyphen" => self.push_text(out, &attrs, "-"),
                "softHyphen" => {}
                "sym" => {
                    let ch = attr(c, "char").unwrap_or("?");
                    let font = attr(c, "font").unwrap_or("");
                    self.push_text(out, &attrs, &format!("«SYM {} {}»", font, ch));
                }
                "br" | "cr" => match attr(c, "type") {
                    Some("page") => {
                        self.page += 1;
                        out.marked.push_str("«PAGEBREAK»");
                    }
                    _ => {
                        out.plain.push('\n');
                        out.marked.push_str(" ⏎ ");
                    }
                },
                "lastRenderedPageBreak" => {
                    self.page += 1;
                    out.marked.push_str("«pb»");
                }
                "footnoteReference" | "endnoteReference" => {
                    let id = attr(c, "id").unwrap_or("?");
                    out.marked.push_str(&format!("«NOTE {}»", id));
                }
                "commentReference" => {
                    let id = attr(c, "id").unwrap_or("?");
                    out.marked.push_str(&format!("«COMMENT {}»", id));
                }
                "drawing" | "pict" | "object" | "AlternateContent" => {
                    self.graphic(c, out, boxes);
                }
                _ => {}
            }
        }
    }

    fn graphic<'d>(&mut self, g: Node<'d, 'd>, out: &mut ParaOut, boxes: &mut Vec<Node<'d, 'd>>) {
        // AlternateContent duplicates content in Choice and Fallback: take only one branch.
        if g.tag_name().name() == "AlternateContent" {
            let branch = child(g, "Choice").or_else(|| child(g, "Fallback"));
            if let Some(b) = branch {
                for c in b.children().filter(|c| c.is_element()) {
                    self.graphic(c, out, boxes);
                }
            }
            return;
        }
        let mut stack = vec![g];
        while let Some(n) = stack.pop() {
            match n.tag_name().name() {
                "AlternateContent" if n != g => {
                    self.graphic(n, out, boxes);
                    continue;
                }
                "blip" => {
                    if let Some(rid) = attr(n, "embed").or_else(|| attr(n, "link")) {
                        let p = self.image_for(rid);
                        out.marked.push_str(&format!("«IMG {}»", p));
                        out.images.push(p);
                    }
                }
                "imagedata" => {
                    if let Some(rid) = attr(n, "id") {
                        let p = self.image_for(rid);
                        out.marked.push_str(&format!("«IMG {}»", p));
                        out.images.push(p);
                    }
                }
                "txbxContent" => {
                    boxes.push(n);
                    continue;
                }
                _ => {}
            }
            let kids: Vec<_> = n.children().filter(|c| c.is_element()).collect();
            for k in kids.into_iter().rev() {
                stack.push(k);
            }
        }
    }

    fn inline<'d>(&mut self, n: Node<'d, 'd>, out: &mut ParaOut, deleted: bool, boxes: &mut Vec<Node<'d, 'd>>) {
        for c in n.children().filter(|c| c.is_element()) {
            match c.tag_name().name() {
                "pPr" | "rPr" | "sdtPr" | "sdtEndPr" | "proofErr" | "bookmarkStart" | "bookmarkEnd" => {}
                "r" => self.run(c, out, deleted, boxes),
                "del" | "moveFrom" => {
                    self.tracked = true;
                    self.inline(c, out, true, boxes)
                }
                "ins" | "moveTo" => {
                    self.tracked = true;
                    self.inline(c, out, deleted, boxes)
                }
                "oMath" | "oMathPara" => {
                    let mut s = String::new();
                    for d in c.descendants() {
                        if d.is_element() && d.tag_name().name() == "t" {
                            s.push_str(d.text().unwrap_or(""));
                        }
                    }
                    self.push_text(out, &["math".to_string()], &s);
                }
                "AlternateContent" => self.graphic(c, out, boxes),
                _ => self.inline(c, out, deleted, boxes),
            }
        }
    }

    fn paragraph<'d>(&mut self, p: Node<'d, 'd>, loc_prefix: &str) {
        let ppr = child(p, "pPr");
        let style = ppr
            .and_then(|x| child(x, "pStyle"))
            .and_then(|x| attr(x, "val"))
            .map(|s| s.to_string());
        let mut num: Option<(String, u32)> = None;
        if let Some(np) = ppr.and_then(|x| child(x, "numPr")) {
            let id = child(np, "numId").and_then(|x| attr(x, "val")).unwrap_or("0");
            let il = child(np, "ilvl")
                .and_then(|x| attr(x, "val"))
                .and_then(|v| v.parse().ok())
                .unwrap_or(0);
            if id != "0" {
                num = Some((id.to_string(), il));
            } else {
                num = Some(("0".into(), 0));
            }
        }
        if num.is_none() {
            if let Some(s) = &style {
                if let Some(v) = self.style_num.get(s) {
                    num = Some(v.clone());
                }
            }
        }
        if matches!(&num, Some((id, _)) if id == "0") {
            num = None;
        }
        let mark = rpr_attrs(ppr.and_then(|x| child(x, "rPr")));
        let mut shade = Vec::new();
        if let Some(c) = ppr.and_then(|x| child(x, "shd")).and_then(|h| attr(h, "fill")) {
            if c != "auto" && !c.eq_ignore_ascii_case("FFFFFF") {
                shade.push(format!("parabg={}", c));
            }
        }
        if ppr.and_then(|x| child(x, "pageBreakBefore")).is_some() {
            self.page += 1;
        }
        let page_at_start = self.page;
        let mut out = ParaOut::default();
        let mut boxes: Vec<Node<'d, 'd>> = Vec::new();
        self.inline(p, &mut out, false, &mut boxes);
        let empty = out.plain.trim().is_empty() && out.images.is_empty();
        let auto_label = match (&num, empty) {
            (Some((id, il)), false) => self.numbering.next_label(id, *il),
            _ => None,
        };
        let i = self.blocks.len() + 1;
        let mut mf = mark;
        mf.extend(shade);
        self.blocks.push(Block {
            i,
            loc: format!("{}P{:04}", loc_prefix, i),
            part: self.part.clone(),
            style,
            num_id: num.as_ref().map(|n| n.0.clone()),
            num_level: num.as_ref().map(|n| n.1),
            auto_label,
            mark_fmt: if mf.is_empty() { None } else { Some(mf.join(",")) },
            text: out.plain,
            marked: out.marked,
            images: out.images,
            page_est: page_at_start,
            empty,
        });
        for b in boxes {
            let pre = format!("{}TXBX/", loc_prefix);
            self.container(b, &pre);
        }
    }

    fn table<'d>(&mut self, t: Node<'d, 'd>, loc_prefix: &str) {
        self.tables += 1;
        let tn = self.tables;
        let mut r = 0;
        for row in t.children().filter(|c| c.is_element()) {
            match row.tag_name().name() {
                "tr" => {
                    r += 1;
                    self.row(row, loc_prefix, tn, r);
                }
                // rows wrapped in sdt / tracked-change containers
                "sdt" | "ins" | "del" | "customXml" => {
                    for d in row.descendants().filter(|c| c.is_element() && c.tag_name().name() == "tr") {
                        // only direct rows of this table
                        let mut anc = d.ancestors().skip(1);
                        let owner = anc.find(|a| a.tag_name().name() == "tbl");
                        if owner == Some(t) {
                            r += 1;
                            self.row(d, loc_prefix, tn, r);
                        }
                    }
                }
                _ => {}
            }
        }
    }

    fn row<'d>(&mut self, row: Node<'d, 'd>, loc_prefix: &str, tn: usize, r: usize) {
        let mut c = 0;
        for cell in row.descendants().filter(|c| c.is_element() && c.tag_name().name() == "tc") {
            // only direct cells of this row
            let owner = cell.ancestors().skip(1).find(|a| a.tag_name().name() == "tr");
            if owner != Some(row) {
                continue;
            }
            c += 1;
            let pre = format!("{}T{:02}.R{:02}.C{:02}/", loc_prefix, tn, r, c);
            self.container(cell, &pre);
        }
    }

    fn container<'d>(&mut self, n: Node<'d, 'd>, loc_prefix: &str) {
        for c in n.children().filter(|c| c.is_element()) {
            match c.tag_name().name() {
                "p" => self.paragraph(c, loc_prefix),
                "tbl" => self.table(c, loc_prefix),
                "tcPr" | "sectPr" | "tblPr" | "tblGrid" => {}
                // sdt, sdtContent, customXml, ins, del, smartTag, comment, footnote, etc.
                _ => self.container(c, loc_prefix),
            }
        }
    }
}

fn read_zip_text(zip: &mut zip::ZipArchive<std::fs::File>, name: &str) -> Option<String> {
    let mut f = zip.by_name(name).ok()?;
    let mut s = String::new();
    f.read_to_string(&mut s).ok()?;
    Some(s)
}

fn parse_rels(xml: Option<String>) -> HashMap<String, String> {
    let mut m = HashMap::new();
    if let Some(x) = xml {
        if let Ok(d) = Document::parse(&x) {
            for r in d.root_element().children().filter(|c| c.is_element()) {
                if let (Some(id), Some(t)) = (attr(r, "Id"), attr(r, "Target")) {
                    m.insert(id.to_string(), t.trim_start_matches("/word/").to_string());
                }
            }
        }
    }
    m
}

fn parse_style_num(xml: Option<String>) -> HashMap<String, (String, u32)> {
    let mut direct: HashMap<String, (String, u32)> = HashMap::new();
    let mut based: HashMap<String, String> = HashMap::new();
    let mut ids = Vec::new();
    if let Some(x) = xml {
        if let Ok(d) = Document::parse(&x) {
            for s in d.root_element().children().filter(|c| c.tag_name().name() == "style") {
                let Some(id) = attr(s, "styleId") else { continue };
                ids.push(id.to_string());
                if let Some(b) = child(s, "basedOn").and_then(|b| attr(b, "val")) {
                    based.insert(id.to_string(), b.to_string());
                }
                if let Some(np) = child(s, "pPr").and_then(|p| child(p, "numPr")) {
                    let nid = child(np, "numId").and_then(|x| attr(x, "val")).unwrap_or("0");
                    let il = child(np, "ilvl")
                        .and_then(|x| attr(x, "val"))
                        .and_then(|v| v.parse().ok())
                        .unwrap_or(0);
                    direct.insert(id.to_string(), (nid.to_string(), il));
                }
            }
        }
    }
    let mut out = HashMap::new();
    for id in ids {
        let mut cur = id.clone();
        for _ in 0..8 {
            if let Some(v) = direct.get(&cur) {
                out.insert(id.clone(), v.clone());
                break;
            }
            match based.get(&cur) {
                Some(b) => cur = b.clone(),
                None => break,
            }
        }
    }
    out
}

pub struct DumpResult {
    pub blocks: Vec<Block>,
    pub summary: DocxSummary,
}

/// Dump a docx. If `media_out` is given, embedded media files are extracted there.
pub fn dump(path: &Path, media_out: Option<&Path>) -> Result<DumpResult> {
    let file = std::fs::File::open(path).with_context(|| format!("open {:?}", path))?;
    let mut zip = zip::ZipArchive::new(file).context("not a zip/docx")?;
    let names: Vec<String> = (0..zip.len())
        .filter_map(|i| zip.by_index(i).ok().map(|f| f.name().to_string()))
        .collect();

    let mut numbering = Numbering::parse(&read_zip_text(&mut zip, "word/numbering.xml").unwrap_or_default());
    let style_num = parse_style_num(read_zip_text(&mut zip, "word/styles.xml"));

    let mut all_blocks: Vec<Block> = Vec::new();
    let mut summary = DocxSummary::default();
    summary.parts = names.clone();

    // Order: body first, then headers, footers, footnotes, endnotes, comments.
    let mut parts: Vec<String> = vec!["word/document.xml".to_string()];
    let mut extra: Vec<String> = names
        .iter()
        .filter(|n| {
            let b = n.trim_start_matches("word/");
            n.starts_with("word/")
                && !b.contains('/')
                && (b.starts_with("header") || b.starts_with("footer") || b == "footnotes.xml"
                    || b == "endnotes.xml" || b == "comments.xml")
        })
        .cloned()
        .collect();
    extra.sort();
    parts.extend(extra);

    let mut page_total = 1;
    for part in parts {
        let Some(xml) = read_zip_text(&mut zip, &part) else { continue };
        let base = part.trim_start_matches("word/").trim_end_matches(".xml").to_string();
        let rels = parse_rels(read_zip_text(&mut zip, &format!("word/_rels/{}.xml.rels", base)));
        let doc = Document::parse(&xml).with_context(|| format!("parse {}", part))?;
        let is_body = base == "document";
        let mut ctx = Ctx {
            rels,
            numbering: &mut numbering,
            style_num: &style_num,
            blocks: Vec::new(),
            part: if is_body { "body".into() } else { base.clone() },
            page: 1,
            tables: 0,
            tracked: false,
            fmt_counts: BTreeMap::new(),
            images: 0,
        };
        let root = doc.root_element();
        let prefix = if is_body { String::new() } else { format!("{}/", base) };
        let start = if is_body { child(root, "body").unwrap_or(root) } else { root };
        ctx.container(start, &prefix);
        if is_body {
            page_total = ctx.page;
            summary.tables = ctx.tables;
        }
        summary.has_tracked_changes |= ctx.tracked;
        summary.images_referenced += ctx.images;
        for (k, v) in ctx.fmt_counts {
            *summary.has_formatting_marks.entry(k).or_insert(0) += v;
        }
        let any = ctx.blocks.iter().any(|b| !b.empty);
        if base == "comments" && any {
            summary.has_comments = true;
        }
        if (base == "footnotes" || base == "endnotes") && ctx.blocks.iter().filter(|b| !b.empty).count() > 0 {
            summary.has_footnotes = true;
        }
        // renumber into the global sequence
        let off = all_blocks.len();
        for mut b in ctx.blocks {
            let old = b.i;
            b.i = off + old;
            let old_tag = format!("P{:04}", old);
            let new_tag = format!("P{:04}", b.i);
            if b.loc.ends_with(&old_tag) {
                let cut = b.loc.len() - old_tag.len();
                b.loc = format!("{}{}", &b.loc[..cut], new_tag);
            }
            all_blocks.push(b);
        }
    }

    summary.paragraphs_total = all_blocks.len();
    summary.paragraphs_nonempty = all_blocks.iter().filter(|b| !b.empty).count();
    summary.estimated_pages = page_total;
    summary.chars = all_blocks.iter().map(|b| b.text.chars().count()).sum();
    summary.media_files = names
        .iter()
        .filter(|n| n.starts_with("word/media/"))
        .cloned()
        .collect();

    if let Some(out) = media_out {
        let media: Vec<String> = summary.media_files.clone();
        if !media.is_empty() {
            std::fs::create_dir_all(out)?;
        }
        for m in media {
            let mut f = zip.by_name(&m)?;
            let mut buf = Vec::new();
            f.read_to_end(&mut buf)?;
            let fname = m.rsplit('/').next().unwrap();
            std::fs::write(out.join(fname), buf)?;
        }
    }

    Ok(DumpResult { blocks: all_blocks, summary })
}

pub const LEGEND: &str = "\
# DUMP LEGEND
# One line per paragraph:  LOC {meta} text
#   LOC      P0012 = 12th paragraph of the document (global index). T03.R02.C01/P0456 = table 3, row 2, cell 1.
#            header1/…, footer1/…, footnotes/…, comments/… = paragraphs from those parts.
#   {pg~N}   estimated page (from page-break hints only; approximate).
#   {auto \"b)\"}  list label generated by Word auto-numbering. It is NOT in the paragraph text but IS visible in Word.
#   {markfmt …}  formatting of the paragraph mark / auto-number (e.g. a highlighted or bold list letter).
#   {style …}  paragraph style id.
# Inline formatting: ⟦attrs|text⟧  attrs: b=bold i=italic u=underline strike hl=<highlight colour>
#            color=<hex font colour> bg=<hex shading> superscript/subscript rs=<character style>
#            DELETED=tracked-change deletion, math=equation text.
# «IMG media/x.png» image at this position (file extracted next to this dump, under media/).
# «PAGEBREAK» explicit page break; «pb» Word's last-rendered page break hint; ⏎ = line break inside paragraph.
# «NOTE n» footnote reference; «COMMENT n» comment anchor.  ∅ = empty paragraph.
";

pub fn render_txt(blocks: &[Block]) -> String {
    let mut s = String::from(LEGEND);
    s.push('\n');
    let mut last_page = 0;
    for b in blocks {
        let mut meta = Vec::new();
        if b.page_est != last_page && b.part == "body" {
            meta.push(format!("pg~{}", b.page_est));
            last_page = b.page_est;
        }
        if let Some(st) = &b.style {
            meta.push(format!("style {}", st));
        }
        if let Some(l) = &b.auto_label {
            meta.push(format!("auto \"{}\"", l));
        } else if let (Some(id), Some(il)) = (&b.num_id, b.num_level) {
            if !b.empty {
                meta.push(format!("list numId={} lvl={}", id, il));
            }
        }
        if let Some(m) = &b.mark_fmt {
            meta.push(format!("markfmt {}", m));
        }
        let meta = if meta.is_empty() { String::new() } else { format!("{{{}}} ", meta.join("; ")) };
        if b.empty {
            s.push_str(&format!("{} {}∅\n", b.loc, meta));
        } else {
            s.push_str(&format!("{} {}{}\n", b.loc, meta, b.marked.replace('\n', " ⏎ ")));
        }
    }
    s
}

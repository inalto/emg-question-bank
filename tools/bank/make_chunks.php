<?php
/**
 * Splits every source into extraction chunks (deterministic).
 *   php tools/bank/make_chunks.php
 * DOCX: contiguous paragraph ranges, with read-only context before/after.
 * PDF / image-only documents: lists of page images.
 * Writes bank/work/chunks/<chunk>.txt and bank/work/chunks.json
 */
$bank = dirname(__DIR__, 2) . '/bank';
$src = json_decode(file_get_contents("$bank/sources.json"), true);
$dir = "$bank/work/chunks";
@mkdir($dir, 0777, true);
array_map('unlink', glob("$dir/*.txt"));

const CTX_BEFORE = 30;
const CTX_AFTER = 50;

function render(array $b, bool $stripColor): string
{
    $meta = [];
    if ($b['style'] !== null) $meta[] = 'style ' . $b['style'];
    if ($b['auto_label'] !== null) $meta[] = 'auto "' . $b['auto_label'] . '"';
    $mf = $b['mark_fmt'];
    $text = $b['marked'];
    if ($stripColor) {
        // OCR artefact: every word carries a slightly different font colour. Remove colour attrs only.
        $text = preg_replace_callback('/⟦([^|⟧]*)\|([^⟧]*)⟧/u', function ($m) {
            $a = array_filter(explode(',', $m[1]), fn($x) => !str_starts_with($x, 'color='));
            return $a ? '⟦' . implode(',', $a) . '|' . $m[2] . '⟧' : $m[2];
        }, $text);
        if ($mf !== null) {
            $a = array_filter(explode(',', $mf), fn($x) => !str_starts_with($x, 'color='));
            $mf = $a ? implode(',', $a) : null;
        }
    }
    if ($mf !== null) $meta[] = 'markfmt ' . $mf;
    $m = $meta ? '{' . implode('; ', $meta) . '} ' : '';
    return $b['loc'] . ' ' . $m . ($b['empty'] ? '∅' : str_replace("\n", ' ⏎ ', $text));
}

$chunks = [];
foreach ($src['sources'] as $s) {
    $id = $s['source_id'];
    if ($s['file_type'] === 'pdf') {
        $imgs = array_values(array_filter($s['page_images'], fn($i) => $i['file'] !== null));
        // scanned PDFs: keep full-colour page renders, drop soft-mask companions and thumbnails
        $pagesImgs = [];
        foreach ($imgs as $i) {
            if (($i['components'] ?? 3) === 1) continue;           // soft mask
            if ($i['width'] < 600) continue;                        // thumbnail
            $pagesImgs[] = $i;
        }
        $skipped = array_values(array_udiff($imgs, $pagesImgs, fn($a, $b) => $a['index'] <=> $b['index']));
        $per = $id === 'SRC-012' ? 2 : 5;
        foreach (array_chunk($pagesImgs, $per) as $k => $grp) {
            $cid = sprintf('%s_c%02d', $id, $k + 1);
            $first = $k * $per + 1;
            $units = [];
            foreach ($grp as $j => $g) {
                $units[] = ['unit' => 'page ' . ($first + $j), 'image' => "bank/work/dumps/$id/pages/{$g['file']}"];
            }
            $chunks[] = ['chunk_id' => $cid, 'source_id' => $id, 'filename' => $s['original_filename'], 'kind' => 'images',
                'units' => $units, 'pdf_pages' => [$first, $first + count($grp) - 1],
                'note' => 'Scanned PDF. Each listed image is the full raster of one PDF page, in page order. The original PDF can also be opened with the Read tool (pages parameter) to cross-check.'];
        }
        if ($skipped) {
            $chunks[count($chunks) - 1]['extra_images'] = array_map(fn($g) => "bank/work/dumps/$id/pages/{$g['file']}", $skipped);
        }
        continue;
    }
    $blocks = json_decode(file_get_contents("$bank/work/dumps/$id/dump.json"), true);
    $textChars = $s['text_chars'];
    $imgCount = $s['images_referenced'];
    $strip = ($s['formatting_marks']['color'] ?? 0) > 1000;
    $target = in_array($id, ['SRC-004', 'SRC-005', 'SRC-006']) ? 240 : ($strip ? 200 : 160);
    if ($textChars < 2000 && $imgCount > 0) $target = 100000; // image-only document: one chunk

    // split on non-empty paragraph count
    $ranges = [];
    $start = 0;
    $n = 0;
    $total = count($blocks);
    for ($i = 0; $i < $total; $i++) {
        if (!$blocks[$i]['empty']) $n++;
        if ($n >= $target && $i + 1 < $total) {
            $ranges[] = [$start, $i];
            $start = $i + 1;
            $n = 0;
        }
    }
    if ($start < $total) $ranges[] = [$start, $total - 1];
    // merge a tiny trailing range
    $c = count($ranges);
    if ($c > 1) {
        $last = $ranges[$c - 1];
        $cnt = count(array_filter(array_slice($blocks, $last[0], $last[1] - $last[0] + 1), fn($b) => !$b['empty']));
        if ($cnt < $target / 4) {
            $ranges[$c - 2][1] = $last[1];
            array_pop($ranges);
        }
    }

    foreach ($ranges as $k => [$a, $b]) {
        $cid = sprintf('%s_c%02d', $id, $k + 1);
        $from = $blocks[$a]['i'];
        $to = $blocks[$b]['i'];
        $out = "# SOURCE $id — {$s['original_filename']}\n# CHUNK $cid — OWNED paragraphs P" . sprintf('%04d', $from) . " … P" . sprintf('%04d', $to)
            . " (document has $total paragraphs)\n";
        if ($strip) $out .= "# NOTE: this document is OCR output in which every word has a slightly different font colour (an OCR artefact). Colour attributes were removed from this view; bold/highlight/underline are kept.\n";
        $out .= DocxLegend();
        if ($a > 0) {
            $out .= "\n########## CONTEXT BEFORE (read-only; owned by the previous chunk) ##########\n";
            for ($i = max(0, $a - CTX_BEFORE); $i < $a; $i++) $out .= render($blocks[$i], $strip) . "\n";
        }
        $out .= "\n########## OWNED RANGE START ##########\n";
        for ($i = $a; $i <= $b; $i++) $out .= render($blocks[$i], $strip) . "\n";
        $out .= "########## OWNED RANGE END ##########\n";
        if ($b < $total - 1) {
            $out .= "\n########## CONTEXT AFTER (read-only; use it to finish a question that STARTS in your range) ##########\n";
            for ($i = $b + 1; $i <= min($total - 1, $b + CTX_AFTER); $i++) $out .= render($blocks[$i], $strip) . "\n";
        }
        file_put_contents("$dir/$cid.txt", $out);
        $images = [];
        for ($i = $a; $i <= $b; $i++) foreach ($blocks[$i]['images'] as $im) $images["bank/work/dumps/$id/$im"] = true;
        $chunks[] = ['chunk_id' => $cid, 'source_id' => $id, 'filename' => $s['original_filename'], 'kind' => 'docx',
            'file' => "bank/work/chunks/$cid.txt", 'para_from' => $from, 'para_to' => $to,
            'nonempty' => count(array_filter(array_slice($blocks, $a, $b - $a + 1), fn($x) => !$x['empty'])),
            'images' => array_keys($images), 'is_first' => $k === 0, 'is_last' => $k === count($ranges) - 1];
    }
}

function DocxLegend(): string
{
    return <<<TXT
# One line per paragraph:  LOC {meta} text      (P0012 = paragraph 12; T03.R02.C01/P0456 = paragraph 456 inside table 3,row 2,cell 1)
#   {auto "b)"} = list label generated by Word auto-numbering (visible in Word, NOT part of the paragraph text)
#   {markfmt …} = formatting of the paragraph mark / auto-number label
#   ⟦attrs|text⟧ = formatted run: b bold, i italic, u underline, strike, hl=<highlight>, color=<font hex>, bg=<shading hex>, DELETED tracked deletion
#   «IMG media/x.png» image here;  ⏎ line break;  ∅ empty paragraph;  header1/… footer1/… comments/… = other document parts

TXT;
}

file_put_contents("$bank/work/chunks.json", json_encode($chunks, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$by = [];
foreach ($chunks as $c) $by[$c['source_id']] = ($by[$c['source_id']] ?? 0) + 1;
echo count($chunks), " chunks\n";
foreach ($by as $k => $v) echo "  $k: $v\n";

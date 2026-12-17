<?php
/**
 * Phase 1 — source inventory.
 *
 *   php tools/bank/inventory.php [root] [bank-dir]
 *
 * Hashes and describes every file in the source folder, assigns stable source
 * IDs (reused across runs), dumps every DOCX paragraph-by-paragraph and
 * extracts page images from scanned PDFs. Writes bank/sources.json.
 */
ini_set('memory_limit', '2G');
require __DIR__ . '/DocxDumper.php';
require __DIR__ . '/PdfImages.php';

const SPEC_FILE = 'EndoMet_Gastro_Master_Prompt.docx';

$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/\\');
$bank = rtrim($argv[2] ?? "$root/bank", '/\\');
$dumps = "$bank/work/dumps";
@mkdir($dumps, 0777, true);

$srcPath = "$bank/sources.json";
$known = [];
$maxId = 0;
if (is_file($srcPath)) {
    $prev = json_decode(file_get_contents($srcPath), true);
    foreach ($prev['sources'] ?? [] as $e) {
        $known[$e['sha256'] . '|' . $e['original_filename']] = $e;
        if (preg_match('/^SRC-(\d+)$/', $e['source_id'], $m)) $maxId = max($maxId, (int)$m[1]);
    }
}

$files = array_values(array_filter(scandir($root), fn($f) => is_file("$root/$f")));
usort($files, fn($a, $b) => strcasecmp($a, $b));

$sources = [];
$aux = [];
foreach ($files as $name) {
    $path = "$root/$name";
    $size = filesize($path);
    $hash = hash_file('sha256', $path);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

    if (str_starts_with($name, '._')) {
        $head = file_get_contents($path, false, null, 0, 4);
        $aux[] = [
            'filename' => $name, 'bytes' => $size, 'sha256' => $hash,
            'kind' => $head === "\x00\x05\x16\x07" ? 'AppleDouble metadata sidecar (macOS resource fork / extended attributes)' : 'hidden sidecar file',
            'contains_document_content' => false,
            'note' => "Created by macOS when copying files to a non-Apple filesystem. Holds Finder metadata only; the document itself is the same-named file without the '._' prefix.",
        ];
        continue;
    }
    if ($name === SPEC_FILE) {
        $aux[] = [
            'filename' => $name, 'bytes' => $size, 'sha256' => $hash,
            'kind' => 'project specification (master prompt)',
            'contains_document_content' => false,
            'note' => 'Authoritative project instructions and syllabus. Contains only fictional mock-up figures, no examination questions; not treated as a question source.',
        ];
        continue;
    }
    if ($ext !== 'docx' && $ext !== 'pdf') {
        $aux[] = ['filename' => $name, 'bytes' => $size, 'sha256' => $hash, 'kind' => "unrecognised file type .$ext",
            'contains_document_content' => null, 'note' => 'Not processed automatically: inspect manually.'];
        continue;
    }

    $prevRec = $known["$hash|$name"] ?? null;
    $id = $prevRec['source_id'] ?? sprintf('SRC-%03d', ++$maxId);
    $ddir = "$dumps/$id";
    @mkdir($ddir, 0777, true);
    $rec = [
        'source_id' => $id,
        'original_filename' => $name,
        'file_type' => $ext,
        'bytes' => $size,
        'sha256' => $hash,
        'dump_dir' => "work/dumps/$id",
    ];
    try {
        if ($ext === 'docx') {
            $d = new DocxDumper($path);
            $d->dump("$ddir/media");
            file_put_contents("$ddir/dump.txt", $d->renderTxt());
            file_put_contents("$ddir/dump.json", json_encode($d->blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $rec += ['accessible' => true] + $d->summary;
            $rec['pages_note'] = 'DOCX has no fixed pagination; estimated_pages comes from page-break hints only. The paragraph index is the authoritative locator.';
            $rec['content_modes'] = [
                'selectable_text' => $d->summary['text_chars'] > 0,
                'embedded_images' => $d->summary['images_referenced'] > 0,
                'scanned_pages' => false,
            ];
            $h = hash_init('sha256');
            foreach ($d->blocks as $b) {
                if ($b['empty'] || $b['part'] !== 'body') continue;
                hash_update($h, implode(' ', preg_split('/\s+/u', trim($b['text']))) . "\n");
            }
            $rec['body_text_sha256'] = hash_final($h);
        } else {
            $p = PdfImages::extract($path, "$ddir/pages");
            $rec += [
                'accessible' => true,
                'pages' => $p['pages'],
                'page_images' => $p['images'],
                'pdf_notes' => $p['notes'],
                'text_chars' => 0,
                'content_modes' => ['selectable_text' => false, 'embedded_images' => true, 'scanned_pages' => true],
            ];
        }
    } catch (Throwable $e) {
        $rec['accessible'] = false;
        $rec['access_error'] = $e->getMessage();
    }
    // keep curated fields from a previous run
    foreach (['exam_date', 'academic_year', 'subject_label', 'answer_keys_present', 'processing_status', 'description', 'handwritten_annotations', 'title_warning'] as $k) {
        if ($prevRec !== null && array_key_exists($k, $prevRec)) $rec[$k] = $prevRec[$k];
    }
    $sources[] = $rec;
}

$byHash = [];
$byText = [];
foreach ($sources as $s) {
    $byHash[$s['sha256']][] = $s['source_id'];
    if (isset($s['body_text_sha256'])) $byText[$s['body_text_sha256']][] = $s['source_id'];
}
foreach ($sources as &$s) {
    $s['byte_identical_to'] = array_values(array_diff($byHash[$s['sha256']], [$s['source_id']]));
    if (isset($s['body_text_sha256'])) {
        $s['identical_body_text_to'] = array_values(array_diff($byText[$s['body_text_sha256']], [$s['source_id']]));
    }
}
unset($s);

file_put_contents($srcPath, json_encode([
    'schema' => 'emgbank.sources/1',
    'total_source_documents' => count($sources),
    'sources' => $sources,
    'auxiliary_files' => $aux,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

printf("%d sources, %d auxiliary files -> %s\n", count($sources), count($aux), $srcPath);
foreach ($sources as $s) {
    printf("%s %-4s %9dB paras=%s/%s tbl=%s pages=%s imgs=%s dupB=%s dupT=%s fmt=%s | %s\n",
        $s['source_id'], $s['file_type'], $s['bytes'],
        $s['paragraphs_nonempty'] ?? '-', $s['paragraphs_total'] ?? '-', $s['tables'] ?? '-',
        $s['pages'] ?? ('~' . ($s['estimated_pages'] ?? '?')),
        $s['images_referenced'] ?? count(array_filter($s['page_images'] ?? [], fn($i) => $i['file'])),
        implode(',', $s['byte_identical_to']) ?: '-', implode(',', $s['identical_body_text_to'] ?? []) ?: '-',
        json_encode($s['formatting_marks'] ?? null), $s['original_filename']);
    foreach ($s['pdf_notes'] ?? [] as $n) echo "    note: $n\n";
    if (!($s['accessible'] ?? false)) echo "    NOT ACCESSIBLE: {$s['access_error']}\n";
}

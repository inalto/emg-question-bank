<?php
/**
 * Phase 2/3 deterministic checks + occurrence layer build.
 *
 *   php tools/bank/build_occurrences.php
 *
 * - loads every bank/work/extract/<chunk>.json
 * - DOCX chunks: verifies paragraph coverage (every non-empty owned paragraph is inside an
 *   occurrence or a non-question range), ownership, overlaps, and text fidelity (raw stem and
 *   option texts must be literal substrings of the source paragraphs, whitespace-normalised)
 * - image chunks: verifies every page/image unit is accounted for
 * - assigns stable occurrence IDs (OCC-000001 …) in source order, reusing IDs from an existing
 *   question_occurrences.json when the same (source, locator, text hash) is seen again
 * - writes bank/question_occurrences.json, bank/audit_report.csv, bank/work/verify_report.json
 */
ini_set('memory_limit', '2G');
$bank = dirname(__DIR__, 2) . '/bank';
$J = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
$sources = json_decode(file_get_contents("$bank/sources.json"), true)['sources'];
$chunks = json_decode(file_get_contents("$bank/work/chunks.json"), true);

function norm(string $s): string
{
    $s = preg_replace('/[\x{00A0}\x{2000}-\x{200B}\x{202F}\x{FEFF}]/u', ' ', $s);
    return trim(preg_replace('/\s+/u', ' ', $s));
}
/** Looser normalisation used only to classify a mismatch as "minor" (punctuation/quotes/case). */
function loose(string $s): string
{
    $s = mb_strtolower(norm($s));
    $s = strtr($s, ['’' => "'", '‘' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-']);
    return preg_replace('/[^\p{L}\p{N}]+/u', '', $s);
}

$problems = [];
$warn = [];
$all = [];
$ledger = [];
$blocksBySrc = [];

foreach ($chunks as $c) {
    $cid = $c['chunk_id'];
    $sid = $c['source_id'];
    $f = "$bank/work/extract/$cid.json";
    $auditF = "$bank/work/audit/$cid.json";
    $audit = is_file($auditF) ? json_decode(file_get_contents($auditF), true) : null;
    if (!is_file($f)) { $problems[] = ['chunk' => $cid, 'type' => 'missing_extract_file']; continue; }
    $x = json_decode(file_get_contents($f), true);
    if (!is_array($x) || !isset($x['occurrences']) || !is_array($x['occurrences'])) {
        $problems[] = ['chunk' => $cid, 'type' => 'invalid_extract_json', 'detail' => json_last_error_msg()];
        continue;
    }
    $occs = $x['occurrences'];
    $nonq = $x['non_question_content'] ?? [];
    $unitsLedger = [];

    if ($c['kind'] === 'docx') {
        if (!isset($blocksBySrc[$sid])) {
            $b = json_decode(file_get_contents("$bank/work/dumps/$sid/dump.json"), true);
            $blocksBySrc[$sid] = array_column($b, null, 'i');
        }
        $blocks = $blocksBySrc[$sid];
        $covered = [];
        $prevEnd = 0;
        foreach ($occs as $k => $o) {
            $ps = $o['locator']['para_start'] ?? null;
            $pe = $o['locator']['para_end'] ?? $ps;
            $tag = "$cid#" . ($o['seq'] ?? $k + 1);
            if (!is_int($ps) || !is_int($pe) || $pe < $ps || !isset($blocks[$ps]) || !isset($blocks[$pe])) {
                $problems[] = ['chunk' => $cid, 'occ' => $tag, 'type' => 'bad_locator', 'detail' => json_encode($o['locator'] ?? null)];
                continue;
            }
            if ($ps < $c['para_from'] || $ps > $c['para_to']) {
                $problems[] = ['chunk' => $cid, 'occ' => $tag, 'type' => 'not_owned', 'detail' => "para_start $ps outside {$c['para_from']}-{$c['para_to']}"];
            }
            if ($pe - $ps > 80) $warn[] = ['chunk' => $cid, 'occ' => $tag, 'type' => 'very_long_range', 'detail' => "$ps-$pe"];
            if ($ps <= $prevEnd) $warn[] = ['chunk' => $cid, 'occ' => $tag, 'type' => 'overlaps_previous_occurrence', 'detail' => "starts $ps, previous ended $prevEnd"];
            $prevEnd = max($prevEnd, $pe);
            $paras = range($ps, $pe);
            foreach ($o['locator']['extra_paras'] ?? [] as $e) if (is_int($e) && isset($blocks[$e])) $paras[] = $e;
            $hay = '';
            foreach ($paras as $p) { $covered[$p] = true; $hay .= ' ' . $blocks[$p]['text'] . ' ' . ($blocks[$p]['auto_label'] ?? ''); }
            $hayN = norm($hay);
            $hayL = loose($hay);
            $check = function (string $what, ?string $txt) use ($hayN, $hayL, &$problems, &$warn, $cid, $tag) {
                if ($txt === null || norm($txt) === '') return;
                foreach (preg_split('/\n+/', $txt) as $line) {
                    $n = norm($line);
                    if ($n === '' || str_contains($n, '[illegible]')) continue;
                    if (str_contains($hayN, $n)) continue;
                    $l = loose($line);
                    if ($l !== '' && str_contains($hayL, $l)) {
                        $warn[] = ['chunk' => $cid, 'occ' => $tag, 'type' => 'text_minor_difference', 'field' => $what, 'detail' => mb_substr($n, 0, 160)];
                    } else {
                        $problems[] = ['chunk' => $cid, 'occ' => $tag, 'type' => 'text_not_in_source', 'field' => $what, 'detail' => mb_substr($n, 0, 200)];
                    }
                }
            };
            // questions read from an embedded image cannot be checked against paragraph text
            $fromImage = false;
            foreach ($paras as $p) if ($blocks[$p]['images']) $fromImage = true;
            if ($fromImage) $warn[] = ['chunk' => $cid, 'occ' => $tag, 'type' => 'transcribed_from_embedded_image_not_text_checkable'];
            if (!$fromImage || mb_strlen($hayN) > 40) {
                if (!$fromImage) {
                    $check('raw_question_text', $o['raw_question_text'] ?? null);
                    foreach ($o['raw_options'] ?? [] as $j => $op) $check("raw_options[$j]", $op['text'] ?? null);
                }
            }
        }
        foreach ($nonq as $n) {
            $ps = $n['para_start'] ?? null;
            $pe = $n['para_end'] ?? $ps;
            if (!is_int($ps) || !is_int($pe)) continue;
            for ($p = $ps; $p <= $pe; $p++) {
                if (isset($covered[$p]) && $covered[$p] === true && ($n['kind'] ?? '') !== 'tail_of_previous_chunk_question') {
                    // a non-question range inside an occurrence range is acceptable (chrome between stem and options)
                }
                $covered[$p] = $covered[$p] ?? 'nonq';
            }
        }
        $gaps = [];
        for ($p = $c['para_from']; $p <= $c['para_to']; $p++) {
            if (!isset($blocks[$p]) || $blocks[$p]['empty']) continue;
            if (!isset($covered[$p])) $gaps[] = $p;
        }
        $unitsLedger[] = ['unit' => sprintf('P%04d-P%04d', $c['para_from'], $c['para_to']), 'gaps' => $gaps];
        // a gap may legitimately be covered by the previous chunk's boundary-spanning question: resolved below
        $c['_gaps'] = $gaps;
    } else {
        $units = array_column($c['units'], 'unit');
        $seen = [];
        foreach ($occs as $k => $o) {
            $u = $o['locator']['unit'] ?? null;
            $tag = "$cid#" . ($o['seq'] ?? $k + 1);
            if (!in_array($u, $units, true)) $problems[] = ['chunk' => $cid, 'occ' => $tag, 'type' => 'bad_locator', 'detail' => json_encode($o['locator'] ?? null)];
            else $seen[$u] = ($seen[$u] ?? 0) + 1;
        }
        foreach ($nonq as $n) if (isset($n['unit'])) $seen[$n['unit']] = $seen[$n['unit']] ?? 0;
        foreach ($units as $u) {
            if (!isset($seen[$u])) $problems[] = ['chunk' => $cid, 'type' => 'unit_not_accounted', 'detail' => $u];
            $unitsLedger[] = ['unit' => $u, 'count' => $seen[$u] ?? 0];
        }
    }

    foreach ($occs as $k => $o) {
        $o['_chunk'] = $cid;
        $o['_source'] = $sid;
        $o['_kind'] = $c['kind'];
        $all[] = $o;
    }
    $ledger[] = ['chunk' => $c, 'count' => count($occs), 'audit' => $audit, 'units' => $unitsLedger,
        'convention' => $x['answer_marking_convention'] ?? null, 'issues' => $x['issues'] ?? []];
}

// Resolve coverage gaps across chunk boundaries (paragraphs covered by a neighbouring chunk's occurrence).
$coveredBySrc = [];
foreach ($all as $o) {
    if ($o['_kind'] !== 'docx') continue;
    $ps = $o['locator']['para_start'] ?? null;
    $pe = $o['locator']['para_end'] ?? $ps;
    if (!is_int($ps) || !is_int($pe)) continue;
    for ($p = $ps; $p <= $pe; $p++) $coveredBySrc[$o['_source']][$p] = true;
    foreach ($o['locator']['extra_paras'] ?? [] as $e) if (is_int($e)) $coveredBySrc[$o['_source']][$e] = true;
}
foreach ($ledger as &$l) {
    $c = $l['chunk'];
    if ($c['kind'] !== 'docx') continue;
    $real = [];
    foreach ($c['_gaps'] ?? [] as $p) if (!isset($coveredBySrc[$c['source_id']][$p])) $real[] = $p;
    $l['gaps'] = $real;
    if ($real) {
        $problems[] = ['chunk' => $c['chunk_id'], 'type' => 'coverage_gap', 'detail' => 'paragraphs not accounted for: ' . implode(',', array_slice($real, 0, 40)) . (count($real) > 40 ? '…' : ''),
            'sample' => mb_substr(norm($blocksBySrc[$c['source_id']][$real[0]]['text']), 0, 120)];
    }
}
unset($l);

// Same stem start extracted twice (by adjacent chunks or twice in one chunk).
$starts = [];
foreach ($all as $o) {
    if ($o['_kind'] !== 'docx' || !is_int($o['locator']['para_start'] ?? null)) continue;
    $k = $o['_source'] . ':' . $o['locator']['para_start'] . ':' . md5(norm($o['raw_question_text'] ?? ''));
    $starts[$k][] = $o['_chunk'] . '#' . ($o['seq'] ?? '?');
}
foreach ($starts as $k => $v) if (count($v) > 1) $problems[] = ['type' => 'same_question_extracted_twice', 'detail' => "$k: " . implode(', ', $v)];

// ---------- order + IDs ----------
usort($all, function ($a, $b) {
    return [$a['_source'], $a['_chunk'], $a['seq'] ?? 0] <=> [$b['_source'], $b['_chunk'], $b['seq'] ?? 0];
});
$prevIds = [];
$maxId = 0;
$occPath = "$bank/question_occurrences.json";
if (is_file($occPath)) {
    foreach (json_decode(file_get_contents($occPath), true)['occurrences'] ?? [] as $p) {
        $prevIds[$p['fingerprint']][] = $p['occurrence_id'];
        $maxId = max($maxId, (int)substr($p['occurrence_id'], 4));
    }
}
$srcName = array_column($sources, 'original_filename', 'source_id');
$out = [];
foreach ($all as $o) {
    $loc = $o['locator'] ?? [];
    $fp = sha1($o['_source'] . '|' . json_encode([$loc['para_start'] ?? null, $loc['unit'] ?? null, $loc['position'] ?? null]) . '|' . norm($o['raw_question_text'] ?? ''));
    $id = isset($prevIds[$fp]) && $prevIds[$fp] ? array_shift($prevIds[$fp]) : null;
    $out[] = [$id, $fp, $o];
}
foreach ($out as &$r) if ($r[0] === null) $r[0] = sprintf('OCC-%06d', ++$maxId);
unset($r);

$records = [];
foreach ($out as [$id, $fp, $o]) {
    $loc = $o['locator'] ?? [];
    $locText = $o['_kind'] === 'docx'
        ? sprintf('paragraphs P%04d–P%04d', $loc['para_start'] ?? 0, $loc['para_end'] ?? ($loc['para_start'] ?? 0))
        : (($loc['unit'] ?? '?') . ', question ' . ($loc['position'] ?? '?') . ' on the page');
    $records[] = [
        'occurrence_id' => $id,
        'source_id' => $o['_source'],
        'source_filename' => $srcName[$o['_source']] ?? null,
        'page_or_section' => $o['page_or_section'] ?? null,
        'section_heading' => $o['section_heading'] ?? null,
        'original_question_number' => isset($o['original_question_number']) ? (string)$o['original_question_number'] : null,
        'raw_question_text' => $o['raw_question_text'] ?? null,
        'raw_options' => $o['raw_options'] ?? [],
        'raw_answer_indication' => $o['raw_answer_indication'] ?? null,
        'raw_annotations' => $o['raw_annotations'] ?? [],
        'raw_explanation' => $o['raw_explanation'] ?? null,
        'associated_media' => $o['associated_media'] ?? [],
        'extraction_status' => $o['extraction_status'] ?? 'complete',
        'extraction_uncertainty' => $o['extraction_uncertainty'] ?? null,
        'source_location_details' => ['chunk_id' => $o['_chunk'], 'locator' => $loc, 'description' => $locText],
        'question_format' => $o['question_format'] ?? null,
        'negative_stem' => $o['negative_stem'] ?? null,
        'language' => $o['language'] ?? null,
        'display_question_text' => $o['display_question_text'] ?? ($o['raw_question_text'] ?? null),
        'display_options' => $o['display_options'] ?? null,
        'fingerprint' => $fp,
    ];
}
$ids = array_column($records, 'occurrence_id');
if (count($ids) !== count(array_unique($ids))) $problems[] = ['type' => 'duplicate_occurrence_ids'];

file_put_contents($occPath, json_encode(['schema' => 'emgbank.occurrences/1', 'total' => count($records), 'occurrences' => $records], $J));

// ---------- audit ledger CSV ----------
$fh = fopen("$bank/audit_report.csv", 'w');
fputcsv($fh, ['source_id', 'chunk_id', 'page_or_section', 'first_pass_count', 'second_pass_count', 'final_reconciled_count',
    'occurrence_ids', 'spanning_questions', 'discrepancies_found', 'discrepancies_resolved', 'remaining_uncertainties',
    'uncovered_paragraphs', 'audit_status']);
$byChunk = [];
foreach ($records as $r) $byChunk[$r['source_location_details']['chunk_id']][] = $r;
$tot = ['first' => 0, 'second' => 0, 'final' => 0, 'units' => 0, 'audited' => 0, 'disc' => 0, 'res' => 0];
foreach ($ledger as $l) {
    $c = $l['chunk'];
    $a = $l['audit'];
    $recs = $byChunk[$c['chunk_id']] ?? [];
    $disc = $a['discrepancies'] ?? [];
    $resolved = count(array_filter($disc, fn($d) => !empty($d['resolved'])));
    $rem = $a['remaining_uncertainties'] ?? [];
    $status = $a === null ? 'NOT AUDITED' : ($a['audit_status'] ?? 'unknown');
    if (!empty($l['gaps'])) $status .= ' + COVERAGE GAP';
    $rows = [];
    if ($c['kind'] === 'docx') {
        $rows[] = [sprintf('paragraphs P%04d–P%04d', $c['para_from'], $c['para_to']), $recs, true];
    } else {
        foreach ($c['units'] as $u) {
            $rows[] = [$u['unit'], array_values(array_filter($recs, fn($r) => ($r['source_location_details']['locator']['unit'] ?? null) === $u['unit'])), false];
        }
    }
    foreach ($rows as $i => [$unit, $urecs, $whole]) {
        $tot['units']++;
        if ($a !== null) $tot['audited']++;
        $second = $whole ? ($a['second_pass_count'] ?? '') : '';
        if (!$whole && $a) {
            foreach ($a['units_inspected'] ?? [] as $ui) if (($ui['unit'] ?? null) === $unit) $second = $ui['questions'] ?? '';
        }
        $span = array_values(array_filter($urecs, fn($r) => !empty($r['source_location_details']['locator']['continues_on'])
            || (($r['source_location_details']['locator']['para_end'] ?? 0) > ($c['para_to'] ?? PHP_INT_MAX))));
        fputcsv($fh, [$c['source_id'], $c['chunk_id'], $unit,
            $whole ? ($a['first_pass_count'] ?? '') : ($i === 0 ? ($a['first_pass_count'] ?? '') . ' (whole chunk)' : ''),
            $second, count($urecs),
            $urecs ? $urecs[0]['occurrence_id'] . (count($urecs) > 1 ? '…' . end($urecs)['occurrence_id'] : '') : '',
            implode(' ', array_column($span, 'occurrence_id')),
            $i === 0 ? count($disc) : '', $i === 0 ? $resolved : '',
            $i === 0 ? implode(' | ', array_map(fn($u) => is_string($u) ? $u : json_encode($u, JSON_UNESCAPED_UNICODE), $rem)) : '',
            $whole ? implode(' ', $l['gaps'] ?? []) : '', $status]);
    }
    $tot['first'] += $a['first_pass_count'] ?? 0;
    $tot['second'] += $a['second_pass_count'] ?? 0;
    $tot['final'] += count($recs);
    $tot['disc'] += count($disc);
    $tot['res'] += $resolved;
}
fclose($fh);

$perSource = [];
foreach ($records as $r) $perSource[$r['source_id']] = ($perSource[$r['source_id']] ?? 0) + 1;
$types = [];
foreach ($problems as $p) $types[$p['type']] = ($types[$p['type']] ?? 0) + 1;
$wtypes = [];
foreach ($warn as $p) $wtypes[$p['type']] = ($wtypes[$p['type']] ?? 0) + 1;
$report = ['occurrences' => count($records), 'per_source' => $perSource, 'totals' => $tot,
    'problem_types' => $types, 'warning_types' => $wtypes, 'problems' => $problems, 'warnings' => $warn,
    'conventions' => array_map(fn($l) => ['chunk' => $l['chunk']['chunk_id'], 'convention' => $l['convention'], 'issues' => $l['issues']], $ledger)];
file_put_contents("$bank/work/verify_report.json", json_encode($report, $J));
echo "occurrences: ", count($records), "\n";
echo "per source: ", json_encode($perSource), "\n";
echo "audit totals: ", json_encode($tot), "\n";
echo "problems: ", json_encode($types), "\n";
echo "warnings: ", json_encode($wtypes), "\n";

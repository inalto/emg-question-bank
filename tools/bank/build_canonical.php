<?php
/**
 * Phase 4b — canonical layer (deterministic).
 *
 *   php tools/bank/build_canonical.php
 *
 * Applies the reviewed dedup decisions to the exact clusters, assigns stable question IDs,
 * builds options with stable option IDs, maps every source answer indication to option IDs
 * (before any reordering), computes recurrence and shuffle-safety, and writes
 *   bank/work/canonical_draft.json
 *   bank/work/classify/batch_NN.json   (blind input for classification / answering reviewers)
 */
ini_set('memory_limit', '2G');
$bank = dirname(__DIR__, 2) . '/bank';
$J = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
$occs = json_decode(file_get_contents("$bank/question_occurrences.json"), true)['occurrences'];
$occById = array_column($occs, null, 'occurrence_id');
$clusters = json_decode(file_get_contents("$bank/work/dedup/clusters.json"), true)['clusters'];
$meta = require __DIR__ . '/source_meta.php';

function loose(string $s): string
{
    $s = mb_strtolower($s);
    $s = strtr($s, ['’' => "'", '‘' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-']);
    return preg_replace('/[^\p{L}\p{N}]+/u', '', $s);
}
function occOptions(array $o): array
{
    $raw = $o['raw_options'] ?? [];
    $disp = $o['display_options'] ?? [];
    $out = [];
    foreach ($raw as $i => $r) {
        $out[] = [
            'label' => $r['label'] ?? null,
            'raw' => (string)($r['text'] ?? ''),
            'display' => (string)($disp[$i]['text'] ?? $r['text'] ?? ''),
            'marked' => !empty($r['marked']),
            'mark_evidence' => $r['mark_evidence'] ?? null,
        ];
    }
    return $out;
}

// ---------- apply dedup decisions ----------
$cidx = array_flip(array_column($clusters, 'cluster_id'));
$parent = range(0, count($clusters) - 1);
$find = function ($x) use (&$parent, &$find) { return $parent[$x] === $x ? $x : ($parent[$x] = $find($parent[$x])); };
$variantPairs = [];
$potDup = [];
$reasons = [];
$decisionErrors = [];
foreach (glob("$bank/work/dedup/decision_*.json") as $f) {
    $d = json_decode(file_get_contents($f), true);
    if (!is_array($d)) { $decisionErrors[] = basename($f) . ': invalid JSON'; continue; }
    foreach ($d as $fam) {
        foreach ($fam['merge_groups'] ?? [] as $g) {
            $g = array_values(array_filter($g, fn($c) => isset($cidx[$c])));
            for ($i = 1; $i < count($g); $i++) $parent[$find($cidx[$g[$i]])] = $find($cidx[$g[0]]);
            if (count($g) > 1) $reasons[] = ['family' => $fam['family_id'] ?? null, 'merged' => $g, 'reasons' => $fam['reasons'] ?? null];
        }
        foreach ($fam['variant_groups'] ?? [] as $g) {
            $g = array_values(array_filter($g, fn($c) => is_string($c) && isset($cidx[$c])));
            for ($i = 1; $i < count($g); $i++) $variantPairs[] = [$g[0], $g[$i]];
        }
        foreach ($fam['potential_duplicates'] ?? [] as $g) {
            $g = array_values(array_filter($g, fn($c) => is_string($c) && isset($cidx[$c])));
            for ($i = 1; $i < count($g); $i++) { $variantPairs[] = [$g[0], $g[$i]]; $potDup[] = [$g[0], $g[$i]]; }
        }
    }
}
$groups = [];
foreach ($clusters as $i => $c) $groups[$find($i)][] = $i;

// ---------- stable IDs ----------
$regPath = "$bank/id_registry.json";
$registry = is_file($regPath) ? json_decode(file_get_contents($regPath), true) : ['next' => 1, 'keys' => [], 'merged_ids' => []];
$clusterKey = function (array $c) use ($occById): string {
    $o = $occById[$c['representative']];
    $ops = array_map(fn($x) => loose($x['display']), occOptions($o));
    sort($ops);
    return sha1(loose($c['stem']) . '||' . implode('|', $ops));
};

$canon = [];
foreach ($groups as $root => $members) {
    $occIds = [];
    $keys = [];
    foreach ($members as $i) { $occIds = array_merge($occIds, $clusters[$i]['occurrence_ids']); $keys[] = $clusterKey($clusters[$i]); }
    sort($occIds);
    // representative occurrence
    $cands = array_map(fn($id) => $occById[$id], $occIds);
    $sizeOf = [];
    foreach ($members as $i) foreach ($clusters[$i]['occurrence_ids'] as $id) $sizeOf[$id] = count($clusters[$i]['occurrence_ids']);
    usort($cands, function ($a, $b) use ($sizeOf) {
        $rank = fn($x) => [
            $x['extraction_status'] === 'complete' ? 0 : 1,
            in_array($x['source_id'], ['SRC-003', 'SRC-011', 'SRC-007']) ? 1 : 0,
            count($x['raw_options']) ? 0 : 1,
            -$sizeOf[$x['occurrence_id']],
            -count($x['raw_options']),
            $x['occurrence_id'],
        ];
        return $rank($a) <=> $rank($b);
    });
    $canon[] = ['members' => $members, 'occ_ids' => $occIds, 'keys' => $keys, 'rep' => $cands[0], 'first' => $occIds[0]];
}
usort($canon, fn($a, $b) => strcmp($a['first'], $b['first']));
foreach ($canon as &$q) {
    $existing = [];
    foreach ($q['keys'] as $k) if (isset($registry['keys'][$k])) $existing[$registry['keys'][$k]] = true;
    if ($existing) {
        $ids = array_keys($existing);
        sort($ids);
        $q['id'] = $ids[0];
        foreach (array_slice($ids, 1) as $old) $registry['merged_ids'][$old] = $ids[0];   // migration mapping
    } else {
        $q['id'] = sprintf('Q-%06d', $registry['next']++);
    }
    foreach ($q['keys'] as $k) $registry['keys'][$k] = $q['id'];
}
unset($q);
file_put_contents($regPath, json_encode($registry, $J));

// cluster -> question id
$qOfCluster = [];
foreach ($canon as $q) foreach ($q['members'] as $i) $qOfCluster[$clusters[$i]['cluster_id']] = $q['id'];

// ---------- variant groups ----------
$qids = array_column($canon, 'id');
$qi = array_flip($qids);
$vp = range(0, count($qids) - 1);
$vfind = function ($x) use (&$vp, &$vfind) { return $vp[$x] === $x ? $x : ($vp[$x] = $vfind($vp[$x])); };
foreach ($variantPairs as [$a, $b]) {
    $qa = $qOfCluster[$a]; $qb = $qOfCluster[$b];
    if ($qa !== $qb) $vp[$vfind($qi[$qa])] = $vfind($qi[$qb]);
}
$vg = [];
foreach ($qids as $i => $id) $vg[$vfind($i)][] = $id;
$variantOf = [];
$vn = 0;
foreach ($vg as $g) {
    if (count($g) < 2) continue;
    $vn++;
    foreach ($g as $id) $variantOf[$id] = sprintf('VG-%04d', $vn);
}
$potDupOf = [];
foreach ($potDup as [$a, $b]) {
    $qa = $qOfCluster[$a]; $qb = $qOfCluster[$b];
    if ($qa === $qb) continue;
    $potDupOf[$qa][$qb] = true;
    $potDupOf[$qb][$qa] = true;
}

// ---------- shuffle safety ----------
function shuffleSafety(array $options): array
{
    $pinned = [];
    $fixed = false;
    $why = [];
    $n = count($options);
    foreach ($options as $k => $op) {
        $t = mb_strtolower($op['text']);
        // references to other options by letter/position -> order must be preserved
        if (preg_match('/\b(both|answers?|options?|only)?\s*\(?[a-e1-5]\)?\s*(,|and|&|\+|or|e)\s*\(?[a-e1-5]\)?\b/u', $t)
            && preg_match('/^\W*(both\s+)?(answers?\s+|options?\s+)?\(?[a-e1-5]\)?\s*(,\s*\(?[a-e1-5]\)?\s*)*(,|and|&|\+|or|e)\s*\(?[a-e1-5]\)?(\s+(are|is)\s+(correct|true|right|false|wrong))?(\s+only)?\W*$/u', $t)) {
            $fixed = true; $why[] = "option {$op['id']} refers to other options by letter";
        }
        if (preg_match('/\b(answers?|options?)\s+\(?[a-e]\)?\s*(,|and|&|\+)\s*\(?[a-e]\)?/u', $t)
            || preg_match('/\b(the\s+)?(first|second|third|fourth|last)\s+(and|two|three|one|option|answer|statement)/u', $t)
            || preg_match('/\b(previous|preceding|above[- ]mentioned)\s+(answers?|options?)/u', $t)
            || preg_match('/^\W*[a-e]\s*\+\s*[a-e](\s*\+\s*[a-e])*\W*$/u', $t)) {
            $fixed = true; $why[] = "option {$op['id']} contains a positional reference";
        }
        if (preg_match('/\b(all|none|neither|both|any|each)\b.{0,30}\b(above|aforementioned|previous)\b/u', $t)
            || preg_match('/\b(tutte|nessuna)\b.{0,20}\b(precedenti|sopra)\b/u', $t)) {
            $pinned[] = $op['id']; $why[] = "option {$op['id']} refers to the options above";
        } elseif (preg_match('/^\W*(all|none|neither|both|every)\b.{0,25}\b(answers?|options?|statements?|them|these|those|is|are)\b/u', $t)
            || preg_match('/^\W*(all|none)\W*$/u', $t)
            || preg_match('/\b(all|none)\s+of\s+(the|these|them)\b/u', $t) && mb_strlen($t) < 60
            || preg_match('/\b(answers?|options?)\b.{0,20}\bare\s+(all\s+)?(correct|true|false|wrong|incorrect)\b/u', $t) && mb_strlen($t) < 60) {
            // position-independent wording ("all answers are correct") — still kept last by convention
            $pinned[] = $op['id']; $why[] = "option {$op['id']} is an all/none-type option (kept in last position)";
        }
    }
    if ($fixed) return ['status' => 'fixed_order', 'pinned_last_option_ids' => [], 'reason' => implode('; ', array_unique($why))];
    if ($pinned) {
        if (count($pinned) >= $n) return ['status' => 'fixed_order', 'pinned_last_option_ids' => [], 'reason' => implode('; ', array_unique($why))];
        return ['status' => 'partial_shuffle', 'pinned_last_option_ids' => array_values(array_unique($pinned)), 'reason' => implode('; ', array_unique($why))];
    }
    return ['status' => $n >= 2 ? 'safe' : 'not_applicable', 'pinned_last_option_ids' => [], 'reason' => null];
}

// ---------- build records ----------
$draft = [];
$unmapped = [];
foreach ($canon as $q) {
    $rep = $q['rep'];
    $repOps = occOptions($rep);
    $options = [];
    foreach ($repOps as $k => $op) {
        $options[] = ['id' => 'o' . ($k + 1), 'original_label' => $op['label'], 'text' => $op['display'], 'original_text' => $op['raw']];
    }
    $looseOpt = [];
    foreach ($options as $op) $looseOpt[$op['id']] = loose($op['text']);

    $indications = [];
    $annotations = [];
    $explanations = [];
    $headings = [];
    $media = [];
    $srcSet = [];
    $famSet = [];
    $sessions = [];
    $statuses = [];
    foreach ($q['occ_ids'] as $oid) {
        $o = $occById[$oid];
        $sid = $o['source_id'];
        $srcSet[$sid] = true;
        $famSet[$meta[$sid]['family']] = true;
        if ($meta[$sid]['session']) $sessions[$meta[$sid]['session']] = true;
        $statuses[$o['extraction_status']] = true;
        if ($o['section_heading']) $headings[$o['section_heading']] = true;
        foreach ($o['raw_annotations'] ?? [] as $a) if (is_string($a) && trim($a) !== '') $annotations[] = ['occurrence_id' => $oid, 'text' => $a];
        if (!empty($o['raw_explanation'])) $explanations[] = ['occurrence_id' => $oid, 'text' => $o['raw_explanation']];
        foreach ($o['associated_media'] ?? [] as $m) $media[$m] = true;
        // map this occurrence's options to canonical option IDs (by text, never by position)
        $map = [];
        $used = [];
        $oo = occOptions($o);
        foreach ($oo as $k => $op) {
            $l = loose($op['display']);
            $hit = null;
            foreach ($looseOpt as $id => $lt) if ($lt === $l && !isset($used[$id])) { $hit = $id; break; }
            if ($hit === null) {
                $l2 = loose($op['raw']);
                foreach ($looseOpt as $id => $lt) if ($lt === $l2 && !isset($used[$id])) { $hit = $id; break; }
            }
            if ($hit === null) {
                $best = 0; $bid = null;
                foreach ($looseOpt as $id => $lt) {
                    if (isset($used[$id])) continue;
                    similar_text($lt, $l, $pct);
                    if (str_contains($l, $lt) && $lt !== '' || str_contains($lt, $l) && $l !== '') $pct = max($pct, 90);
                    if ($pct > $best) { $best = $pct; $bid = $id; }
                }
                if ($best >= 70) $hit = $bid;
            }
            if ($hit !== null) $used[$hit] = true;
            $map[$k] = $hit;
        }
        $ind = $o['raw_answer_indication'] ?? [];
        $markedIds = [];
        $ok = true;
        foreach ($oo as $k => $op) {
            if (!$op['marked']) continue;
            if ($map[$k] === null) { $ok = false; $unmapped[] = "$oid option " . ($op['label'] ?? $k) . " -> {$q['id']}"; }
            else $markedIds[] = $map[$k];
        }
        sort($markedIds);
        $present = !empty($ind['present']) || $markedIds;
        if ($present) {
            $indications[] = [
                'occurrence_id' => $oid,
                'source_id' => $sid,
                'source_family' => $meta[$sid]['family'],
                'kinds' => $ind['kinds'] ?? [],
                'explicit' => (bool)($ind['explicit'] ?? false),
                'marked_original_labels' => $ind['marked_labels'] ?? [],
                'option_ids' => $markedIds,
                'answer_text' => $ind['answer_text'] ?? null,
                'detail' => $ind['detail'] ?? null,
                'provenance' => in_array($sid, ['SRC-002', 'SRC-012', 'SRC-004']) ? "student's selection during the exam (not an official key)" : 'marked by a student in a study document (not an official key)',
                'option_mapping_complete' => $ok,
            ];
        }
    }
    $status = isset($statuses['partially_illegible']) && count($statuses) === 1 ? 'partially_illegible'
        : ($rep['extraction_status'] ?? 'complete');
    $fmt = $rep['question_format'] ?? 'other';
    if (count($options) >= 2 && $status === 'complete') $completeness = 'complete';
    elseif (count($options) >= 2) $completeness = $status;                // incomplete / partially_illegible but has options
    elseif (in_array($fmt, ['topic_prompt'])) $completeness = 'topic_prompt_only';
    elseif ($status === 'incomplete' || $status === 'partially_illegible' || $status === 'illegible') $completeness = $status;
    else $completeness = 'no_options';

    $draft[] = [
        'question_id' => $q['id'],
        'extracted_format' => $fmt,
        'negative_stem' => (bool)($rep['negative_stem'] ?? false),
        'language' => $rep['language'] ?? 'en',
        'original_question_text' => $rep['raw_question_text'],
        'display_question_text' => $rep['display_question_text'] ?? $rep['raw_question_text'],
        'options' => $options,
        'representative_occurrence_id' => $rep['occurrence_id'],
        'original_answer_indications' => $indications,
        'source_annotations' => $annotations,
        'source_explanations' => $explanations,
        'source_section_headings' => array_keys($headings),
        'source_occurrence_ids' => $q['occ_ids'],
        'source_occurrence_count' => count($q['occ_ids']),
        'distinct_source_count' => count($srcSet),
        'distinct_source_families' => count($famSet),
        'source_ids' => array_keys($srcSet),
        'independently_identified_exam_sessions' => (function ($s) { $k = array_keys($s); sort($k); return $k; })($sessions),
        'variant_group_id' => $variantOf[$q['id']] ?? null,
        'potential_duplicate_of' => array_keys($potDupOf[$q['id']] ?? []),
        'associated_media' => array_keys($media),
        'completeness_status' => $completeness,
        'shuffle' => shuffleSafety($options),
        'merged_cluster_count' => count($q['members']),
    ];
}

// ---------- integrity ----------
$seen = [];
foreach ($draft as $q) foreach ($q['source_occurrence_ids'] as $id) $seen[$id] = ($seen[$id] ?? 0) + 1;
$missing = array_diff(array_keys($occById), array_keys($seen));
$dupe = array_keys(array_filter($seen, fn($n) => $n > 1));

file_put_contents("$bank/work/canonical_draft.json", json_encode([
    'questions' => $draft, 'merge_log' => $reasons, 'unmapped_marked_options' => $unmapped, 'decision_errors' => $decisionErrors,
], $J));

// ---------- blind batches for classification / answering ----------
@mkdir("$bank/work/classify", 0777, true);
array_map('unlink', glob("$bank/work/classify/batch_*.json"));
$per = 24;
foreach (array_chunk($draft, $per) as $k => $chunk) {
    $rows = array_map(fn($q) => [
        'question_id' => $q['question_id'],
        'extracted_format' => $q['extracted_format'],
        'completeness' => $q['completeness_status'],
        'stem' => $q['display_question_text'],
        'options' => array_map(fn($o) => ['id' => $o['id'], 'text' => $o['text']], $q['options']),
        'source_section_headings' => $q['source_section_headings'],
        'has_image' => (bool)array_filter($q['associated_media'], fn($m) => str_contains($m, '/media/')),
    ], $chunk);
    file_put_contents(sprintf("$bank/work/classify/batch_%02d.json", $k + 1), json_encode($rows, $J));
}

$sh = [];
$cs = [];
foreach ($draft as $q) { $sh[$q['shuffle']['status']] = ($sh[$q['shuffle']['status']] ?? 0) + 1; $cs[$q['completeness_status']] = ($cs[$q['completeness_status']] ?? 0) + 1; }
printf("occurrences %d -> exact clusters %d -> canonical questions %d\n", count($occs), count($clusters), count($draft));
printf("variant groups %d (questions in a group: %d); potential-duplicate links %d\n", $vn, count($variantOf), count($potDupOf));
printf("occurrences unmapped: %d, mapped twice: %d; marked options without canonical option: %d; decision errors: %d\n", count($missing), count($dupe), count($unmapped), count($decisionErrors));
echo "completeness: ", json_encode($cs), "\nshuffle: ", json_encode($sh), "\n";
printf("classification batches: %d\n", ceil(count($draft) / $per));

<?php
/**
 * Phase 4a — conservative deduplication, deterministic part.
 *
 *   php tools/bank/cluster_occurrences.php
 *
 * 1. Exact clusters: occurrences whose stem and option SET are identical after removing
 *    case, punctuation and whitespace (formatting / numbering / option-order differences only).
 * 2. Candidate families: exact clusters with similar stems, to be judged one by one
 *    (same question vs. variant vs. different) by a reviewer. Nothing is merged here on similarity.
 *
 * Writes bank/work/dedup/clusters.json and bank/work/dedup/family_batch_NN.json
 */
ini_set('memory_limit', '2G');
$bank = dirname(__DIR__, 2) . '/bank';
$J = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
$occ = json_decode(file_get_contents("$bank/question_occurrences.json"), true)['occurrences'];
@mkdir("$bank/work/dedup", 0777, true);
array_map('unlink', glob("$bank/work/dedup/family_batch_*.json"));

function loose(string $s): string
{
    $s = mb_strtolower($s);
    $s = strtr($s, ['’' => "'", '‘' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-']);
    return preg_replace('/[^\p{L}\p{N}]+/u', '', $s);
}
function tokens(string $s): array
{
    $s = mb_strtolower($s);
    preg_match_all('/[\p{L}\p{N}]{3,}/u', $s, $m);
    static $stop = ['the' => 1, 'and' => 1, 'which' => 1, 'following' => 1, 'are' => 1, 'for' => 1, 'with' => 1, 'what' => 1, 'that' => 1, 'not' => 0];
    $t = [];
    foreach ($m[0] as $w) if (empty($stop[$w])) $t[$w] = true;
    return $t;
}
function optTexts(array $o): array
{
    $ops = $o['display_options'] ?: $o['raw_options'];
    $out = [];
    foreach ($ops ?? [] as $op) $out[] = (string)($op['text'] ?? '');
    return $out;
}

// ---- 1. exact clusters ----
$clusters = [];
foreach ($occ as $o) {
    $stem = (string)($o['display_question_text'] ?? $o['raw_question_text'] ?? '');
    $ops = array_map('loose', optTexts($o));
    sort($ops);
    $key = loose($stem) . '||' . implode('|', $ops);
    if (loose($stem) === '') $key = 'EMPTY-' . $o['occurrence_id'];   // never merge empty stems
    $clusters[$key][] = $o;
}
$list = [];
$n = 0;
foreach ($clusters as $key => $members) {
    $n++;
    // representative: most complete, cleanest source
    usort($members, function ($a, $b) {
        $rank = fn($x) => [
            $x['extraction_status'] === 'complete' ? 0 : 1,
            in_array($x['source_id'], ['SRC-003', 'SRC-011', 'SRC-007']) ? 1 : 0,   // OCR / low-res sources last
            -count($x['raw_options']),
            $x['occurrence_id'],
        ];
        return $rank($a) <=> $rank($b);
    });
    $rep = $members[0];
    $list[] = [
        'cluster_id' => sprintf('C%04d', $n),
        'occurrence_ids' => array_column($members, 'occurrence_id'),
        'sources' => array_values(array_unique(array_column($members, 'source_id'))),
        'representative' => $rep['occurrence_id'],
        'format' => $rep['question_format'],
        'stem' => (string)($rep['display_question_text'] ?? $rep['raw_question_text']),
        'options' => optTexts($rep),
        'section' => $rep['section_heading'],
    ];
}
// stable order: by first occurrence id
usort($list, fn($a, $b) => min($a['occurrence_ids']) <=> min($b['occurrence_ids']));
foreach ($list as $i => &$c) $c['cluster_id'] = sprintf('C%04d', $i + 1);
unset($c);

// ---- 2. candidate families ----
$N = count($list);
$tok = [];
$lo = [];
foreach ($list as $i => $c) { $tok[$i] = tokens($c['stem']); $lo[$i] = loose($c['stem']); }
$parent = range(0, $N - 1);
$find = function ($x) use (&$parent, &$find) { return $parent[$x] === $x ? $x : ($parent[$x] = $find($parent[$x])); };
$sim = function (int $i, int $j) use ($tok, $lo): float {
    $a = $tok[$i]; $b = $tok[$j];
    if (!$a || !$b) return 0.0;
    $inter = count(array_intersect_key($a, $b));
    $jac = $inter / (count($a) + count($b) - $inter);
    if ($jac >= 0.6) return $jac;
    if ($jac >= 0.3 && max(strlen($lo[$i]), strlen($lo[$j])) < 400) {
        similar_text($lo[$i], $lo[$j], $pct);
        return max($jac, $pct >= 82 ? $pct / 100 : 0);
    }
    return $jac;
};
// inverted index to limit comparisons
$index = [];
foreach ($tok as $i => $t) foreach ($t as $w => $_) $index[$w][] = $i;
$pairs = [];
foreach ($index as $w => $ids) {
    if (count($ids) > 250) continue; // very common word
    $c = count($ids);
    for ($x = 0; $x < $c; $x++) for ($y = $x + 1; $y < $c; $y++) $pairs[$ids[$x] . ':' . $ids[$y]] = true;
}
$edges = 0;
foreach ($pairs as $p => $_) {
    [$i, $j] = array_map('intval', explode(':', $p));
    // short stems (topic prompts) only pair when identical after loosening
    $short = min(count($tok[$i]), count($tok[$j])) <= 2;
    $s = $short ? ($lo[$i] === $lo[$j] ? 1.0 : 0.0) : $sim($i, $j);
    if ($s >= 0.6) { $parent[$find($i)] = $find($j); $edges++; }
}
$fam = [];
for ($i = 0; $i < $N; $i++) $fam[$find($i)][] = $i;
$families = array_values(array_filter($fam, fn($f) => count($f) > 1));
usort($families, fn($a, $b) => $a[0] <=> $b[0]);

file_put_contents("$bank/work/dedup/clusters.json", json_encode(['total_occurrences' => count($occ), 'clusters' => $list], $J));

// batches for review: ~45 clusters per batch, families kept whole (split very large ones in slices of 14 sorted by stem)
$batches = [];
$cur = [];
$size = 0;
$fid = 0;
$emit = function (array $idxs) use (&$cur, &$size, &$batches, &$fid, $list) {
    $fid++;
    $cur[] = ['family_id' => sprintf('F%04d', $fid), 'clusters' => array_map(fn($i) => [
        'cluster_id' => $list[$i]['cluster_id'], 'occurrences' => count($list[$i]['occurrence_ids']),
        'sources' => $list[$i]['sources'], 'format' => $list[$i]['format'],
        'stem' => $list[$i]['stem'], 'options' => $list[$i]['options'],
    ], $idxs)];
    $size += count($idxs);
    if ($size >= 45) { $batches[] = $cur; $cur = []; $size = 0; }
};
foreach ($families as $f) {
    if (count($f) > 14) {
        usort($f, fn($a, $b) => strcmp($lo[$a], $lo[$b]));
        foreach (array_chunk($f, 14) as $slice) if (count($slice) > 1) $emit($slice);
    } else $emit($f);
}
if ($cur) $batches[] = $cur;
foreach ($batches as $k => $b) file_put_contents(sprintf("$bank/work/dedup/family_batch_%02d.json", $k + 1), json_encode($b, $J));

$inFam = array_sum(array_map('count', $families));
printf("occurrences %d -> exact clusters %d (multi-occurrence %d)\n", count($occ), $N, count(array_filter($list, fn($c) => count($c['occurrence_ids']) > 1)));
printf("candidate families %d covering %d clusters (largest %d), %d review batches\n", count($families), $inFam, $families ? max(array_map('count', $families)) : 0, count($batches));

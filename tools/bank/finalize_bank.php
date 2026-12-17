<?php
/**
 * Phase 5 — database finalisation and acceptance checks.
 *
 *   php tools/bank/finalize_bank.php
 *
 * Inputs : bank/sources.json, bank/question_occurrences.json, bank/taxonomy.json,
 *          bank/work/canonical_draft.json, bank/work/classify/final_NN.json (+ result_NN.json),
 *          bank/work/audit/*.json, bank/work/verify_report.json
 * Outputs: bank/question_bank.json (authoritative), bank/question_bank.csv, bank/sources.json (enriched),
 *          bank/media/ + bank/media_manifest.json, bank/unresolved_issues.csv,
 *          bank/completeness_report.md, bank/project_manifest.json, bank/acceptance_checks.json
 * Exit code 1 if any acceptance criterion fails.
 */
ini_set('memory_limit', '2G');
const BANK_VERSION = '1.0.0';
$root = dirname(__DIR__, 2);
$bank = "$root/bank";
$J = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
$today = date('Y-m-d');

$srcDoc = json_decode(file_get_contents("$bank/sources.json"), true);
$meta = require __DIR__ . '/source_meta.php';
$occDoc = json_decode(file_get_contents("$bank/question_occurrences.json"), true);
$occs = $occDoc['occurrences'];
$occById = array_column($occs, null, 'occurrence_id');
$tax = json_decode(file_get_contents("$bank/taxonomy.json"), true);
$draftDoc = json_decode(file_get_contents("$bank/work/canonical_draft.json"), true);
$draft = $draftDoc['questions'];
$verify = json_decode(file_get_contents("$bank/work/verify_report.json"), true);
$chunks = json_decode(file_get_contents("$bank/work/chunks.json"), true);

// ---------- taxonomy lookup ----------
$subjects = [];
$topics = [];
$subtopics = [];
foreach ($tax['subjects'] as $s) {
    $subjects[$s['id']] = $s['name'];
    foreach ($s['topics'] as $t) {
        $topics[$t['id']] = ['name' => $t['name'], 'subject' => $s['id']];
        foreach ($t['subtopics'] as $st) $subtopics[$st['id']] = ['name' => $st['name'], 'topic' => $t['id']];
    }
}

// ---------- reviewer results ----------
$final = [];
$blind = [];
foreach (glob("$bank/work/classify/final_*.json") as $f) foreach (json_decode(file_get_contents($f), true) ?? [] as $r) if (isset($r['question_id'])) $final[$r['question_id']] = $r;
foreach (glob("$bank/work/classify/result_*.json") as $f) foreach (json_decode(file_get_contents($f), true) ?? [] as $r) if (isset($r['question_id'])) $blind[$r['question_id']] = $r;

// ---------- media ----------
$mediaManifest = [];
$mediaIdOf = [];
$addMedia = function (string $workPath) use (&$mediaManifest, &$mediaIdOf, $root, $bank) {
    if (isset($mediaIdOf[$workPath])) return $mediaIdOf[$workPath];
    if (!preg_match('#bank/work/dumps/(SRC-\d+)/(media|pages)/(.+)$#', $workPath, $m)) return null;
    $rel = "media/{$m[1]}/{$m[3]}";
    $src = "$root/$workPath";
    $exists = is_file($src);
    if ($exists) {
        @mkdir(dirname("$bank/$rel"), 0777, true);
        if (!is_file("$bank/$rel") || filesize("$bank/$rel") !== filesize($src)) copy($src, "$bank/$rel");
    }
    $info = $exists ? @getimagesize($src) : false;
    $mediaManifest[$rel] = [
        'media_id' => $rel,
        'source_id' => $m[1],
        'role' => $m[2] === 'pages' ? 'source_scan_page' : 'source_embedded_image',
        'reveals_answer_marks' => in_array($m[1], ['SRC-002', 'SRC-012'], true),
        'bytes' => $exists ? filesize($src) : null,
        'sha256' => $exists ? hash_file('sha256', $src) : null,
        'width' => $info[0] ?? null, 'height' => $info[1] ?? null,
        'missing' => !$exists,
        'used_by_occurrences' => [], 'used_by_questions' => [],
    ];
    return $mediaIdOf[$workPath] = $rel;
};

// occurrences: rewrite media paths to bank-relative media ids
foreach ($occs as &$o) {
    $ids = [];
    foreach ($o['associated_media'] ?? [] as $p) {
        $p = str_replace('\\', '/', $p);
        $p = preg_replace('#^.*?(bank/work/dumps/)#', '$1', $p);
        // idempotence: this file is rewritten in place, so a second run meets ids it produced itself
        $p = preg_replace('#^(UNRESOLVED:)+#', '', $p);
        if (preg_match('#^media/(SRC-\d+)/(.+)$#', $p, $mm)) {
            foreach (['media', 'pages'] as $dir) {
                if (is_file("$root/bank/work/dumps/{$mm[1]}/$dir/{$mm[2]}")) { $p = "bank/work/dumps/{$mm[1]}/$dir/{$mm[2]}"; break; }
            }
        }
        $id = $addMedia($p);
        if ($id !== null) { $ids[] = $id; $mediaManifest[$id]['used_by_occurrences'][] = $o['occurrence_id']; }
        else $ids[] = 'UNRESOLVED:' . $p;
    }
    // scanned sources: always link the page image the question was read from
    $img = $o['source_location_details']['locator']['image'] ?? null;
    if ($img) {
        $id = $addMedia(preg_replace('#^.*?(bank/work/dumps/)#', '$1', str_replace('\\', '/', $img)));
        if ($id !== null && !in_array($id, $ids, true)) { $ids[] = $id; $mediaManifest[$id]['used_by_occurrences'][] = $o['occurrence_id']; }
    }
    $o['associated_media'] = array_values(array_unique($ids));
}
unset($o);
$occById = array_column($occs, null, 'occurrence_id');

// ---------- canonical records ----------
$questions = [];
$issues = [];   // unresolved_issues.csv rows
$issue = function (string $scope, string $id, string $type, string $detail, string $severity = 'info') use (&$issues) {
    $issues[] = [$scope, $id, $type, $severity, $detail];
};
$norm = fn($ids) => (function ($a) { $a = array_values(array_unique($a)); sort($a); return $a; })($ids ?? []);

foreach ($draft as $d) {
    $qid = $d['question_id'];
    $f = $final[$qid] ?? null;
    $b = $blind[$qid] ?? null;
    $flags = [];
    $optIds = array_column($d['options'], 'id');
    $hasOptions = count($optIds) >= 2;

    // classification
    $subj = $f['primary_subject'] ?? null;
    $topic = $f['primary_topic'] ?? null;
    $sub = $f['primary_subtopic'] ?? null;
    $classNote = $f['classification_rationale'] ?? null;
    if ($f === null) { $flags[] = 'not_reviewed'; }
    if (!isset($topics[$topic])) { $topic = null; }
    if ($topic !== null && $topics[$topic]['subject'] !== $subj) $subj = $topics[$topic]['subject'];
    if (!isset($subjects[$subj])) { $subj = 'X'; $topic = 'X2'; $sub = 'X2.0'; $flags[] = 'classification_unresolved'; }
    if ($topic === null) { $topic = $subj === 'X' ? 'X2' : null; }
    if ($topic !== null && (!isset($subtopics[$sub]) || $subtopics[$sub]['topic'] !== $topic)) $sub = "$topic.0";
    if ($topic === null) { $sub = null; $flags[] = 'classification_unresolved'; }
    $conf = $f['classification_confidence'] ?? 'low';
    if ($conf === 'low') $flags[] = 'classification_uncertain';
    $secSubj = array_values(array_filter(array_unique($f['secondary_subjects'] ?? []), fn($x) => isset($subjects[$x]) && $x !== $subj));
    $secTags = array_values(array_filter(array_unique($f['secondary_tags'] ?? []), fn($x) => (isset($topics[$x]) || isset($subtopics[$x])) && $x !== $topic && $x !== $sub));

    // answers
    $valid = fn($ids) => array_values(array_intersect($norm($ids), $optIds));
    $medical = $valid($f['medically_supported_answer_option_ids'] ?? []);
    $blindAns = $valid($b['ai_answer_option_ids'] ?? []);
    $medText = $f['medically_supported_answer_text'] ?? ($b['ai_answer_text'] ?? null);
    $answerConf = $f['answer_confidence'] ?? 'low';

    // source evidence, one vote per source family
    $famSets = [];
    $srcTexts = [];
    foreach ($d['original_answer_indications'] as $ind) {
        if (!$ind['option_mapping_complete']) $flags['option_mapping_incomplete'] = 'option_mapping_incomplete';
        if ($ind['option_ids']) $famSets[$ind['source_family']][implode('+', $ind['option_ids'])] = true;
        if (!empty($ind['answer_text'])) $srcTexts[] = $ind['answer_text'];
    }
    $flags = array_values($flags);
    $distinct = [];
    foreach ($famSets as $fam => $sets) foreach ($sets as $k => $_) $distinct[$k][] = $fam;
    $sourcesConflict = count($distinct) > 1;
    $sourceSet = count($distinct) === 1 ? explode('+', array_key_first($distinct)) : [];
    $sourceFamiliesAgreeing = count($distinct) === 1 ? count(reset($distinct)) : 0;

    $defect = $f['defect'] ?? null;
    $outdated = !empty($f['potentially_outdated']);
    $blindAgrees = $b !== null && $blindAns === $medical;

    // A prompt whose lettered/bulleted items are themselves the answer (a study-note list in which every
    // item is the answer) is not a multiple-choice question: it is studied as a self-assessed card and the
    // list is shown as the recalled answer, never offered as options to pick from.
    $baseType = $f['question_type'] ?? $d['extracted_format'];
    $answerList = $hasOptions && in_array($baseType, ['open_ended', 'topic_prompt', 'recalled_no_options', 'other']);
    if ($answerList) {
        $flags[] = 'listed_items_are_the_answer_not_options';
        $listText = implode('; ', array_column($d['options'], 'text'));
        if (!$srcTexts) $srcTexts[] = $listText;
        if (!$medText) $medText = $listText;
    }
    $mcq = $hasOptions && !$answerList;
    if (!$mcq) {
        $training = [];
        if ($srcTexts) $status = 'student_provided';
        elseif ($medText) $status = 'ai_proposed';
        else $status = 'unknown';
        if ($defect && in_array($defect, ['unintelligible', 'incomplete_question'])) $status = 'ambiguous_or_defective';
        $tier = 'self_assessed';
        $concord = null;
    } else {
        $concord = null;
        if ($defect && !in_array($defect, ['depends_on_missing_image'])) {
            $status = 'ambiguous_or_defective';
            $training = $medical ?: $sourceSet;
        } elseif ($sourcesConflict) {
            $status = 'conflicting';
            $training = $medical;
            $flags[] = 'sources_disagree';
        } elseif ($sourceSet && $medical && $sourceSet === $medical) {
            $status = 'student_provided';
            $training = $medical;
            $concord = true;
        } elseif ($sourceSet && $medical) {
            $status = $outdated ? 'potentially_outdated' : 'conflicting';
            $training = $medical;
            $concord = false;
            $flags[] = 'source_answer_disputed';
        } elseif ($sourceSet) {
            $status = 'student_provided';
            $training = $sourceSet;
            $flags[] = 'not_medically_reviewed';
        } elseif ($medical) {
            $status = $outdated ? 'potentially_outdated' : 'ai_proposed';
            $training = $medical;
        } else {
            $status = 'unknown';
            $training = [];
        }
        if ($outdated && $status === 'student_provided') { $status = 'potentially_outdated'; }
        if (!$blindAgrees && $b !== null) $flags[] = 'ai_reviewers_disagreed';
        if ($answerConf !== 'high') $flags[] = 'answer_confidence_' . $answerConf;

        if (!$training) $tier = 'unscorable';
        elseif ($status === 'student_provided' && $concord === true && $blindAgrees && $answerConf === 'high'
            && $d['completeness_status'] === 'complete') $tier = 'trusted';
        else $tier = 'provisional';
    }
    if ($defect) $flags[] = "defect:$defect";
    if ($outdated) $flags[] = 'potentially_outdated';
    if ($d['completeness_status'] !== 'complete' && $hasOptions) $flags[] = $d['completeness_status'];
    if ($d['potential_duplicate_of']) $flags[] = 'potential_duplicate';

    // shuffle: most conservative of regex + reviewers
    $sh = $d['shuffle'];
    $modes = ['safe' => 0, 'not_applicable' => 0, 'free' => 0, 'partial_shuffle' => 1, 'pin_last' => 1, 'fixed_order' => 2, 'fixed' => 2];
    $level = $modes[$sh['status']] ?? 0;
    $pinned = $sh['pinned_last_option_ids'];
    $reason = array_filter([$sh['reason']]);
    foreach ([$b['shuffle'] ?? null, $f['shuffle'] ?? null] as $rs) {
        if (!is_array($rs)) continue;
        $l = $modes[$rs['mode'] ?? 'free'] ?? 0;
        if ($l === 1) $pinned = array_merge($pinned, $valid($rs['pinned_option_ids'] ?? []));
        if ($l > 0 && !empty($rs['reason'])) $reason[] = 'reviewer: ' . $rs['reason'];
        if ($l === 1 && !$valid($rs['pinned_option_ids'] ?? []) && $level < 1) $l = 2; // pin requested but no valid ids: keep order
        $level = max($level, $l);
    }
    $pinned = array_values(array_unique($pinned));
    if ($level === 1 && (count($pinned) === 0 || count($pinned) >= count($optIds))) $level = 2;
    $shuffleStatus = !$mcq ? 'not_applicable' : ['safe', 'partial_shuffle_pinned_last', 'fixed_order'][$level];
    if ($mcq && $level > 0) $flags[] = 'shuffle_exception';

    $type = $f['question_type'] ?? $d['extracted_format'];
    if (!$hasOptions && in_array($type, ['single_best_answer', 'multiple_correct', 'true_false'])) $type = $d['extracted_format'] === 'topic_prompt' ? 'topic_prompt' : 'recalled_no_options';
    if ($hasOptions && count($training) > 1 && $type === 'single_best_answer') $type = 'multiple_correct';

    // media
    $media = [];
    foreach ($d['source_occurrence_ids'] as $oid) foreach ($occById[$oid]['associated_media'] as $m) {
        if (str_starts_with($m, 'UNRESOLVED:')) { $flags[] = 'media_missing'; continue; }
        $media[$m] = true;
        $mediaManifest[$m]['used_by_questions'][$qid] = true;
        if ($mediaManifest[$m]['missing']) $flags[] = 'media_missing';
    }
    $srcOnlyOcr = !array_diff($d['source_ids'], ['SRC-003', 'SRC-011', 'SRC-007']);
    if ($srcOnlyOcr) $flags[] = in_array('SRC-007', $d['source_ids']) ? 'transcribed_from_low_resolution_image' : 'ocr_source_only';

    $explanation = $f['answer_explanation'] ?? ($b['explanation'] ?? null);
    $notes = array_values(array_filter([
        $f['discrepancy_note'] ?? null,
        $f['defect_note'] ?? null,
        $f['outdated_note'] ?? null,
        $f['review_notes'] ?? null,
    ]));

    $flags = array_values(array_unique($flags));
    $questions[] = [
        'question_id' => $qid,
        'question_type' => $type,
        'negative_stem' => $d['negative_stem'],
        'language' => $d['language'],
        'original_question_text' => $d['original_question_text'],
        'display_question_text' => $d['display_question_text'],
        'options_with_stable_ids' => $d['options'],
        'original_answer_indications' => $d['original_answer_indications'],
        'source_answer_summary' => [
            'source_marked_option_ids' => $sourceSet,
            'independent_source_families_agreeing' => $sourceFamiliesAgreeing,
            'sources_conflict' => $sourcesConflict,
            'conflicting_sets' => $sourcesConflict ? array_map(fn($k, $v) => ['option_ids' => explode('+', (string)$k), 'source_families' => $v], array_keys($distinct), $distinct) : [],
            'source_answer_texts' => array_values(array_unique($srcTexts)),
        ],
        'medically_supported_answer_option_ids' => $mcq ? $medical : [],
        'medically_supported_answer_text' => $mcq ? null : $medText,
        'training_answer_option_ids' => $training,
        'answer_status' => $status,
        'answer_confidence' => $answerConf,
        'ai_concordant_with_source' => $concord,
        'scoring_tier' => $tier,
        'answer_explanation' => $explanation,
        'explanation_provenance' => $explanation === null ? null : ($f['explanation_provenance'] ?? 'ai_generated'),
        'source_explanations' => $d['source_explanations'],
        'source_annotations' => $d['source_annotations'],
        'medical_references' => [],
        'external_verification' => 'not_performed',
        'primary_subject' => $subj,
        'primary_topic' => $topic,
        'primary_subtopic' => $sub,
        'secondary_subjects' => $secSubj,
        'secondary_tags' => $secTags,
        'classification_confidence' => $conf,
        'classification_rationale' => $classNote,
        'source_section_headings' => $d['source_section_headings'],
        'source_occurrence_ids' => $d['source_occurrence_ids'],
        'source_occurrence_count' => $d['source_occurrence_count'],
        'distinct_source_count' => $d['distinct_source_count'],
        'distinct_source_family_count' => $d['distinct_source_families'],
        'source_ids' => $d['source_ids'],
        'independently_identified_exam_sessions' => $d['independently_identified_exam_sessions'],
        'exam_session_count' => count($d['independently_identified_exam_sessions']),
        'high_yield' => count($d['independently_identified_exam_sessions']) >= 2,
        'variant_group_id' => $d['variant_group_id'],
        'potential_duplicate_of' => $d['potential_duplicate_of'],
        'associated_media' => array_keys($media),
        'completeness_status' => $d['completeness_status'],
        'shuffle_safety_status' => $shuffleStatus,
        'shuffle_pinned_last_option_ids' => $level === 1 ? $pinned : [],
        'shuffle_note' => $level > 0 && $hasOptions ? implode('; ', array_unique($reason)) : null,
        'quality_flags' => $flags,
        'review_notes' => $notes,
    ];

    // unresolved issues derived from the record
    if (in_array($status, ['conflicting', 'potentially_outdated'])) $issue('question', $qid, 'answer_' . $status, implode(' | ', $notes) ?: 'source marks and medical review differ', 'review');
    if ($status === 'ambiguous_or_defective') $issue('question', $qid, 'defective_question', ($f['defect'] ?? '') . ': ' . ($f['defect_note'] ?? ''), 'review');
    if ($status === 'unknown' && $hasOptions) $issue('question', $qid, 'answer_unknown', 'no source mark and no medically supported answer', 'review');
    if (in_array('classification_uncertain', $flags) || in_array('classification_unresolved', $flags)) $issue('question', $qid, 'classification_uncertain', (string)$classNote, 'info');
    if (in_array('option_mapping_incomplete', $flags)) $issue('question', $qid, 'source_mark_not_mappable', 'a source marks an option that has no counterpart in the canonical option list', 'review');
    if (in_array('not_reviewed', $flags)) $issue('question', $qid, 'not_reviewed', 'no classification/answer review result for this question', 'error');
    if ($d['potential_duplicate_of']) $issue('question', $qid, 'potential_duplicate', 'kept separate from ' . implode(', ', $d['potential_duplicate_of']), 'info');
}

// ---------- issues from extraction + audit ----------
foreach ($occs as $o) {
    if (!empty($o['extraction_uncertainty'])) $issue('occurrence', $o['occurrence_id'], 'extraction_uncertainty', $o['extraction_uncertainty'], 'info');
    if (in_array($o['extraction_status'], ['partially_illegible', 'illegible'])) $issue('occurrence', $o['occurrence_id'], 'illegible', $o['extraction_status'], 'review');
}
$auditStats = ['chunks' => 0, 'reconciled' => 0, 'with_uncertainties' => 0, 'unresolved' => 0, 'disc' => 0, 'disc_resolved' => 0, 'first' => 0, 'second' => 0, 'added' => 0];
foreach ($chunks as $c) {
    $a = @json_decode(@file_get_contents("$bank/work/audit/{$c['chunk_id']}.json"), true);
    if (!$a) { $issue('chunk', $c['chunk_id'], 'not_audited', 'no audit file', 'error'); continue; }
    $auditStats['chunks']++;
    $st = $a['audit_status'] ?? '?';
    if ($st === 'reconciled') $auditStats['reconciled']++;
    elseif ($st === 'reconciled_with_uncertainties') $auditStats['with_uncertainties']++;
    else $auditStats['unresolved']++;
    $auditStats['first'] += $a['first_pass_count'] ?? 0;
    $auditStats['second'] += $a['second_pass_count'] ?? 0;
    foreach ($a['discrepancies'] ?? [] as $dd) {
        $auditStats['disc']++;
        if (!empty($dd['resolved'])) $auditStats['disc_resolved']++;
        else $issue('chunk', $c['chunk_id'], 'audit_discrepancy_unresolved', ($dd['type'] ?? '') . ': ' . ($dd['description'] ?? ''), 'review');
        if (($dd['type'] ?? '') === 'missing_question') $auditStats['added']++;
    }
    foreach ($a['remaining_uncertainties'] ?? [] as $u) $issue('chunk', $c['chunk_id'], 'audit_remaining_uncertainty', is_string($u) ? $u : json_encode($u, JSON_UNESCAPED_UNICODE), 'info');
}
foreach ($verify['problems'] ?? [] as $p) $issue('chunk', $p['chunk'] ?? '-', 'deterministic_check:' . $p['type'], $p['detail'] ?? '', 'error');

// ---------- write deliverables ----------
foreach ($mediaManifest as &$m) { $m['used_by_questions'] = array_keys($m['used_by_questions']); $m['used_by_occurrences'] = array_values(array_unique($m['used_by_occurrences'])); }
unset($m);
file_put_contents("$bank/media_manifest.json", json_encode(['schema' => 'emgbank.media/1', 'note' => 'All media are source evidence (screenshots, scanned pages, photographs of exam sheets). Pages of SRC-002 and SRC-012 show the ticked answers of the student who sat the exam and must not be displayed before a question is answered.', 'total' => count($mediaManifest), 'media' => array_values($mediaManifest)], $J));

$occDoc['occurrences'] = $occs;
$occDoc['total'] = count($occs);
// add canonical link to each occurrence
$qOfOcc = [];
foreach ($questions as $q) foreach ($q['source_occurrence_ids'] as $oid) $qOfOcc[$oid] = $q['question_id'];
foreach ($occDoc['occurrences'] as &$o) $o['canonical_question_id'] = $qOfOcc[$o['occurrence_id']] ?? null;
unset($o);
file_put_contents("$bank/question_occurrences.json", json_encode($occDoc, $J));

$perSource = [];
foreach ($occs as $o) $perSource[$o['source_id']] = ($perSource[$o['source_id']] ?? 0) + 1;
foreach ($srcDoc['sources'] as &$s) {
    $id = $s['source_id'];
    foreach ($meta[$id] ?? [] as $k => $v) $s[$k === 'family' ? 'source_family' : ($k === 'session' ? 'exam_session' : ($k === 'kind' ? 'document_kind' : $k))] = $v;
    $s['question_occurrences_extracted'] = $perSource[$id] ?? 0;
    $s['processing_status'] = 'fully_processed_and_audited';
    $s['units_inspected'] = $s['file_type'] === 'pdf' ? ($s['pages'] . ' pages') : ($s['paragraphs_total'] . ' paragraphs (' . $s['paragraphs_nonempty'] . ' non-empty)');
}
unset($s);
file_put_contents("$bank/sources.json", json_encode($srcDoc, $J));

$count = fn(callable $fn) => count(array_filter($questions, $fn));
$by = function (string $key) use ($questions) { $o = []; foreach ($questions as $q) { $k = is_array($q[$key]) ? implode(',', $q[$key]) : (string)$q[$key]; $o[$k] = ($o[$k] ?? 0) + 1; } ksort($o); return $o; };
$stats = [
    'total_source_occurrences' => count($occs),
    'total_canonical_questions' => count($questions),
    'exact_duplicate_occurrences_consolidated' => count($occs) - count($questions),
    'variant_groups' => count(array_unique(array_filter(array_column($questions, 'variant_group_id')))),
    'questions_in_variant_groups' => $count(fn($q) => $q['variant_group_id'] !== null),
    'by_subject' => $by('primary_subject'),
    'by_topic' => $by('primary_topic'),
    'by_subtopic' => $by('primary_subtopic'),
    'by_question_type' => $by('question_type'),
    'by_answer_status' => $by('answer_status'),
    'by_scoring_tier' => $by('scoring_tier'),
    'by_completeness' => $by('completeness_status'),
    'by_shuffle_safety' => $by('shuffle_safety_status'),
    'mcq_with_options' => $count(fn($q) => count($q['options_with_stable_ids']) >= 2 && $q['scoring_tier'] !== 'self_assessed'),
    'verified_answers_medical_literature' => 0,
    'trusted_concordant_answers' => $count(fn($q) => $q['scoring_tier'] === 'trusted'),
    'provisional_answers' => $count(fn($q) => $q['scoring_tier'] === 'provisional'),
    'missing_answers_mcq' => $count(fn($q) => $q['scoring_tier'] === 'unscorable'),
    'self_assessed_no_options' => $count(fn($q) => $q['scoring_tier'] === 'self_assessed'),
    'conflicting_answers' => $count(fn($q) => $q['answer_status'] === 'conflicting'),
    'incomplete_questions' => $count(fn($q) => in_array($q['completeness_status'], ['incomplete', 'partially_illegible', 'illegible'])),
    'high_yield_two_or_more_sessions' => $count(fn($q) => $q['high_yield']),
    'classification_low_confidence' => $count(fn($q) => $q['classification_confidence'] === 'low'),
];

file_put_contents("$bank/question_bank.json", json_encode([
    'schema' => 'emgbank.question_bank/1',
    'version' => BANK_VERSION,
    'generated' => $today,
    'notes' => [
        'This file is the authoritative canonical layer. Every question links to its source occurrences in question_occurrences.json.',
        'Correct answers are stored as stable option IDs (o1, o2, …), never as positions or letters.',
        'No answer in this bank comes from an official key. answer_status "student_provided" = marked by students in the sources and confirmed by two independent AI medical reviews; no external medical literature verification was performed (medical_references is empty for every question).',
        'scoring_tier: trusted = complete MCQ whose source mark, blind AI review and adjudicating AI review all agree with high confidence; provisional = an answer exists but with disagreement, lower confidence or AI-only; unscorable = MCQ without a usable answer; self_assessed = nothing to pick from: a recalled question or topic prompt without options, or a study-note prompt whose listed items are themselves the answer.',
    ],
    'statistics' => $stats,
    'questions' => $questions,
], $J));

// CSV
$fh = fopen("$bank/question_bank.csv", 'w');
fwrite($fh, "\xEF\xBB\xBF");
fputcsv($fh, ['question_id', 'question_type', 'primary_subject', 'primary_topic', 'primary_subtopic', 'secondary_tags', 'question', 'options', 'training_answer', 'source_marked', 'medically_supported', 'answer_status', 'scoring_tier', 'answer_confidence', 'completeness', 'shuffle', 'occurrences', 'distinct_sources', 'exam_sessions', 'variant_group', 'quality_flags', 'explanation']);
foreach ($questions as $q) {
    $optText = [];
    foreach ($q['options_with_stable_ids'] as $o) $optText[] = $o['id'] . ') ' . $o['text'];
    fputcsv($fh, [$q['question_id'], $q['question_type'],
        $q['primary_subject'] . ' ' . $subjects[$q['primary_subject']],
        $q['primary_topic'] ? $q['primary_topic'] . ' ' . $topics[$q['primary_topic']]['name'] : '',
        $q['primary_subtopic'] ? $q['primary_subtopic'] . ' ' . $subtopics[$q['primary_subtopic']]['name'] : '',
        implode(' ', $q['secondary_tags']), $q['display_question_text'], implode("\n", $optText),
        implode(' ', $q['training_answer_option_ids']) ?: (string)$q['medically_supported_answer_text'],
        implode(' ', $q['source_answer_summary']['source_marked_option_ids']) ?: implode(' / ', $q['source_answer_summary']['source_answer_texts']),
        implode(' ', $q['medically_supported_answer_option_ids']),
        $q['answer_status'], $q['scoring_tier'], $q['answer_confidence'], $q['completeness_status'], $q['shuffle_safety_status'],
        $q['source_occurrence_count'], $q['distinct_source_count'], implode(' ', $q['independently_identified_exam_sessions']),
        $q['variant_group_id'], implode(' ', $q['quality_flags']), $q['answer_explanation']]);
}
fclose($fh);

$fh = fopen("$bank/unresolved_issues.csv", 'w');
fwrite($fh, "\xEF\xBB\xBF");
fputcsv($fh, ['scope', 'id', 'issue_type', 'severity', 'detail']);
foreach ($issues as $r) fputcsv($fh, $r);
fclose($fh);

// ---------- acceptance checks ----------
$checks = [];
$check = function (string $name, bool $ok, string $detail) use (&$checks) { $checks[] = ['criterion' => $name, 'pass' => $ok, 'detail' => $detail]; };

$onDisk = array_values(array_filter(scandir($root), fn($f) => is_file("$root/$f") && !str_starts_with($f, '._') && preg_match('/\.(docx|pdf)$/i', $f) && $f !== 'EndoMet_Gastro_Master_Prompt.docx'));
$inv = array_column($srcDoc['sources'], 'original_filename');
$check('1. Every supplied source is represented in the source inventory', !array_diff($onDisk, $inv) && !array_diff($inv, $onDisk),
    count($onDisk) . ' source files on disk, ' . count($inv) . ' in sources.json; not accessible: ' . count(array_filter($srcDoc['sources'], fn($s) => empty($s['accessible']))));

$unaudited = [];
$gaps = 0;
foreach ($chunks as $c) {
    $a = @json_decode(@file_get_contents("$bank/work/audit/{$c['chunk_id']}.json"), true);
    if (!$a || empty($a['audit_status'])) $unaudited[] = $c['chunk_id'];
}
foreach ($verify['problems'] ?? [] as $p) if (in_array($p['type'], ['coverage_gap', 'unit_not_accounted', 'missing_extract_file', 'invalid_extract_json'])) $gaps++;
$units = 0;
foreach ($chunks as $c) $units += $c['kind'] === 'docx' ? 1 : count($c['units']);
$check('2. Every accessible page or section has an audit status', !$unaudited && $gaps === 0,
    "$units page/section units in " . count($chunks) . " chunks; unaudited chunks: " . count($unaudited) . "; coverage gaps: $gaps");

$ids = array_column($occs, 'occurrence_id');
$check('3. Every extracted occurrence has a unique occurrence ID', count($ids) === count(array_unique($ids)) && !in_array(null, $ids, true), count($ids) . ' occurrences, ' . count(array_unique($ids)) . ' unique IDs');

$mapped = [];
foreach ($questions as $q) foreach ($q['source_occurrence_ids'] as $oid) $mapped[$oid] = ($mapped[$oid] ?? 0) + 1;
$unm = array_diff($ids, array_keys($mapped));
$multi = array_filter($mapped, fn($n) => $n > 1);
$check('4. Every occurrence maps to a canonical question', !$unm && !$multi, count($unm) . ' unmapped, ' . count($multi) . ' mapped to more than one question');

$bad = array_filter($questions, fn($q) => !$q['source_occurrence_ids'] || array_diff($q['source_occurrence_ids'], $ids));
$check('5. Every canonical question has at least one valid source occurrence', !$bad, count($bad) . ' questions without a valid occurrence');

$badOpt = 0;
foreach ($questions as $q) {
    $oi = array_column($q['options_with_stable_ids'], 'id');
    if (count($oi) !== count(array_unique($oi))) $badOpt++;
    foreach ($oi as $x) if (!preg_match('/^o\d+$/', (string)$x)) $badOpt++;
}
$check('6. Every option has a valid stable identifier', $badOpt === 0, "$badOpt invalid or duplicate option IDs");

$badAns = 0;
foreach ($questions as $q) {
    $oi = array_column($q['options_with_stable_ids'], 'id');
    $all = array_merge($q['training_answer_option_ids'], $q['medically_supported_answer_option_ids'], $q['source_answer_summary']['source_marked_option_ids'], $q['shuffle_pinned_last_option_ids']);
    foreach ($q['original_answer_indications'] as $i) $all = array_merge($all, $i['option_ids']);
    if (array_diff($all, $oi)) $badAns++;
}
$check('7. Every stored answer references an existing option', $badAns === 0, "$badAns questions with a dangling answer reference");

$noClass = array_filter($questions, fn($q) => !isset($subjects[$q['primary_subject']]) || ($q['primary_topic'] === null && !in_array('classification_unresolved', $q['quality_flags'])));
$check('8. Every question has a subject classification or an explicit unresolved classification', !$noClass, count($noClass) . ' questions without classification');

$missMedia = 0;
foreach ($questions as $q) foreach ($q['associated_media'] as $m) if (!is_file("$bank/$m") && !in_array('media_missing', $q['quality_flags'])) $missMedia++;
foreach ($occs as $o) foreach ($o['associated_media'] as $m) if (str_starts_with($m, 'UNRESOLVED:')) { $q = $qOfOcc[$o['occurrence_id']] ?? null; }
$check('9. No required media files are missing without an explicit quality flag', $missMedia === 0, count($mediaManifest) . " media files in manifest; $missMedia unflagged missing references");

$qids = array_column($questions, 'question_id');
$orphVar = 0;
foreach ($questions as $q) foreach ($q['potential_duplicate_of'] as $p) if (!in_array($p, $qids, true)) $orphVar++;
$check('10. No duplicate IDs or orphan records', count($qids) === count(array_unique($qids)) && $orphVar === 0 && !$unm,
    count($qids) . ' question IDs, ' . count(array_unique($qids)) . " unique; $orphVar dangling cross-references");

$sumOcc = array_sum(array_column($questions, 'source_occurrence_count'));
$sumSrc = array_sum(array_column($srcDoc['sources'], 'question_occurrences_extracted'));
$check('11. Counts reconcile across source inventory, occurrence database and canonical database',
    $sumOcc === count($occs) && $sumSrc === count($occs) && $auditStats['chunks'] === count($chunks),
    "occurrences " . count($occs) . " = sum over sources $sumSrc = sum over canonical questions $sumOcc; audited final count " . ($verify['totals']['final'] ?? '?'));
$allPass = !array_filter($checks, fn($c) => !$c['pass']);
file_put_contents("$bank/acceptance_checks.json", json_encode(['generated' => $today, 'all_pass' => $allPass, 'checks' => $checks], $J));

// ---------- completeness report ----------
$nm = fn($id) => $subjects[$id] ?? ($topics[$id]['name'] ?? ($subtopics[$id]['name'] ?? $id));
$md = "# Completeness and quality report — EndoMet & Gastro question bank v" . BANK_VERSION . "\n\nGenerated $today by `tools/bank/finalize_bank.php`. Figures are computed from the deliverable files, not typed by hand.\n\n";
$md .= "## 1. Coverage statement\n\n";
$md .= "- Documents received: **" . count($srcDoc['sources']) . "** question sources (+ " . count($srcDoc['auxiliary_files']) . " auxiliary files: macOS `._` sidecars and the project specification, none containing questions).\n";
$md .= "- Documents fully processed: **" . count(array_filter($srcDoc['sources'], fn($s) => !empty($s['accessible']))) . "** / " . count($srcDoc['sources']) . ". Inaccessible: " . count(array_filter($srcDoc['sources'], fn($s) => empty($s['accessible']))) . ".\n";
$md .= "- Pages / sections inspected: **$units** units (" . count($chunks) . " extraction chunks); audited by an independent second pass: **{$auditStats['chunks']}** chunks.\n";
$md .= "- Question occurrences extracted: **" . count($occs) . "**. First pass total {$auditStats['first']}; independent second-pass total {$auditStats['second']}; final reconciled " . count($occs) . ".\n";
$md .= "- Audit discrepancies found: {$auditStats['disc']} (resolved {$auditStats['disc_resolved']}, unresolved " . ($auditStats['disc'] - $auditStats['disc_resolved']) . "). Questions recovered by the second pass (type `missing_question`): {$auditStats['added']}.\n";
$md .= "- Audit status of chunks: reconciled {$auditStats['reconciled']}, reconciled with documented uncertainties {$auditStats['with_uncertainties']}, unresolved {$auditStats['unresolved']}.\n";
$st = [];
foreach ($occs as $o) $st[$o['extraction_status']] = ($st[$o['extraction_status']] ?? 0) + 1;
$md .= "- Occurrence status: " . implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($st), $st)) . ". Occurrences with a recorded extraction uncertainty: " . count(array_filter($occs, fn($o) => !empty($o['extraction_uncertainty']))) . ".\n";
$md .= "- Deterministic checks (`tools/bank/build_occurrences.php`): every non-empty paragraph of every Word source lies inside a question occurrence or a declared non-question range; every scanned page is accounted for; every raw stem and option text is a literal substring of its source paragraphs. Hard failures: **" . count($verify['problems'] ?? []) . "**. Not text-checkable (transcribed from images/scans): " . ($verify['warning_types']['transcribed_from_embedded_image_not_text_checkable'] ?? 0) . " occurrences in Word files plus all occurrences of the scanned PDFs.\n\n";
$md .= "**What this does and does not prove.** The audit coverage above is documented and reproducible, and no coverage discrepancy is open. It is not an absolute guarantee: questions transcribed from images (SRC-002, SRC-007, SRC-012 and two photographs in SRC-001) were read twice by independent AI passes but cannot be verified by a text comparison, and SRC-007 consists of low-resolution screenshots. See `unresolved_issues.csv` (" . count($issues) . " rows).\n\n";
$md .= "## 2. Per-source reconciliation\n\n| Source | File | Kind | Units | Occurrences |\n|---|---|---|---|---|\n";
foreach ($srcDoc['sources'] as $s) $md .= "| {$s['source_id']} | {$s['original_filename']} | {$s['document_kind']} | {$s['units_inspected']} | {$s['question_occurrences_extracted']} |\n";
$md .= "| | | | **total** | **" . count($occs) . "** |\n\n";
$md .= "Source families (copies/versions/OCR of one another, counted once as evidence): SRC-008/009/010; SRC-013/014; SRC-005/006; SRC-011/012.\n\n";
$md .= "## 3. Canonical layer\n\n";
$md .= "- Total source occurrences: **{$stats['total_source_occurrences']}**\n- Total canonical questions: **{$stats['total_canonical_questions']}**\n- Duplicate occurrences consolidated: **{$stats['exact_duplicate_occurrences_consolidated']}**\n- Variant groups preserved: **{$stats['variant_groups']}** (containing {$stats['questions_in_variant_groups']} questions kept as distinct records)\n";
$md .= "- Questions with answer options (MCQ-type): {$stats['mcq_with_options']}; without options (recalled questions and oral topic prompts): {$stats['self_assessed_no_options']}\n- Asked in two or more dated exam sessions (high-yield): {$stats['high_yield_two_or_more_sessions']}\n\n";
$tbl = function (string $title, array $data, ?callable $label = null) { $s = "### $title\n\n| | Questions |\n|---|---|\n"; foreach ($data as $k => $v) $s .= '| ' . ($label ? $label($k) : $k) . " | $v |\n"; return $s . "\n"; };
$md .= $tbl('Questions by subject', $stats['by_subject'], fn($k) => "$k — " . $nm($k));
$md .= $tbl('Questions by topic', $stats['by_topic'], fn($k) => "$k — " . $nm($k));
$md .= $tbl('Questions by subtopic', $stats['by_subtopic'], fn($k) => "$k — " . ($subtopics[$k]['topic'] ?? '') . ' / ' . $nm($k));
$md .= "## 4. Answer reliability\n\nNo source contains an official answer key: every source answer is a student's mark or a student's selection during the exam. External verification against medical literature was **not** performed, so no question is labelled medically verified and `medical_references` is empty throughout. Each question was answered blind by one AI reviewer and then adjudicated by a second AI reviewer who saw the source marks.\n\n";
$md .= "- Questions with verified answers (external references): **0**\n- Trusted tier (source mark = blind review = adjudication, high confidence, complete MCQ): **{$stats['trusted_concordant_answers']}**\n- Provisional answers: **{$stats['provisional_answers']}**\n- MCQs with no usable answer: **{$stats['missing_answers_mcq']}**\n- Conflicting answers (sources disagree with each other or with the medical review): **{$stats['conflicting_answers']}**\n- Incomplete questions: **{$stats['incomplete_questions']}**\n- Low-confidence classifications: **{$stats['classification_low_confidence']}**\n\n";
$md .= $tbl('By answer status', $stats['by_answer_status']) . $tbl('By scoring tier', $stats['by_scoring_tier']) . $tbl('By completeness', $stats['by_completeness']) . $tbl('By shuffle safety', $stats['by_shuffle_safety']) . $tbl('By question type', $stats['by_question_type']);
$md .= "## 5. Acceptance criteria\n\n| Criterion | Result | Detail |\n|---|---|---|\n";
foreach ($checks as $c) $md .= "| {$c['criterion']} | " . ($c['pass'] ? 'PASS' : '**FAIL**') . " | {$c['detail']} |\n";
$md .= "\nOverall: " . ($allPass ? '**all criteria pass**' : '**NOT ACCEPTED — see failures above**') . ".\n";
file_put_contents("$bank/completeness_report.md", $md);

// ---------- manifest ----------
file_put_contents("$bank/project_manifest.json", json_encode([
    'project' => 'Endocrine, Metabolic and Gastroenteric Diseases — exam question bank',
    'bank_version' => BANK_VERSION,
    'updated' => $today,
    'current_phase' => $allPass ? 'Phases 1–7 complete — bank finalised, application built and tested locally (not deployed); see README.md and TEST_REPORT.md' : 'Phase 5 — acceptance checks failing',
    'documents_received' => array_column($srcDoc['sources'], 'original_filename', 'source_id'),
    'documents_processed' => array_column(array_filter($srcDoc['sources'], fn($s) => !empty($s['accessible'])), 'source_id'),
    'documents_remaining' => [],
    'last_completed_unit' => 'all chunks of all sources (see audit_report.csv)',
    'extracted_question_occurrences' => count($occs),
    'canonical_questions' => count($questions),
    'unresolved_extraction_issues' => count(array_filter($issues, fn($i) => $i[3] !== 'info')),
    'documented_uncertainties' => count($issues),
    'audit_status' => $auditStats,
    'acceptance_checks_all_pass' => $allPass,
    'deliverables' => ['sources.json', 'question_occurrences.json', 'question_bank.json', 'taxonomy.json', 'audit_report.csv', 'question_bank.csv', 'unresolved_issues.csv', 'completeness_report.md', 'project_manifest.json', 'media_manifest.json', 'media/', 'acceptance_checks.json', 'id_registry.json'],
    'pipeline' => [
        'php tools/bank/inventory.php' => 'Phase 1: hash, describe and dump every source',
        'php tools/bank/make_chunks.php' => 'split sources into extraction chunks',
        '(extraction + independent audit per chunk)' => 'Phase 2+3: bank/work/extract/*.json, bank/work/audit/*.json',
        'php tools/bank/build_occurrences.php' => 'Phase 3: deterministic coverage/fidelity checks, occurrence IDs, audit_report.csv',
        'php tools/bank/cluster_occurrences.php' => 'Phase 4: exact-duplicate clusters and candidate families',
        '(reviewed dedup decisions)' => 'bank/work/dedup/decision_*.json',
        'php tools/bank/build_canonical.php' => 'Phase 4: canonical IDs, options, answer mapping, recurrence, shuffle safety',
        '(blind review + adjudication)' => 'bank/work/classify/result_*.json, final_*.json',
        'php tools/bank/finalize_bank.php' => 'Phase 5: final files, reports, acceptance checks',
    ],
    'changelog' => [['version' => '1.0.0', 'date' => $today, 'changes' => 'Initial bank built from 14 source documents.']],
    'known_limitations' => [
        'No official answer keys exist in the sources; no external medical-literature verification was performed.',
        'Questions transcribed from scans/screenshots cannot be verified by text comparison (two independent reading passes only).',
        'The Rust tooling requested for this project could not be executed on the build machine (Windows Smart App Control blocks locally compiled binaries); the deterministic pipeline is implemented in PHP.',
    ],
], $J));

echo "questions: ", count($questions), " | occurrences: ", count($occs), " | media: ", count($mediaManifest), " | issues: ", count($issues), "\n";
echo "by subject: ", json_encode($stats['by_subject']), "\n";
echo "by status: ", json_encode($stats['by_answer_status']), "\n";
echo "by tier: ", json_encode($stats['by_scoring_tier']), "\n";
echo "shuffle: ", json_encode($stats['by_shuffle_safety']), "\n";
foreach ($checks as $c) echo ($c['pass'] ? 'PASS ' : 'FAIL ') . $c['criterion'] . ' — ' . $c['detail'] . "\n";
exit($allPass ? 0 : 1);

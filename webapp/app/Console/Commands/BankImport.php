<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Loads the finalised, independent question bank (JSON) into SQLite.
 * Nothing is edited, filtered or re-typed: every canonical record is stored verbatim in
 * questions.payload. Invalid records are reported in import_issues, never silently dropped.
 */
class BankImport extends Command
{
    protected $signature = 'bank:import {--path= : Folder containing question_bank.json (default: config bank.path)}';

    protected $description = 'Import the finalised question bank JSON files into the SQLite database';

    public function handle(): int
    {
        $path = rtrim($this->option('path') ?: config('bank.path'), '/\\');
        foreach (['question_bank.json', 'question_occurrences.json', 'taxonomy.json', 'sources.json', 'media_manifest.json'] as $f) {
            if (! is_file("$path/$f")) {
                $this->error("Missing $path/$f");

                return self::FAILURE;
            }
        }
        ini_set('memory_limit', '1G');
        $read = fn (string $f) => json_decode(file_get_contents("$path/$f"), true, 512, JSON_THROW_ON_ERROR);
        $bank = $read('question_bank.json');
        $occ = $read('question_occurrences.json');
        $tax = $read('taxonomy.json');
        $src = $read('sources.json');
        $med = $read('media_manifest.json');
        $issues = [];

        DB::transaction(function () use ($bank, $occ, $tax, $src, $med, &$issues, $path) {
            foreach (['import_issues', 'media', 'occurrences', 'question_sources', 'question_tags', 'questions', 'sources', 'subtopics', 'topics', 'subjects', 'bank_meta'] as $t) {
                DB::table($t)->delete();
            }

            $subjects = [];
            $topics = [];
            $subtopics = [];
            foreach ($tax['subjects'] as $i => $s) {
                $subjects[$s['id']] = true;
                DB::table('subjects')->insert(['id' => $s['id'], 'name' => $s['name'], 'official' => $s['official'], 'position' => $i]);
                foreach ($s['topics'] as $j => $t) {
                    $topics[$t['id']] = $s['id'];
                    DB::table('topics')->insert(['id' => $t['id'], 'subject_id' => $s['id'], 'name' => $t['name'], 'note' => $t['note'] ?? null, 'position' => $j]);
                    foreach ($t['subtopics'] as $k => $st) {
                        $subtopics[$st['id']] = $t['id'];
                        DB::table('subtopics')->insert(['id' => $st['id'], 'topic_id' => $t['id'], 'name' => $st['name'], 'official' => $st['official'], 'position' => $k]);
                    }
                }
            }

            foreach ($src['sources'] as $s) {
                DB::table('sources')->insert([
                    'id' => $s['source_id'], 'filename' => $s['original_filename'], 'file_type' => $s['file_type'],
                    'document_kind' => $s['document_kind'] ?? null, 'exam_session' => $s['exam_session'] ?? null,
                    'source_family' => $s['source_family'] ?? null, 'description' => $s['description'] ?? null,
                    'answer_keys_present' => $s['answer_keys_present'] ?? null,
                    'occurrences' => $s['question_occurrences_extracted'] ?? 0,
                ]);
            }

            $mediaIds = [];
            foreach ($med['media'] as $m) {
                $mediaIds[$m['media_id']] = true;
                DB::table('media')->insert(['id' => $m['media_id'], 'source_id' => $m['source_id'], 'role' => $m['role'],
                    'reveals_answer_marks' => $m['reveals_answer_marks'], 'missing' => $m['missing']]);
            }

            $occIds = [];
            $rows = [];
            foreach ($occ['occurrences'] as $o) {
                $occIds[$o['occurrence_id']] = $o['canonical_question_id'] ?? null;
                $rows[] = ['id' => $o['occurrence_id'], 'question_id' => $o['canonical_question_id'] ?? '', 'source_id' => $o['source_id'],
                    'payload' => json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
                if (count($rows) === 200) {
                    DB::table('occurrences')->insert($rows);
                    $rows = [];
                }
            }
            if ($rows) {
                DB::table('occurrences')->insert($rows);
            }

            $seen = [];
            foreach ($bank['questions'] as $pos => $q) {
                $id = $q['question_id'] ?? null;
                if (! is_string($id) || isset($seen[$id])) {
                    $issues[] = ['record' => (string) ($id ?? "index $pos"), 'problem' => 'missing or duplicate question_id — record not imported'];

                    continue;
                }
                $seen[$id] = true;
                $optIds = array_column($q['options_with_stable_ids'] ?? [], 'id');
                foreach (['training_answer_option_ids', 'medically_supported_answer_option_ids'] as $k) {
                    if (array_diff($q[$k] ?? [], $optIds)) {
                        $issues[] = ['record' => $id, 'problem' => "$k references an option that does not exist"];
                    }
                }
                if (! isset($subjects[$q['primary_subject'] ?? ''])) {
                    $issues[] = ['record' => $id, 'problem' => 'unknown primary_subject'];
                }
                foreach ($q['source_occurrence_ids'] ?? [] as $oid) {
                    if (($occIds[$oid] ?? null) !== $id) {
                        $issues[] = ['record' => $id, 'problem' => "occurrence $oid missing or linked to another question"];
                    }
                }
                foreach ($q['associated_media'] ?? [] as $m) {
                    if (! isset($mediaIds[$m])) {
                        $issues[] = ['record' => $id, 'problem' => "media $m not in manifest"];
                    }
                }
                $opts = implode(' ', array_column($q['options_with_stable_ids'] ?? [], 'text'));
                DB::table('questions')->insert([
                    'id' => $id, 'position' => $pos, 'type' => $q['question_type'],
                    'subject_id' => $q['primary_subject'], 'topic_id' => $q['primary_topic'], 'subtopic_id' => $q['primary_subtopic'],
                    'scoring_tier' => $q['scoring_tier'], 'answer_status' => $q['answer_status'], 'answer_confidence' => $q['answer_confidence'],
                    'completeness' => $q['completeness_status'], 'shuffle_safety' => $q['shuffle_safety_status'],
                    'has_options' => count($optIds) >= 2, 'exam_sessions' => $q['exam_session_count'],
                    'occurrence_count' => $q['source_occurrence_count'], 'source_count' => $q['distinct_source_count'],
                    'variant_group' => $q['variant_group_id'], 'stem' => (string) $q['display_question_text'],
                    'search_text' => mb_strtolower($id.' '.$q['display_question_text'].' '.$opts),
                    'payload' => json_encode($q, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
                $tags = [[$q['primary_subject'], true], [$q['primary_topic'], true], [$q['primary_subtopic'], true]];
                foreach ($q['secondary_subjects'] ?? [] as $s) {
                    $tags[] = [$s, false];
                }
                foreach ($q['secondary_tags'] ?? [] as $s) {
                    $tags[] = [$s, false];
                    // a secondary subtopic/topic also implies its parents
                    if (isset($subtopics[$s])) {
                        $tags[] = [$subtopics[$s], false];
                        $tags[] = [$topics[$subtopics[$s]], false];
                    } elseif (isset($topics[$s])) {
                        $tags[] = [$topics[$s], false];
                    }
                }
                $done = [];
                foreach ($tags as [$tag, $primary]) {
                    if ($tag === null || isset($done[$tag])) {
                        continue;
                    }
                    $done[$tag] = true;
                    DB::table('question_tags')->insert(['question_id' => $id, 'tag' => $tag, 'is_primary' => $primary]);
                }
                foreach ($q['source_ids'] ?? [] as $s) {
                    DB::table('question_sources')->insert(['question_id' => $id, 'source_id' => $s]);
                }
            }

            $imported = DB::table('questions')->count();
            if ($imported !== count($bank['questions'])) {
                $issues[] = ['record' => 'bank', 'problem' => "imported $imported questions but the bank contains ".count($bank['questions'])];
            }
            if ($imported !== ($bank['statistics']['total_canonical_questions'] ?? -1)) {
                $issues[] = ['record' => 'bank', 'problem' => 'question count differs from statistics.total_canonical_questions'];
            }
            if (count($occ['occurrences']) !== ($bank['statistics']['total_source_occurrences'] ?? -1)) {
                $issues[] = ['record' => 'bank', 'problem' => 'occurrence count differs from statistics.total_source_occurrences'];
            }
            foreach (DB::table('media')->where('missing', false)->pluck('id') as $mid) {
                if (! is_file("$path/$mid")) {
                    $issues[] = ['record' => $mid, 'problem' => 'media file listed in the manifest is not present on disk'];
                }
            }
            foreach ($issues as $i) {
                DB::table('import_issues')->insert($i);
            }
            DB::table('bank_meta')->insert([
                ['key' => 'version', 'value' => (string) ($bank['version'] ?? '?')],
                ['key' => 'generated', 'value' => (string) ($bank['generated'] ?? '?')],
                ['key' => 'imported_at', 'value' => now()->toIso8601String()],
                ['key' => 'bank_path', 'value' => realpath($path) ?: $path],
                ['key' => 'statistics', 'value' => json_encode($bank['statistics'])],
                ['key' => 'notes', 'value' => json_encode($bank['notes'] ?? [])],
            ]);
        });

        $this->info(sprintf('Imported bank v%s: %d questions, %d occurrences, %d sources, %d media.',
            $bank['version'] ?? '?', DB::table('questions')->count(), DB::table('occurrences')->count(),
            DB::table('sources')->count(), DB::table('media')->count()));
        if ($issues) {
            $this->warn(count($issues).' import issue(s) recorded in import_issues:');
            foreach (array_slice($issues, 0, 20) as $i) {
                $this->line("  {$i['record']}: {$i['problem']}");
            }
        } else {
            $this->info('No import issues: database counts reconcile with the bank files.');
        }

        return self::SUCCESS;
    }
}

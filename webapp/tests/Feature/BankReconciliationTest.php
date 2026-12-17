<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 7: the application must expose the whole finalised bank, without silent losses. */
class BankReconciliationTest extends TestCase
{
    public function test_database_counts_reconcile_with_the_bank_files(): void
    {
        $bank = self::$bank;
        $occ = json_decode(file_get_contents(config('bank.path').'/question_occurrences.json'), true);
        $this->assertSame(count($bank['questions']), DB::table('questions')->count());
        $this->assertSame($bank['statistics']['total_canonical_questions'], DB::table('questions')->count());
        $this->assertSame(count($occ['occurrences']), DB::table('occurrences')->count());
        $this->assertSame($bank['statistics']['total_source_occurrences'], DB::table('occurrences')->count());
        $this->assertSame(0, DB::table('import_issues')->count(), 'import reported invalid records');
        // every occurrence belongs to exactly one imported question
        $this->assertSame(0, DB::table('occurrences')->whereNotIn('question_id', DB::table('questions')->select('id'))->count());
        $this->assertSame((int) DB::table('questions')->sum('occurrence_count'), DB::table('occurrences')->count());
    }

    public function test_payload_is_stored_verbatim(): void
    {
        foreach ([0, 137, 512, 1082] as $i) {
            $q = $this->bankQuestions()[$i];
            $row = DB::table('questions')->where('id', $q['question_id'])->first();
            $this->assertEquals($q, json_decode($row->payload, true));
        }
    }

    public function test_meta_and_index_report_every_question(): void
    {
        $meta = $this->getJson('/api/meta')->assertOk()->json();
        $index = $this->getJson('/api/index')->assertOk()->json();
        $n = count($this->bankQuestions());
        $this->assertSame($n, $meta['totals']['archived']);
        $this->assertSame($n, $index['count']);
        $this->assertSame($n, count(array_unique(array_column($index['questions'], 'id'))), 'index must list each question once');
        $this->assertSame($n, $meta['totals']['trusted'] + $meta['totals']['provisional'] + $meta['totals']['unscorable'] + $meta['totals']['self_assessed']);
        $this->assertSame($meta['statistics']['by_scoring_tier']['trusted'], $meta['totals']['trusted']);
        $this->assertSame([], $meta['import_issues']);
    }

    public function test_every_canonical_question_is_discoverable_in_the_browser(): void
    {
        $seen = [];
        $page = 1;
        do {
            $r = $this->postJson('/api/browse', ['page' => $page, 'per_page' => 100])->assertOk()->json();
            foreach ($r['questions'] as $q) {
                $seen[$q['id']] = true;
            }
            $page++;
        } while (count($r['questions']) === 100);
        $ids = array_column($this->bankQuestions(), 'question_id');
        $this->assertSame([], array_values(array_diff($ids, array_keys($seen))), 'questions missing from the browser');
        $this->assertSame(count($ids), $r['total']);
        // incomplete / unverified questions are reachable individually too
        foreach ($this->bankQuestions() as $q) {
            if (in_array($q['scoring_tier'], ['unscorable']) || $q['completeness_status'] === 'incomplete') {
                $this->getJson('/api/question/'.$q['question_id'])->assertOk()->assertJsonPath('question.id', $q['question_id']);
            }
        }
    }

    public function test_subject_topic_and_subtopic_filters_return_the_expected_records(): void
    {
        $expect = [];
        foreach ($this->bankQuestions() as $q) {
            $tags = array_filter(array_merge([$q['primary_subject'], $q['primary_topic'], $q['primary_subtopic']], $q['secondary_subjects'], $q['secondary_tags']));
            // a secondary subtopic/topic tag also implies its parents
            foreach ($q['secondary_tags'] as $t) {
                if (preg_match('/^([A-Z])(\d+)(\.\d+)?$/', $t, $m)) {
                    $tags[] = $m[1];
                    $tags[] = $m[1].$m[2];
                }
            }
            foreach (array_unique($tags) as $t) {
                $expect[$t][$q['question_id']] = true;
            }
        }
        foreach (['A', 'B', 'C', 'D', 'X', 'A1', 'C5', 'D3', 'B4', 'C3.2', 'A8.5', 'D2.4'] as $tag) {
            $got = [];
            $page = 1;
            do {
                $r = $this->postJson('/api/browse', ['tags' => [$tag], 'page' => $page, 'per_page' => 100])->assertOk()->json();
                foreach ($r['questions'] as $q) {
                    $this->assertArrayNotHasKey($q['id'], $got, "question listed twice for tag $tag (cross-tag duplication)");
                    $got[$q['id']] = true;
                }
                $page++;
            } while (count($r['questions']) === 100);
            $want = array_keys($expect[$tag] ?? []);
            sort($want);
            $have = array_keys($got);
            sort($have);
            $this->assertSame($want, $have, "filter $tag");
            $this->assertSame(count($want), $r['total']);
        }
        // primary subjects partition the bank
        $sum = 0;
        foreach (['A', 'B', 'C', 'D', 'X'] as $s) {
            $sum += DB::table('questions')->where('subject_id', $s)->count();
        }
        $this->assertSame(count($this->bankQuestions()), $sum);
    }

    public function test_other_browser_filters(): void
    {
        $count = fn (callable $f) => count(array_filter($this->bankQuestions(), $f));
        $total = fn (array $p) => $this->postJson('/api/browse', $p)->assertOk()->json('total');
        $this->assertSame($count(fn ($q) => $q['scoring_tier'] === 'trusted'), $total(['tier' => 'trusted']));
        $this->assertSame($count(fn ($q) => $q['answer_status'] === 'conflicting'), $total(['status' => 'conflicting']));
        $this->assertSame($count(fn ($q) => $q['completeness_status'] === 'incomplete'), $total(['completeness' => 'incomplete']));
        $this->assertSame($count(fn ($q) => $q['exam_session_count'] >= 2), $total(['min_sessions' => 2]));
        $this->assertSame($count(fn ($q) => in_array('SRC-012', $q['source_ids'])), $total(['source' => 'SRC-012']));
        $this->assertSame($count(fn ($q) => $q['variant_group_id'] !== null), $total(['variants' => true]));
        $this->assertSame(1, $total(['q' => 'Q-000001']));
        $this->assertGreaterThan(0, $total(['q' => 'pheochromocytoma']));
        $this->assertSame(0, $total(['q' => 'zzzznotaword']));
    }

    public function test_questions_endpoint_never_exposes_answers_before_submission(): void
    {
        $ids = array_column(array_slice($this->bankQuestions(), 0, 400), 'question_id');
        $r = $this->postJson('/api/questions', ['ids' => $ids])->assertOk();
        $this->assertSame([], $r->json('missing'));
        $this->assertCount(400, $r->json('questions'));
        $raw = $r->getContent();
        foreach (['training_answer', 'medically_supported', 'correct_option', 'answer_explanation', 'source_answer_summary', 'original_answer_indications', 'marked_original_labels', 'explanation'] as $needle) {
            $this->assertStringNotContainsString($needle, $raw);
        }
        // scans of answered exams (ticks visible) are never offered before submission
        foreach ($r->json('questions') as $q) {
            foreach ($q['media'] as $m) {
                $this->assertStringNotContainsString('SRC-002', $m);
                $this->assertStringNotContainsString('SRC-012', $m);
            }
        }
        $index = $this->getJson('/api/index')->getContent();
        $this->assertStringNotContainsString('training_answer', $index);
        $this->assertStringNotContainsString('"o1"', $index);
    }

    public function test_detail_hides_the_answer_until_it_is_requested(): void
    {
        $plain = $this->getJson('/api/question/Q-000001')->assertOk();
        $this->assertNull($plain->json('reveal'));
        foreach (['correct_option_ids', 'explanation', 'training_answer', 'source_summary'] as $needle) {
            $this->assertStringNotContainsString($needle, $plain->getContent());
        }
        $this->getJson('/api/question/Q-000001?reveal=1')->assertOk()->assertJsonStructure(['reveal' => ['correct_option_ids', 'warnings', 'occurrences']]);
    }

    public function test_search_treats_wildcards_literally_and_rejects_bad_input(): void
    {
        $total = fn (array $p) => $this->postJson('/api/browse', $p)->assertOk()->json('total');
        $this->assertSame(0, $total(['q' => '%%%zz']));
        $this->assertSame(0, $total(['q' => 'a_c_e_zz']));
        $pct = count(array_filter($this->bankQuestions(), fn ($q) => str_contains(mb_strtolower($q['question_id'].' '.$q['display_question_text'].' '.implode(' ', array_column($q['options_with_stable_ids'], 'text'))), '%')));
        $this->assertSame($pct, $total(['q' => '%']));
        $all = count($this->bankQuestions());
        $this->assertSame($all, $total(['q' => ['x']]), 'a non-string search term is ignored, not a server error');
        $this->assertSame($all, $total(['tier' => ['trusted'], 'source' => ['SRC-001']]));
    }

    public function test_oversized_answer_batches_are_refused_not_truncated(): void
    {
        $answers = array_fill(0, 501, ['id' => 'Q-000001', 'selected' => []]);
        $this->postJson('/api/answer', ['answers' => $answers])->assertStatus(422);
        $this->postJson('/api/answer', ['answers' => array_slice($answers, 0, 500)])->assertOk()->assertJsonCount(500, 'results');
    }

    public function test_unknown_ids_are_reported_not_ignored(): void
    {
        $this->postJson('/api/questions', ['ids' => ['Q-000001', 'Q-999999']])->assertOk()->assertJsonPath('missing', ['Q-999999']);
        $this->postJson('/api/answer', ['id' => 'Q-999999', 'selected' => ['o1']])->assertOk()->assertJsonPath('results.0.error', 'unknown question');
        $this->getJson('/api/question/Q-999999')->assertNotFound();
    }

    public function test_referenced_media_load(): void
    {
        $manifest = json_decode(file_get_contents(config('bank.path').'/media_manifest.json'), true)['media'];
        $this->assertNotEmpty($manifest);
        foreach ($manifest as $m) {
            $this->get('/'.$m['media_id'])->assertOk();
        }
        foreach ($this->bankQuestions() as $q) {
            foreach ($q['associated_media'] as $m) {
                $this->assertFileExists(config('bank.path').'/'.$m);
            }
        }
        // every scan link shown after the reveal points at a file that is really served
        $occ = json_decode(file_get_contents(config('bank.path').'/question_occurrences.json'), true)['occurrences'];
        $known = array_flip(array_column($manifest, 'media_id'));
        $refs = 0;
        foreach ($occ as $o) {
            foreach ($o['associated_media'] as $m) {
                $this->assertArrayHasKey($m, $known, $o['occurrence_id'].' references unknown media '.$m);
                $refs++;
            }
        }
        $this->assertGreaterThan(0, $refs);
        $rev = $this->postJson('/api/answer', ['id' => 'Q-000053', 'selected' => []])->json('results.0');
        foreach ($rev['occurrences'] as $o) {
            foreach ($o['media'] as $m) {
                $this->get('/'.$m)->assertOk();
            }
        }
        $this->get('/media/../question_bank.json')->assertNotFound();
        $this->get('/media/SRC-002/nope.jpg')->assertNotFound();
    }

    public function test_home_page_loads(): void
    {
        $this->get('/')->assertOk()->assertSee('js/app.js')->assertSee('Question bank');
    }
}

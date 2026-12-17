<?php

namespace Tests\Feature;

use App\Http\Controllers\BankController;
use Tests\TestCase;

/** Phase 7: scoring is tied to stable option IDs and is independent of display order. */
class ScoringTest extends TestCase
{
    private function scorable(): array
    {
        return array_values(array_filter($this->bankQuestions(), fn ($q) => in_array($q['scoring_tier'], ['trusted', 'provisional'])));
    }

    /** All permutations for up to 5 options, otherwise 120 pseudo-random ones. */
    private function permutations(array $items): array
    {
        if (count($items) <= 5) {
            $out = [[]];
            foreach ($items as $_) {
                $next = [];
                foreach ($out as $p) {
                    foreach (array_diff($items, $p) as $x) {
                        $next[] = array_merge($p, [$x]);
                    }
                }
                $out = $next;
            }

            return $out;
        }
        mt_srand(12345);
        $out = [];
        for ($i = 0; $i < 120; $i++) {
            $p = $items;
            shuffle($p);
            $out[] = $p;
        }

        return $out;
    }

    public function test_every_scorable_question_scores_identically_under_every_option_order(): void
    {
        $checked = 0;
        foreach ($this->scorable() as $q) {
            $ids = array_column($q['options_with_stable_ids'], 'id');
            $key = $q['training_answer_option_ids'];
            $this->assertNotEmpty($key, $q['question_id']);
            $wrongSingle = array_values(array_diff($ids, $key));
            foreach ($this->permutations($ids) as $perm) {
                // the student picks "the correct options" wherever they are displayed
                $pickedRight = array_values(array_filter($perm, fn ($id) => in_array($id, $key)));
                $r = BankController::score($q, $pickedRight);
                $this->assertTrue($r['scorable']);
                $this->assertTrue($r['correct'], $q['question_id'].' correct ids must score as correct in order '.implode(',', $perm));
                // picking by POSITION (what a letter-based key would do) must not be how scoring works:
                // the first displayed option is correct only if its id is in the key
                $first = BankController::score($q, [$perm[0]]);
                $this->assertSame(count($key) === 1 && $perm[0] === $key[0], $first['correct']);
                $checked++;
            }
            foreach ($wrongSingle as $w) {
                $this->assertFalse(BankController::score($q, [$w])['correct'], $q['question_id']." wrong option $w");
            }
        }
        $this->assertGreaterThan(10000, $checked);
    }

    public function test_multiple_answer_questions_need_the_exact_set(): void
    {
        $multi = array_values(array_filter($this->scorable(), fn ($q) => count($q['training_answer_option_ids']) > 1));
        $this->assertNotEmpty($multi, 'the bank contains multiple-correct questions');
        foreach ($multi as $q) {
            $key = $q['training_answer_option_ids'];
            $ids = array_column($q['options_with_stable_ids'], 'id');
            $this->assertTrue(BankController::score($q, array_reverse($key))['correct']);
            $this->assertTrue(BankController::score($q, array_merge($key, $key))['correct'], 'duplicates are ignored');
            $this->assertFalse(BankController::score($q, array_slice($key, 0, -1))['correct'], 'a subset is not correct');
            $extra = array_values(array_diff($ids, $key));
            if ($extra) {
                $this->assertFalse(BankController::score($q, array_merge($key, [$extra[0]]))['correct'], 'a superset is not correct');
            }
            $this->assertFalse(BankController::score($q, [])['correct']);
            $this->assertSame('multiple_correct', $q['question_type'], $q['question_id']);
        }
    }

    public function test_api_scores_and_reveals_only_after_submission(): void
    {
        $q = $this->scorable()[0];
        $key = $q['training_answer_option_ids'];
        $wrong = array_values(array_diff(array_column($q['options_with_stable_ids'], 'id'), $key))[0];
        $ok = $this->postJson('/api/answer', ['id' => $q['question_id'], 'selected' => $key])->assertOk()->json('results.0');
        $this->assertTrue($ok['correct']);
        $this->assertSame($key, $ok['correct_option_ids']);
        $this->assertNotEmpty($ok['explanation']);
        $this->assertNotEmpty($ok['occurrences']);
        $bad = $this->postJson('/api/answer', ['id' => $q['question_id'], 'selected' => [$wrong]])->json('results.0');
        $this->assertFalse($bad['correct']);
        // invented option ids are ignored, not scored as correct
        $this->assertFalse($this->postJson('/api/answer', ['id' => $q['question_id'], 'selected' => ['o99']])->json('results.0.correct'));
        // batch (delayed feedback)
        $batch = $this->postJson('/api/answer', ['answers' => [
            ['id' => $q['question_id'], 'selected' => $key],
            ['id' => $q['question_id'], 'selected' => []],
        ]])->json('results');
        $this->assertTrue($batch[0]['correct']);
        $this->assertFalse($batch[1]['correct']);
    }

    public function test_unknown_ambiguous_and_optionless_questions_are_never_marked_incorrect(): void
    {
        $n = 0;
        foreach ($this->bankQuestions() as $q) {
            if (in_array($q['scoring_tier'], ['trusted', 'provisional'])) {
                continue;
            }
            $first = $q['options_with_stable_ids'][0]['id'] ?? 'o1';
            $r = BankController::score($q, [$first]);
            $this->assertFalse($r['scorable'], $q['question_id']);
            $this->assertNull($r['correct'], $q['question_id'].' must not be scored');
            $n++;
        }
        $this->assertGreaterThan(0, $n);
        $q = array_values(array_filter($this->bankQuestions(), fn ($q) => $q['scoring_tier'] === 'self_assessed'))[0];
        $r = $this->postJson('/api/answer', ['id' => $q['question_id'], 'selected' => []])->json('results.0');
        $this->assertNull($r['correct']);
        $this->assertFalse($r['scorable']);
    }

    public function test_training_exclusions_are_intentional_and_status_based(): void
    {
        foreach ($this->bankQuestions() as $q) {
            $hasOptions = count($q['options_with_stable_ids']) >= 2;
            switch ($q['scoring_tier']) {
                case 'trusted':
                    $this->assertTrue($hasOptions);
                    $this->assertSame('student_provided', $q['answer_status']);
                    $this->assertSame('high', $q['answer_confidence']);
                    $this->assertSame('complete', $q['completeness_status']);
                    $this->assertNotEmpty($q['training_answer_option_ids']);
                    $this->assertSame($q['training_answer_option_ids'], $q['source_answer_summary']['source_marked_option_ids']);
                    break;
                case 'provisional':
                    $this->assertTrue($hasOptions);
                    $this->assertNotEmpty($q['training_answer_option_ids']);
                    break;
                case 'unscorable':
                    $this->assertTrue($hasOptions);
                    $this->assertEmpty($q['training_answer_option_ids']);
                    break;
                case 'self_assessed':
                    // no options, or a study-note list whose items are the answer itself
                    $this->assertTrue(! $hasOptions || in_array('listed_items_are_the_answer_not_options', $q['quality_flags']), $q['question_id']);
                    $this->assertEmpty($q['training_answer_option_ids']);
                    $this->assertSame('not_applicable', $q['shuffle_safety_status']);
                    break;
                default:
                    $this->fail('unknown tier '.$q['scoring_tier']);
            }
        }
    }

    public function test_answer_lists_are_not_offered_as_options(): void
    {
        $lists = array_values(array_filter($this->bankQuestions(), fn ($q) => in_array('listed_items_are_the_answer_not_options', $q['quality_flags'])));
        $this->assertNotEmpty($lists);
        foreach ($lists as $q) {
            $this->assertSame('self_assessed', $q['scoring_tier']);
            $pub = $this->postJson('/api/questions', ['ids' => [$q['question_id']]])->json('questions.0');
            $this->assertSame([], $pub['options'], 'the answer list must not be visible before the reveal');
            $rev = $this->postJson('/api/answer', ['id' => $q['question_id'], 'selected' => []])->json('results.0');
            $this->assertNull($rev['correct']);
            $this->assertNotEmpty($rev['source_summary']['source_answer_texts']);
            $this->assertSame(array_column($q['options_with_stable_ids'], 'text'), $rev['recalled_items'], 'the listed answer is shown after the reveal');
        }
    }

    public function test_warnings_accompany_unreliable_answers(): void
    {
        foreach (['conflicting', 'potentially_outdated', 'ai_proposed', 'ambiguous_or_defective'] as $status) {
            $q = array_values(array_filter($this->bankQuestions(), fn ($q) => $q['answer_status'] === $status))[0] ?? null;
            if (! $q) {
                continue;
            }
            $r = $this->postJson('/api/answer', ['id' => $q['question_id'], 'selected' => []])->json('results.0');
            $this->assertNotEmpty($r['warnings'], "$status must carry a warning");
        }
    }
}

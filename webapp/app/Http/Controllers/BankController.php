<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Read-only API over the imported question bank.
 *
 * Answers never leave the server before a submission: /api/questions returns stems and
 * options only; /api/answer scores a submission by stable option IDs (independent of the
 * order in which the browser displayed the options) and only then reveals the answer.
 */
class BankController extends Controller
{
    private function payload(object $row): array
    {
        return json_decode($row->payload, true);
    }

    /** Taxonomy, sources, bank statistics. */
    public function meta(): JsonResponse
    {
        $meta = DB::table('bank_meta')->pluck('value', 'key');
        $topics = DB::table('topics')->orderBy('position')->get()->groupBy('subject_id');
        $subtopics = DB::table('subtopics')->orderBy('position')->get()->groupBy('topic_id');
        $tree = DB::table('subjects')->orderBy('position')->get()->map(fn ($s) => [
            'id' => $s->id, 'name' => $s->name, 'official' => (bool) $s->official,
            'topics' => ($topics[$s->id] ?? collect())->map(fn ($t) => [
                'id' => $t->id, 'name' => $t->name, 'note' => $t->note,
                'subtopics' => ($subtopics[$t->id] ?? collect())->map(fn ($st) => ['id' => $st->id, 'name' => $st->name, 'official' => (bool) $st->official])->values(),
            ])->values(),
        ]);

        return response()->json([
            'app' => config('app.name'),
            'bank_version' => $meta['version'] ?? null,
            'bank_generated' => $meta['generated'] ?? null,
            'imported_at' => $meta['imported_at'] ?? null,
            'statistics' => json_decode($meta['statistics'] ?? 'null', true),
            'notes' => json_decode($meta['notes'] ?? '[]', true),
            'subjects' => $tree,
            'sources' => DB::table('sources')->orderBy('id')->get(),
            'import_issues' => DB::table('import_issues')->get(),
            'min_attempts_for_ranking' => config('bank.min_attempts_for_ranking'),
            'totals' => [
                'archived' => DB::table('questions')->count(),
                'trusted' => DB::table('questions')->where('scoring_tier', 'trusted')->count(),
                'provisional' => DB::table('questions')->where('scoring_tier', 'provisional')->count(),
                'unscorable' => DB::table('questions')->where('scoring_tier', 'unscorable')->count(),
                'self_assessed' => DB::table('questions')->where('scoring_tier', 'self_assessed')->count(),
            ],
        ]);
    }

    /**
     * Compact index of EVERY canonical question (no stems, no answers) so the browser can
     * build training sessions and statistics against its locally stored progress.
     */
    public function index(): JsonResponse
    {
        $tags = [];
        foreach (DB::table('question_tags')->where('is_primary', false)->get(['question_id', 'tag']) as $t) {
            $tags[$t->question_id][] = $t->tag;
        }
        $srcs = [];
        foreach (DB::table('question_sources')->get(['question_id', 'source_id']) as $s) {
            $srcs[$s->question_id][] = $s->source_id;
        }
        $rows = DB::table('questions')->orderBy('position')->get([
            'id', 'type', 'subject_id', 'topic_id', 'subtopic_id', 'scoring_tier', 'answer_status', 'completeness',
            'shuffle_safety', 'has_options', 'exam_sessions', 'occurrence_count', 'source_count', 'variant_group',
        ])->map(fn ($q) => [
            'id' => $q->id, 'type' => $q->type, 's' => $q->subject_id, 't' => $q->topic_id, 'st' => $q->subtopic_id,
            'x' => $tags[$q->id] ?? [], 'tier' => $q->scoring_tier, 'status' => $q->answer_status,
            'comp' => $q->completeness, 'opt' => (bool) $q->has_options, 'ses' => (int) $q->exam_sessions,
            'occ' => (int) $q->occurrence_count, 'nsrc' => (int) $q->source_count, 'vg' => $q->variant_group,
            'src' => $srcs[$q->id] ?? [],
        ]);

        return response()->json(['count' => $rows->count(), 'questions' => $rows]);
    }

    /** What a student may see BEFORE answering. */
    private function publicView(array $q): array
    {
        return [
            'id' => $q['question_id'],
            'type' => $q['question_type'],
            'stem' => $q['display_question_text'],
            'negative_stem' => $q['negative_stem'],
            // for a self-assessed card any listed items ARE the answer, so they are only revealed afterwards
            'options' => $q['scoring_tier'] === 'self_assessed' ? [] : array_map(fn ($o) => ['id' => $o['id'], 'text' => $o['text'], 'label' => $o['original_label']], $q['options_with_stable_ids']),
            'multiple' => $q['question_type'] === 'multiple_correct',
            'shuffle' => $q['shuffle_safety_status'],
            'pinned_last' => $q['shuffle_pinned_last_option_ids'],
            'tier' => $q['scoring_tier'],
            'status' => $q['answer_status'],
            'completeness' => $q['completeness_status'],
            'subject' => $q['primary_subject'], 'topic' => $q['primary_topic'], 'subtopic' => $q['primary_subtopic'],
            'exam_sessions' => $q['independently_identified_exam_sessions'],
            'occurrences' => $q['source_occurrence_count'],
            // only media that does not show ticked answers may be displayed before submission
            'media' => DB::table('media')->whereIn('id', $q['associated_media'] ?: ['-'])
                ->where('reveals_answer_marks', false)->where('missing', false)->where('role', 'question_figure')->orderBy('id')->pluck('id'),
            'pre_answer_warnings' => array_values(array_filter([
                in_array($q['completeness_status'], ['incomplete', 'partially_illegible', 'illegible']) ? 'This question is incomplete in the source documents.' : null,
                in_array('defect:depends_on_missing_image', $q['quality_flags']) ? 'This question refers to an image that is not available.' : null,
            ])),
        ];
    }

    public function questions(Request $request): JsonResponse
    {
        $ids = array_slice(array_values(array_filter((array) $request->input('ids', []), 'is_string')), 0, 500);
        $rows = DB::table('questions')->whereIn('id', $ids)->get(['id', 'payload'])->keyBy('id');
        $out = [];
        $missing = [];
        foreach ($ids as $id) {
            if (isset($rows[$id])) {
                $out[] = $this->publicView($this->payload($rows[$id]));
            } else {
                $missing[] = $id;
            }
        }

        return response()->json(['questions' => $out, 'missing' => $missing]);
    }

    /** Everything revealed AFTER answering (or on explicit request in the browser). */
    private function reveal(array $q): array
    {
        $warnings = [];
        $st = $q['answer_status'];
        if ($st === 'conflicting') {
            $warnings[] = 'Answer conflict: the source documents disagree with each other or with the medical review. Treat the answer below as provisional.';
        }
        if ($st === 'potentially_outdated') {
            $warnings[] = 'Potentially outdated: the historical exam answer may differ from current recommendations.';
        }
        if ($st === 'ambiguous_or_defective') {
            $warnings[] = 'This question is ambiguous or defective; the answer shown is a best judgement.';
        }
        if ($st === 'ai_proposed') {
            $warnings[] = 'No answer was marked in the source documents: the answer is AI-proposed and has not been independently verified.';
        }
        if ($st === 'unknown') {
            $warnings[] = 'No reliable answer is available for this question.';
        }
        if (in_array('ai_reviewers_disagreed', $q['quality_flags'])) {
            $warnings[] = 'The two independent AI reviews initially disagreed on this question.';
        }
        if ($q['scoring_tier'] === 'provisional' && ! $warnings) {
            $warnings[] = 'Provisional answer (confidence: '.$q['answer_confidence'].').';
        }
        $sources = DB::table('sources')->whereIn('id', $q['source_ids'])->get(['id', 'filename', 'exam_session', 'document_kind'])->keyBy('id');
        $occ = DB::table('occurrences')->whereIn('id', $q['source_occurrence_ids'])->orderBy('id')->get(['id', 'payload'])
            ->map(function ($o) use ($sources) {
                $p = json_decode($o->payload, true);

                return [
                    'occurrence_id' => $p['occurrence_id'],
                    'source_id' => $p['source_id'],
                    'filename' => $sources[$p['source_id']]->filename ?? null,
                    'exam_session' => $sources[$p['source_id']]->exam_session ?? null,
                    'location' => $p['source_location_details']['description'] ?? null,
                    'original_number' => $p['original_question_number'],
                    'media' => $p['associated_media'],
                ];
            });

        return [
            'correct_option_ids' => $q['training_answer_option_ids'],
            'medically_supported_option_ids' => $q['medically_supported_answer_option_ids'],
            'model_answer_text' => $q['medically_supported_answer_text'],
            // a study-note list whose items are the answer: hidden before the reveal, shown here
            'recalled_items' => $q['scoring_tier'] === 'self_assessed' ? array_column($q['options_with_stable_ids'], 'text') : [],
            'source_summary' => $q['source_answer_summary'],
            'answer_status' => $st,
            'answer_confidence' => $q['answer_confidence'],
            'scoring_tier' => $q['scoring_tier'],
            'explanation' => $q['answer_explanation'],
            'explanation_provenance' => $q['explanation_provenance'],
            'source_explanations' => $q['source_explanations'],
            'source_annotations' => $q['source_annotations'],
            'warnings' => $warnings,
            'review_notes' => $q['review_notes'],
            'quality_flags' => $q['quality_flags'],
            'variant_group' => $q['variant_group_id'],
            'occurrences' => $occ,
            'original_question_text' => $q['original_question_text'],
        ];
    }

    /** Pure scoring rule: exact match of the selected option-ID set with the training answer set. */
    public static function score(array $q, array $selected): array
    {
        $valid = array_column($q['options_with_stable_ids'], 'id');
        $selected = array_values(array_unique(array_intersect($selected, $valid)));
        sort($selected);
        $key = $q['training_answer_option_ids'];
        sort($key);
        $scorable = in_array($q['scoring_tier'], ['trusted', 'provisional'], true) && $key !== [];

        return [
            'selected' => $selected,
            'scorable' => $scorable,
            'correct' => $scorable ? ($selected === $key) : null,
        ];
    }

    /** Score one or many submissions: {answers: [{id, selected: [optionId…]}]} */
    public function answer(Request $request): JsonResponse
    {
        $answers = $request->input('answers');
        if (! is_array($answers)) {
            $answers = [['id' => $request->input('id'), 'selected' => $request->input('selected', [])]];
        }
        // never truncate silently: the client sends batches of 200
        abort_if(count($answers) > 500, 422, 'Too many answers in one request (maximum 500).');
        $ids = array_values(array_filter(array_column($answers, 'id'), 'is_string'));
        $rows = DB::table('questions')->whereIn('id', $ids)->get(['id', 'payload'])->keyBy('id');
        $out = [];
        foreach ($answers as $a) {
            $id = $a['id'] ?? null;
            if (! is_string($id) || ! isset($rows[$id])) {
                $out[] = ['id' => $id, 'error' => 'unknown question'];

                continue;
            }
            $q = $this->payload($rows[$id]);
            $sel = array_values(array_filter((array) ($a['selected'] ?? []), 'is_string'));
            $out[] = ['id' => $id] + self::score($q, $sel) + $this->reveal($q);
        }

        return response()->json(['results' => $out]);
    }

    /** Searchable browser: every canonical record is reachable here. */
    public function browse(Request $request): JsonResponse
    {
        $q = DB::table('questions');
        $tags = array_values(array_filter((array) $request->input('tags', []), 'is_string'));
        if ($tags) {
            $q->whereIn('id', DB::table('question_tags')->whereIn('tag', $tags)->select('question_id'));
        }
        $s = $request->input('q', '');
        if (is_string($s) && ($s = trim(mb_substr($s, 0, 200))) !== '') {
            foreach (preg_split('/\s+/', mb_strtolower($s)) as $word) {
                // literal substring match (no LIKE wildcards to escape)
                $q->whereRaw('instr(search_text, ?) > 0', [$word]);
            }
        }
        if (is_string($src = $request->input('source')) && $src !== '') {
            $q->whereIn('id', DB::table('question_sources')->where('source_id', $src)->select('question_id'));
        }
        foreach (['tier' => 'scoring_tier', 'status' => 'answer_status', 'completeness' => 'completeness', 'type' => 'type'] as $param => $col) {
            if (is_string($v = $request->input($param)) && $v !== '') {
                $q->where($col, $v);
            }
        }
        if ($request->filled('min_sessions')) {
            $q->where('exam_sessions', '>=', (int) $request->input('min_sessions'));
        }
        if ($request->boolean('variants')) {
            $q->whereNotNull('variant_group');
        }
        if (is_string($vg = $request->input('variant_group')) && $vg !== '') {
            $q->where('variant_group', $vg);
        }
        if ($request->has('ids')) {   // bookmark / progress filters resolved in the browser
            $q->whereIn('id', array_slice(array_filter((array) $request->input('ids'), 'is_string'), 0, 2000));
        }
        $total = (clone $q)->count();
        $per = min(100, max(10, (int) $request->input('per_page', 25)));
        $page = max(1, (int) $request->input('page', 1));
        $rows = $q->orderBy('position')->offset(($page - 1) * $per)->limit($per)->get([
            'id', 'type', 'subject_id', 'topic_id', 'subtopic_id', 'scoring_tier', 'answer_status', 'completeness',
            'exam_sessions', 'occurrence_count', 'source_count', 'variant_group', 'stem', 'has_options',
        ]);

        return response()->json(['total' => $total, 'page' => $page, 'per_page' => $per, 'questions' => $rows]);
    }

    /** Record for the browser's detail view. The answer is only included when explicitly requested (?reveal=1). */
    public function detail(Request $request, string $id): JsonResponse
    {
        $row = DB::table('questions')->where('id', $id)->first(['id', 'payload']);
        abort_if(! $row, 404, 'Unknown question');
        $q = $this->payload($row);
        $variants = $q['variant_group_id']
            ? DB::table('questions')->where('variant_group', $q['variant_group_id'])->where('id', '!=', $id)->orderBy('position')->get(['id', 'stem'])
            : [];

        return response()->json(['question' => $this->publicView($q), 'reveal' => $request->boolean('reveal') ? $this->reveal($q) : null,
            'variants' => $variants, 'variant_group' => $q['variant_group_id'],
            'classification' => [
                'confidence' => $q['classification_confidence'], 'rationale' => $q['classification_rationale'],
                'secondary_subjects' => $q['secondary_subjects'], 'secondary_tags' => $q['secondary_tags'],
            ]]);
    }

    /** Source scans / screenshots. They can show ticked answers, so the UI links them only after submission. */
    public function media(string $path): BinaryFileResponse
    {
        $id = 'media/'.$path;
        $m = DB::table('media')->where('id', $id)->first();
        abort_if(! $m || $m->missing, 404);
        $root = DB::table('bank_meta')->where('key', 'bank_path')->value('value') ?: config('bank.path');
        $file = realpath($root.'/'.$id);
        $base = realpath($root.'/media');
        abort_if(! $file || ! $base || ! str_starts_with($file, $base), 404);

        return response()->file($file, ['Cache-Control' => 'public, max-age=86400']);
    }
}

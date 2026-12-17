<?php

// Records the Laravel application's answers to a broad set of API requests, so that the Rust
// port in the desktop app can be required to return exactly the same JSON (tests/parity.rs).
//
// Usage: php desktop/scripts/parity.php <output.json>

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$out = $argv[1] ?? null;
if (! $out) {
    fwrite(STDERR, "usage: php parity.php <output.json>\n");
    exit(2);
}
$webapp = dirname(__DIR__, 2).'/webapp';
require $webapp.'/vendor/autoload.php';
$app = require $webapp.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);

$cases = [];
$call = function (string $method, string $path, $body = null) use (&$cases, $kernel) {
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    $req = Request::create('/api'.$path, $method, [], [], [], $server, $body === null ? null : json_encode($body));
    $res = $kernel->handle($req);
    $status = $res->getStatusCode();
    $cases[] = [
        'path' => $path,
        'body' => $body,
        'status' => $status,
        // decoded as objects so that {} and [] stay distinct when written back
        'response' => $status === 200 ? json_decode($res->getContent()) : null,
    ];
    $kernel->terminate($req, $res);
};

$call('GET', '/meta');
$call('GET', '/index');

$rows = DB::table('questions')->orderBy('position')->get(['id', 'payload']);
$ids = $rows->pluck('id')->all();

// every question, public view
foreach (array_chunk($ids, 500) as $chunk) {
    $call('POST', '/questions', ['ids' => $chunk]);
}
$call('POST', '/questions', ['ids' => ['Q-000003', 'Q-999999', 7, null, 'Q-000001', 'Q-000003']]);
$call('POST', '/questions', ['ids' => 'Q-000002']);
$call('POST', '/questions', []);

// every question, one submission each, in the batches the front end uses
$answers = [];
foreach ($rows as $i => $r) {
    $q = json_decode($r->payload, true);
    $opt = array_column($q['options_with_stable_ids'], 'id');
    $key = $q['training_answer_option_ids'];
    $selected = match ($i % 6) {
        0 => $key,
        1 => array_slice($opt, 0, 1),
        2 => [],
        3 => array_reverse(array_merge($key, $key)),            // order and duplicates must not matter
        4 => array_merge(array_slice($opt, -1), ['o99', 5]),    // unknown / non-string ids are ignored
        default => $opt,
    };
    $answers[] = ['id' => $r->id, 'selected' => $selected];
}
foreach (array_chunk($answers, 200) as $chunk) {
    $call('POST', '/answer', ['answers' => $chunk]);
}
$call('POST', '/answer', ['id' => 'Q-000001', 'selected' => ['o1']]);
$call('POST', '/answer', ['id' => 'Q-000001', 'selected' => 'o2']);
$call('POST', '/answer', ['id' => 'Q-000001']);
$call('POST', '/answer', ['id' => 'Q-999999', 'selected' => ['o1']]);
$call('POST', '/answer', ['answers' => [['id' => 12, 'selected' => []], ['selected' => ['o1']], ['id' => 'Q-000010', 'selected' => ['o1', 'o2']]]]);
$call('POST', '/answer', ['answers' => array_fill(0, 501, ['id' => 'Q-000001', 'selected' => []])]);

// question bank browser
$browse = [
    [], ['page' => 2], ['page' => 44, 'per_page' => 25], ['page' => 999], ['per_page' => 100, 'page' => 11], ['per_page' => 3], ['per_page' => 1000],
    ['per_page' => 'abc', 'page' => '2'], ['page' => 0], ['page' => -3], ['page' => null, 'per_page' => null],
    ['q' => 'pheochromocytoma'], ['q' => '  Cushing   syndrome '], ['q' => 'Q-000100'], ['q' => 'ADRENAL'], ['q' => '%'], ['q' => 'a_c'], ['q' => 'zzzznotaword'],
    ['q' => ['x']], ['q' => ''], ['q' => "insulin\tresistance"], ['q' => 'è'], ['q' => 'β'],
    ['tags' => ['A']], ['tags' => ['B']], ['tags' => ['C5']], ['tags' => ['D3', 'A1']], ['tags' => ['C3.2']], ['tags' => ['X']], ['tags' => 'D'], ['tags' => ['nope']], ['tags' => [5]],
    ['source' => 'SRC-012'], ['source' => 'SRC-001', 'per_page' => 100], ['source' => ['SRC-001']], ['source' => 'SRC-999'],
    ['tier' => 'trusted'], ['tier' => 'provisional', 'page' => 3], ['tier' => 'unscorable'], ['tier' => 'self_assessed', 'tags' => ['C']], ['tier' => ['trusted']],
    ['status' => 'conflicting'], ['status' => 'potentially_outdated'], ['status' => 'ai_proposed', 'q' => 'thyroid'],
    ['completeness' => 'incomplete'], ['completeness' => 'topic_prompt_only', 'tags' => ['A']], ['type' => 'multiple_correct'], ['type' => 'true_false'],
    ['min_sessions' => 1], ['min_sessions' => 2], ['min_sessions' => '3'], ['min_sessions' => ''], ['min_sessions' => 0], ['min_sessions' => 'x'], ['min_sessions' => 2.7],
    ['variants' => true], ['variants' => 'true'], ['variants' => 1], ['variants' => 'no'], ['variants' => false], ['variants' => true, 'tier' => 'trusted'],
    ['variant_group' => 'VG-0001'], ['variant_group' => 'VG-0050'], ['variant_group' => ''],
    ['ids' => ['Q-000005', 'Q-000900', 'Q-000001', 'nope']], ['ids' => []], ['ids' => null], ['ids' => 'Q-000007'], ['ids' => array_slice($ids, 100, 700), 'tier' => 'trusted', 'per_page' => 50, 'page' => 2],
    ['q' => 'liver', 'tags' => ['D'], 'tier' => 'trusted', 'min_sessions' => 1, 'per_page' => 10, 'page' => 2],
];
foreach ($browse as $b) {
    $call('POST', '/browse', $b);
}

// detail view, with and without the answer
foreach ($ids as $i => $id) {
    if ($i % 12 === 0) {
        $call('GET', '/question/'.$id);
        $call('GET', '/question/'.$id.'?reveal=1');
    }
}
foreach (DB::table('questions')->whereNotNull('variant_group')->orderBy('position')->limit(8)->pluck('id') as $id) {
    $call('GET', '/question/'.$id.'?reveal=1');
}
$call('GET', '/question/Q-000762?reveal=true');
$call('GET', '/question/Q-000762?reveal=0');
$call('GET', '/question/Q-999999');
$call('GET', '/question/Q-999999?reveal=1');

@mkdir(dirname($out), 0777, true);
file_put_contents($out, json_encode(['cases' => $cases], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$by = array_count_values(array_map(fn ($c) => $c['status'], $cases));
fwrite(STDERR, 'parity fixture: '.count($cases).' requests ('.json_encode($by).")\n");

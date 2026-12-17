// Phase 7 tests for the browser-side logic (option ordering and per-student progress).
// Run with:  node --test tests/js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '../..');

/** The scripts are plain browser files (UMD); evaluate them exactly as shipped. */
function load(file) {
  const module = { exports: {} };
  new Function('module', readFileSync(path.join(root, 'public/js', file), 'utf8'))(module);
  return module.exports;
}
const Shuffle = load('shuffle.js');
const Progress = load('progress.js');
const bank = JSON.parse(readFileSync(path.resolve(root, process.env.BANK_PATH || '../bank', 'question_bank.json'), 'utf8'));
const questions = bank.questions;
const scorable = questions.filter(q => q.scoring_tier === 'trusted' || q.scoring_tier === 'provisional');

function memoryStorage() {
  const m = new Map();
  return { getItem: k => (m.has(k) ? m.get(k) : null), setItem: (k, v) => m.set(k, String(v)), removeItem: k => m.delete(k), _m: m };
}
const opts = q => q.options_with_stable_ids.map(o => ({ id: o.id, text: o.text, label: o.original_label }));
const ids = list => list.map(o => o.id);

test('every scorable question: any displayed order keeps ids, texts and the correct answer together', () => {
  let orders = 0;
  for (const q of scorable) {
    const original = opts(q);
    const textById = Object.fromEntries(original.map(o => [o.id, o.text]));
    const key = q.training_answer_option_ids;
    for (let seed = 1; seed <= 40; seed++) {
      const shown = Shuffle.order(original, q.shuffle_safety_status, q.shuffle_pinned_last_option_ids, Shuffle.rng(seed * 7919 + orders));
      orders++;
      assert.equal(shown.length, original.length, q.question_id);
      assert.deepEqual(ids(shown).slice().sort(), ids(original).slice().sort(), q.question_id + ' same option set');
      for (const o of shown) assert.equal(o.text, textById[o.id], q.question_id + ' text stays attached to its id');
      assert.equal(new Set(shown.map(o => o.letter)).size, shown.length, q.question_id + ' display letters unique');
      // the student clicks the options whose TEXT is right, wherever they are: the submitted ids equal the key
      const picked = shown.filter(o => key.includes(o.id)).map(o => o.id);
      assert.ok(Shuffle.sameSet(picked, key), q.question_id);
      // a position-based key (the original letter position) would break; the id-based one does not
      const wrong = shown.find(o => !key.includes(o.id));
      if (wrong) assert.ok(!Shuffle.sameSet([wrong.id], key));
    }
  }
  assert.ok(orders > 20000);
});

test('fixed-order questions are never reordered and keep their original letters', () => {
  const fixed = questions.filter(q => q.shuffle_safety_status === 'fixed_order');
  assert.ok(fixed.length > 0);
  for (const q of fixed) {
    for (let seed = 0; seed < 50; seed++) {
      const shown = Shuffle.order(opts(q), 'fixed_order', q.shuffle_pinned_last_option_ids, Shuffle.rng(seed));
      assert.deepEqual(ids(shown), ids(opts(q)), q.question_id);
    }
  }
});

test('pinned options ("all of the above", "both A and B"…) stay last in their original order', () => {
  const pinnedQs = questions.filter(q => q.shuffle_safety_status === 'partial_shuffle_pinned_last');
  assert.ok(pinnedQs.length > 0);
  let moved = 0;
  for (const q of pinnedQs) {
    const original = opts(q);
    const pinned = q.shuffle_pinned_last_option_ids;
    assert.ok(pinned.length > 0 && pinned.length < original.length, q.question_id + ' has a usable pin list');
    const expectTail = ids(original).filter(id => pinned.includes(id));
    for (let seed = 0; seed < 50; seed++) {
      const shown = ids(Shuffle.order(original, q.shuffle_safety_status, pinned, Shuffle.rng(seed)));
      assert.deepEqual(shown.slice(-pinned.length), expectTail, q.question_id);
      if (shown.join() !== ids(original).join()) moved++;
    }
  }
  assert.ok(moved > 0, 'the free options are really shuffled');
});

test('safe questions are really shuffled, uniformly enough, and reproducibly for a given seed', () => {
  const o = ['o1', 'o2', 'o3', 'o4'].map(id => ({ id, text: id, label: id }));
  const seen = {};
  const rnd = Shuffle.rng(42);
  for (let i = 0; i < 24000; i++) {
    const k = ids(Shuffle.order(o, 'safe', [], rnd)).join('');
    seen[k] = (seen[k] || 0) + 1;
  }
  assert.equal(Object.keys(seen).length, 24, 'all 24 permutations occur');
  for (const k in seen) assert.ok(seen[k] > 800 && seen[k] < 1200, k + ' frequency ' + seen[k]);
  assert.deepEqual(Shuffle.order(o, 'safe', [], Shuffle.rng(5)), Shuffle.order(o, 'safe', [], Shuffle.rng(5)));
  // unknown status or inconsistent pin data: order is left untouched
  assert.deepEqual(ids(Shuffle.order(o, 'whatever', [], rnd)), ids(o));
  assert.deepEqual(ids(Shuffle.order(o, 'partial_shuffle_pinned_last', [], rnd)), ids(o));
  assert.deepEqual(ids(Shuffle.order(o, 'partial_shuffle_pinned_last', ids(o), rnd)), ids(o));
});

test('sameSet: exact set equality, order-independent, multiple answers', () => {
  assert.ok(Shuffle.sameSet(['o1', 'o3'], ['o3', 'o1']));
  assert.ok(!Shuffle.sameSet(['o1'], ['o1', 'o3']));
  assert.ok(!Shuffle.sameSet(['o1', 'o3', 'o2'], ['o1', 'o3']));
  assert.ok(!Shuffle.sameSet(['o1', 'o1'], ['o1', 'o3']));
  assert.ok(!Shuffle.sameSet([], ['o1']));
});

test('incorrect → correct: leaves the active review queue, stays in the mistake history', () => {
  const st = new Progress.Store(memoryStorage());
  st.record('Q-000001', { t: '2026-01-01T10:00:00Z', sel: ['o2'], ok: false });
  let s = st.of('Q-000001');
  assert.equal(s.currentlyIncorrect, true);
  assert.equal(s.everIncorrect, true);
  st.record('Q-000001', { t: '2026-01-02T10:00:00Z', sel: ['o1'], ok: true });
  s = st.of('Q-000001');
  assert.equal(s.currentlyIncorrect, false, 'no longer in "currently incorrect"');
  assert.equal(s.everIncorrect, true, 'still in "ever incorrect"');
  assert.equal(s.mistakeCorrected, true);
  assert.equal(s.mastered, false);
  assert.equal(st.history('Q-000001').length, 2, 'the wrong attempt is not erased');
  assert.equal(st.history('Q-000001')[0].ok, false);
  st.record('Q-000001', { t: '2026-01-03T10:00:00Z', sel: ['o1'], ok: true });
  assert.equal(st.of('Q-000001').mastered, true);
  st.record('Q-000001', { t: '2026-01-04T10:00:00Z', sel: ['o3'], ok: false });
  s = st.of('Q-000001');
  assert.equal(s.currentlyIncorrect, true, 'a new mistake puts it back in the queue');
  assert.equal(s.mastered, false);
  assert.deepEqual([s.attempts, s.correct, s.incorrect, s.first, s.last], [4, 2, 2, false, false]);
});

test('unscorable and self-assessed attempts never count as mistakes or in accuracy', () => {
  const st = new Progress.Store(memoryStorage());
  st.record('Q-000002', { t: '2026-01-01T10:00:00Z', sel: ['o1'], ok: null });
  st.record('Q-000003', { t: '2026-01-01T10:01:00Z', sel: [], ok: false, self: true });
  for (const id of ['Q-000002', 'Q-000003']) {
    const s = st.of(id);
    assert.equal(s.attempts, 0);
    assert.equal(s.everIncorrect, false);
    assert.equal(s.currentlyIncorrect, false);
    assert.equal(s.seen, true);
  }
  assert.equal(st.of('Q-000003').selfAttempts, 1);
});

test('progress persists across sessions (reload from storage)', () => {
  const storage = memoryStorage();
  const a = new Progress.Store(storage);
  a.record('Q-000010', { t: '2026-02-01T08:00:00Z', sel: ['o1'], ok: true, mode: 'exam' });
  a.toggleBookmark('Q-000011');
  a.report('Q-000012', 'wrong_answer', 'check');
  const b = new Progress.Store(storage);
  assert.equal(b.loadError, null);
  assert.deepEqual(b.history('Q-000010'), a.history('Q-000010'));
  assert.equal(b.history('Q-000010')[0].mode, 'exam');
  assert.ok(b.isBookmarked('Q-000011'));
  assert.equal(b.data.reports.length, 1);
  // corrupted storage does not crash the application and does not silently overwrite anything
  storage.setItem(Progress.KEY, '{not json');
  const c = new Progress.Store(storage);
  assert.ok(c.loadError);
  assert.deepEqual(c.data.attempts, {});
});

test('export → import (replace) reproduces the progress; merge does not duplicate', () => {
  const a = new Progress.Store(memoryStorage());
  a.record('Q-000001', { t: '2026-01-01T10:00:00Z', sel: ['o2'], ok: false });
  a.record('Q-000001', { t: '2026-01-02T10:00:00Z', sel: ['o1'], ok: true });
  a.record('Q-000500', { t: '2026-01-02T11:00:00Z', sel: ['o1', 'o3'], ok: true });
  a.toggleBookmark('Q-000500');
  const file = a.exportJSON();

  const b = new Progress.Store(memoryStorage());
  const r = b.importJSON(file, 'replace');
  assert.deepEqual(r, { attemptsAdded: 3, skipped: 0 });
  assert.deepEqual(b.data.attempts, a.data.attempts);
  assert.deepEqual(b.data.bookmarks, a.data.bookmarks);

  // merging the same file twice adds nothing
  assert.equal(b.importJSON(file, 'merge').attemptsAdded, 0);
  // merging into different local progress keeps both histories
  const c = new Progress.Store(memoryStorage());
  c.record('Q-000001', { t: '2026-03-01T10:00:00Z', sel: ['o4'], ok: false });
  c.record('Q-000777', { t: '2026-03-01T10:05:00Z', sel: ['o1'], ok: true });
  assert.equal(c.importJSON(file, 'merge').attemptsAdded, 3);
  assert.equal(c.history('Q-000001').length, 3);
  assert.equal(c.of('Q-000001').currentlyIncorrect, true, 'the most recent attempt (by time) decides');
  assert.equal(c.history('Q-000777').length, 1);
});

test('import rejects foreign or malformed files and skips invalid records', () => {
  const st = new Progress.Store(memoryStorage());
  st.record('Q-000001', { t: '2026-01-01T10:00:00Z', sel: ['o1'], ok: true });
  assert.throws(() => st.importJSON('not json', 'replace'));
  assert.throws(() => st.importJSON('{"app":"something-else","schema":1,"attempts":{}}', 'replace'), /not exported by this application/);
  assert.throws(() => st.importJSON('{"app":"emg-question-bank","schema":99,"attempts":{}}', 'replace'), /Unsupported/);
  assert.throws(() => st.importJSON('{"app":"emg-question-bank","schema":1,"attempts":[]}', 'replace'));
  assert.equal(st.history('Q-000001').length, 1, 'a rejected import leaves existing progress untouched');
  const r = st.importJSON(JSON.stringify({ app: 'emg-question-bank', schema: 1, attempts: {
    'Q-000002': [{ t: '2026-01-01T00:00:00Z', sel: ['o1'], ok: true }, { t: 5, sel: 'o1', ok: 'yes' }],
    '__proto__x': [{ t: 'x', sel: [], ok: true }],
  } }), 'merge');
  assert.equal(r.attemptsAdded, 1);
  assert.equal(r.skipped, 2);
});

test('dashboard: coverage and accuracy are separate; filters by subject add up to the whole bank', () => {
  const index = questions.map(q => ({ id: q.question_id, s: q.primary_subject, t: q.primary_topic, st: q.primary_subtopic, tier: q.scoring_tier }));
  const st = new Progress.Store(memoryStorage());
  const some = scorable.slice(0, 10);
  some.forEach((q, i) => st.record(q.question_id, { t: '2026-01-01T10:0' + i + ':00Z', sel: [], ok: i < 4 }));
  st.record(some[5].question_id, { t: '2026-01-02T10:00:00Z', sel: [], ok: true });
  const d = st.dashboard(index, 5);
  const t = d.totals;
  assert.equal(t.available, questions.length);
  assert.equal(t.scorable, scorable.length);
  assert.equal(t.attempted, 10);
  assert.equal(t.unseen, scorable.length - 10);
  assert.equal(t.attempts, 11);
  assert.equal(t.correct, 5);
  assert.equal(t.firstOk, 4);
  assert.equal(t.lastOk, 5);
  assert.equal(t.toReview, 5);
  assert.equal(t.everIncorrect, 6);
  assert.equal(t.completion, 10 / scorable.length);
  assert.equal(t.accuracy, 5 / 11);
  assert.equal(t.selfTotal, questions.filter(q => q.scoring_tier === 'self_assessed').length);
  const subjects = Object.values(d.groups).filter(g => g.kind === 'subject');
  assert.equal(subjects.reduce((n, g) => n + g.total, 0), questions.length, 'each question is counted in exactly one primary subject');
  assert.equal(subjects.reduce((n, g) => n + g.scorable, 0), scorable.length);
  assert.equal(subjects.reduce((n, g) => n + g.attempted, 0), 10);
  for (const g of subjects) if (g.attempted < 5) assert.equal(g.rankable, false, 'small samples are not ranked');
  // an empty history yields no accuracy at all rather than 0 %
  const e = new Progress.Store(memoryStorage()).dashboard(index, 5).totals;
  assert.equal(e.accuracy, null);
  assert.equal(e.completion, 0);
});

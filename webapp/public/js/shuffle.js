/*
 * Answer-option ordering. Pure functions, usable in the browser (window.EMGShuffle)
 * and in Node (module.exports) so they can be tested over many permutations.
 *
 * Scoring never depends on the order produced here: options keep their stable ids
 * (o1, o2, …) and the server compares id sets.
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else root.EMGShuffle = factory();
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  /** Small seedable PRNG (mulberry32) so tests are reproducible. */
  function rng(seed) {
    let a = seed >>> 0;
    return function () {
      a |= 0; a = (a + 0x6d2b79f5) | 0;
      let t = Math.imul(a ^ (a >>> 15), 1 | a);
      t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
  }

  function fisherYates(list, random) {
    const a = list.slice();
    for (let i = a.length - 1; i > 0; i--) {
      const j = Math.floor(random() * (i + 1));
      const t = a[i]; a[i] = a[j]; a[j] = t;
    }
    return a;
  }

  /**
   * @param options  [{id, text, label}] in ORIGINAL order
   * @param status   'safe' | 'partial_shuffle_pinned_last' | 'fixed_order' | 'not_applicable'
   * @param pinned   ids that must stay at the end, in their original relative order
   * @param random   () => [0,1)
   * @returns [{id, text, label, letter}] — `letter` is what the student sees
   */
  function order(options, status, pinned, random) {
    random = random || Math.random;
    pinned = pinned || [];
    let out;
    if (status === 'safe') {
      out = fisherYates(options, random);
    } else if (status === 'partial_shuffle_pinned_last' && pinned.length > 0 && pinned.length < options.length) {
      const free = options.filter(o => pinned.indexOf(o.id) === -1);
      const last = options.filter(o => pinned.indexOf(o.id) !== -1);
      out = fisherYates(free, random).concat(last);
    } else {
      // fixed_order, unknown status, or inconsistent pin data: never risk changing the meaning
      out = options.slice();
    }
    // original letters are kept only when the source labels are usable (short and not repeated — one source
    // letters its options "a, b, b, c"); otherwise the options keep their order and are relettered A, B, C…
    const labels = options.map(o => String(o.label || '').toUpperCase());
    const keepLabels = status === 'fixed_order' && labels.every(l => l.length > 0 && l.length <= 2) && new Set(labels).size === labels.length;
    return out.map((o, i) => ({
      id: o.id, text: o.text, label: o.label,
      letter: keepLabels ? String(o.label).toUpperCase() : String.fromCharCode(65 + i),
    }));
  }

  /** Same rule as the server: exact match of id sets. Used only for tests and offline checks. */
  function sameSet(a, b) {
    if (a.length !== b.length) return false;
    const s = new Set(a);
    return b.every(x => s.has(x)) && s.size === new Set(b).size;
  }

  return { rng, fisherYates, order, sameSet };
});

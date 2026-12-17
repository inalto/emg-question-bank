/*
 * Per-student progress, kept in the browser (no account, nothing sent to the server).
 * Pure logic + a thin storage adapter, usable in Node for tests (module.exports).
 *
 * attempts[qid] = [{t, sel:[optionIds], ok:true|false|null, mode:'study'|'exam', self:bool}]
 *   ok === null  -> not scorable (unknown / defective answer): never counted as a mistake
 *   self === true -> self-assessed flash-card (question without options); kept apart from scored accuracy
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else root.EMGProgress = factory();
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';
  const KEY = 'emg.progress.v1';
  const SCHEMA = 1;

  function empty() {
    return { schema: SCHEMA, app: 'emg-question-bank', created: new Date().toISOString(), attempts: {}, bookmarks: {}, reports: [] };
  }

  function validate(d) {
    if (!d || typeof d !== 'object') throw new Error('Not a progress file.');
    if (d.app !== 'emg-question-bank') throw new Error('This file was not exported by this application.');
    if (d.schema !== SCHEMA) throw new Error('Unsupported progress file version: ' + d.schema);
    if (typeof d.attempts !== 'object' || d.attempts === null || Array.isArray(d.attempts)) throw new Error('Progress file has no attempts table.');
    const clean = empty();
    clean.created = typeof d.created === 'string' ? d.created : clean.created;
    let skipped = 0;
    Object.keys(d.attempts).forEach(function (qid) {
      const list = d.attempts[qid];
      if (!/^Q-\d+$/.test(qid) || !Array.isArray(list)) { skipped++; return; }
      const ok = list.filter(function (a) {
        return a && typeof a.t === 'string' && Array.isArray(a.sel) && (a.ok === true || a.ok === false || a.ok === null);
      }).map(function (a) {
        return { t: a.t, sel: a.sel.filter(function (x) { return typeof x === 'string'; }), ok: a.ok, mode: a.mode === 'exam' ? 'exam' : 'study', self: a.self === true };
      });
      skipped += list.length - ok.length;
      if (ok.length) clean.attempts[qid] = ok;
    });
    Object.keys(d.bookmarks || {}).forEach(function (qid) { if (/^Q-\d+$/.test(qid)) clean.bookmarks[qid] = String(d.bookmarks[qid]); });
    (Array.isArray(d.reports) ? d.reports : []).forEach(function (r) {
      if (r && typeof r.qid === 'string') clean.reports.push({ qid: r.qid, t: String(r.t || ''), reason: String(r.reason || ''), note: String(r.note || '') });
    });
    return { data: clean, skipped: skipped };
  }

  /** Summary of one question's history. */
  function summarize(list) {
    const s = { attempts: 0, correct: 0, incorrect: 0, unscored: 0, first: null, last: null, lastAt: null,
      everIncorrect: false, currentlyIncorrect: false, mistakeCorrected: false, streak: 0, mastered: false,
      selfAttempts: 0, selfLast: null, seen: false };
    if (!list || !list.length) return s;
    s.seen = true;
    const sorted = list.slice().sort(function (a, b) { return a.t < b.t ? -1 : a.t > b.t ? 1 : 0; });
    sorted.forEach(function (a) {
      if (a.self) { s.selfAttempts++; s.selfLast = a.ok; s.lastAt = a.t; return; }
      if (a.ok === null) { s.unscored++; s.lastAt = a.t; return; }
      s.attempts++;
      if (a.ok) { s.correct++; s.streak++; } else { s.incorrect++; s.streak = 0; s.everIncorrect = true; }
      if (s.first === null) s.first = a.ok;
      s.last = a.ok;
      s.lastAt = a.t;
    });
    s.currentlyIncorrect = s.last === false;
    s.mistakeCorrected = s.everIncorrect && s.last === true;
    s.mastered = s.streak >= 2;           // answered correctly on the two most recent scored attempts
    return s;
  }

  function Store(storage) {
    this.storage = storage;
    this.data = empty();
    this.loadError = null;
    try {
      const raw = storage && storage.getItem(KEY);
      if (raw) this.data = validate(JSON.parse(raw)).data;
    } catch (e) { this.loadError = e.message; }
  }
  Store.prototype.save = function () {
    if (this.storage) this.storage.setItem(KEY, JSON.stringify(this.data));
  };
  Store.prototype.record = function (qid, attempt) {
    const a = { t: attempt.t || new Date().toISOString(), sel: attempt.sel || [], ok: attempt.ok === undefined ? null : attempt.ok,
      mode: attempt.mode === 'exam' ? 'exam' : 'study', self: attempt.self === true };
    (this.data.attempts[qid] = this.data.attempts[qid] || []).push(a);
    this.save();
    return a;
  };
  Store.prototype.of = function (qid) { return summarize(this.data.attempts[qid]); };
  Store.prototype.history = function (qid) { return (this.data.attempts[qid] || []).slice(); };
  Store.prototype.isBookmarked = function (qid) { return !!this.data.bookmarks[qid]; };
  Store.prototype.toggleBookmark = function (qid) {
    if (this.data.bookmarks[qid]) delete this.data.bookmarks[qid]; else this.data.bookmarks[qid] = new Date().toISOString();
    this.save();
    return !!this.data.bookmarks[qid];
  };
  Store.prototype.report = function (qid, reason, note) {
    this.data.reports.push({ qid: qid, t: new Date().toISOString(), reason: reason, note: note || '' });
    this.save();
  };
  Store.prototype.exportJSON = function () {
    return JSON.stringify(Object.assign({}, this.data, { exported: new Date().toISOString() }), null, 1);
  };
  /** mode 'replace' overwrites; 'merge' keeps both histories without duplicating identical attempts. */
  Store.prototype.importJSON = function (text, mode) {
    const res = validate(JSON.parse(text));
    const inc = res.data;
    let added = 0;
    if (mode === 'replace') {
      this.data = inc;
      Object.keys(inc.attempts).forEach(function (q) { added += inc.attempts[q].length; });
    } else {
      const cur = this.data;
      Object.keys(inc.attempts).forEach(function (q) {
        const have = new Set((cur.attempts[q] || []).map(function (a) { return a.t + '|' + a.sel.join(',') + '|' + a.ok; }));
        inc.attempts[q].forEach(function (a) {
          const k = a.t + '|' + a.sel.join(',') + '|' + a.ok;
          if (!have.has(k)) { (cur.attempts[q] = cur.attempts[q] || []).push(a); have.add(k); added++; }
        });
      });
      Object.keys(inc.bookmarks).forEach(function (q) { if (!cur.bookmarks[q]) cur.bookmarks[q] = inc.bookmarks[q]; });
      const seen = new Set(cur.reports.map(function (r) { return r.qid + '|' + r.t; }));
      inc.reports.forEach(function (r) { if (!seen.has(r.qid + '|' + r.t)) cur.reports.push(r); });
    }
    this.save();
    return { attemptsAdded: added, skipped: res.skipped };
  };
  Store.prototype.reset = function () { this.data = empty(); this.save(); };

  /**
   * Dashboard figures over a question index ([{id, s, t, st, tier, opt, …}]).
   * Coverage (how much was attempted) and accuracy (how well) are reported separately.
   */
  Store.prototype.dashboard = function (index, minForRanking) {
    const self = this;
    const tot = { available: index.length, scorable: 0, attempted: 0, unseen: 0, attempts: 0, correct: 0, firstN: 0, firstOk: 0, lastN: 0, lastOk: 0,
      toReview: 0, everIncorrect: 0, mastered: 0, selfTotal: 0, selfSeen: 0, bookmarked: Object.keys(this.data.bookmarks).length };
    const groups = {};
    function g(kind, id) {
      const k = kind + ':' + id;
      return groups[k] = groups[k] || { kind: kind, id: id, total: 0, scorable: 0, attempted: 0, attempts: 0, correct: 0, lastN: 0, lastOk: 0, toReview: 0, mastered: 0, selfTotal: 0, selfSeen: 0 };
    }
    index.forEach(function (q) {
      const s = self.of(q.id);
      const scorable = q.tier === 'trusted' || q.tier === 'provisional';
      const buckets = [g('subject', q.s)];
      if (q.t) buckets.push(g('topic', q.t));
      if (q.st) buckets.push(g('subtopic', q.st));
      buckets.forEach(function (b) { b.total++; });
      if (q.tier === 'self_assessed') {
        tot.selfTotal++;
        if (s.selfAttempts) tot.selfSeen++;
        buckets.forEach(function (b) { b.selfTotal++; if (s.selfAttempts) b.selfSeen++; });
        return;
      }
      if (!scorable) return;
      tot.scorable++;
      buckets.forEach(function (b) { b.scorable++; });
      if (!s.attempts) { tot.unseen++; return; }
      tot.attempted++;
      tot.attempts += s.attempts; tot.correct += s.correct;
      tot.firstN++; if (s.first) tot.firstOk++;
      tot.lastN++; if (s.last) tot.lastOk++;
      if (s.currentlyIncorrect) tot.toReview++;
      if (s.everIncorrect) tot.everIncorrect++;
      if (s.mastered) tot.mastered++;
      buckets.forEach(function (b) {
        b.attempted++; b.attempts += s.attempts; b.correct += s.correct; b.lastN++;
        if (s.last) b.lastOk++;
        if (s.currentlyIncorrect) b.toReview++;
        if (s.mastered) b.mastered++;
      });
    });
    const pct = function (a, b) { return b ? a / b : null; };
    tot.completion = pct(tot.attempted, tot.scorable);
    tot.accuracy = pct(tot.correct, tot.attempts);
    tot.firstAccuracy = pct(tot.firstOk, tot.firstN);
    tot.lastAccuracy = pct(tot.lastOk, tot.lastN);
    Object.keys(groups).forEach(function (k) {
      const b = groups[k];
      b.coverage = pct(b.attempted, b.scorable);
      b.accuracy = pct(b.correct, b.attempts);
      b.lastAccuracy = pct(b.lastOk, b.lastN);
      b.mastery = pct(b.mastered, b.scorable);
      b.rankable = b.attempted >= (minForRanking || 5);
    });
    return { totals: tot, groups: groups };
  };

  return { KEY: KEY, Store: Store, summarize: summarize, validate: validate, empty: empty };
});

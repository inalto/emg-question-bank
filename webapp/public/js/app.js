/* EndoMet & Gastro — training application (vanilla JS, no build step). */
(function () {
  'use strict';
  const $main = document.getElementById('main');
  const $modal = document.getElementById('modal');
  // localStorage can be unavailable (privacy mode, blocked) or full: fall back to memory and say so.
  const storage = (function () {
    const mem = {}; let real = null;
    try { real = window.localStorage; real.setItem('emg.test', '1'); real.removeItem('emg.test'); } catch (e) { real = null; }
    const api = { persistent: !!real, failed: false,
      getItem: k => { try { if (real) return real.getItem(k); } catch (e) { /* fall through */ } return k in mem ? mem[k] : null; },
      setItem: (k, v) => { mem[k] = String(v); try { if (real) real.setItem(k, v); } catch (e) { api.failed = true; } },
      removeItem: k => { delete mem[k]; try { if (real) real.removeItem(k); } catch (e) { /* ignore */ } } };
    return api;
  })();
  const store = new EMGProgress.Store(storage);
  const SESSION_KEY = 'emg.session.v1';
  const CONFIG_KEY = 'emg.config.v1';
  const S = { meta: null, index: [], byId: {}, names: {}, parent: {}, kids: {}, qcache: {}, reveal: {}, session: null, timer: null };

  // ---------- helpers ----------
  const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const pct = v => (v == null ? '—' : Math.round(v * 100) + '%');
  const fmtDate = t => { try { return new Date(t).toLocaleString(); } catch (e) { return t; } };
  const TIER = { trusted: 'Trusted answer', provisional: 'Provisional answer', unscorable: 'No usable answer', self_assessed: 'Self-assessed (no options)' };
  const STATUS = { student_provided: 'Student-marked, AI-concordant', ai_proposed: 'AI-proposed', conflicting: 'Conflicting answers', potentially_outdated: 'Potentially outdated', ambiguous_or_defective: 'Ambiguous / defective', unknown: 'Unknown answer' };
  const TYPE = { single_best_answer: 'Single best answer', multiple_correct: 'Multiple correct answers', true_false: 'True / false', open_ended: 'Open question', recalled_no_options: 'Recalled question (no options)', topic_prompt: 'Oral / topic prompt', matching: 'Matching', fill_in: 'Fill in', other: 'Other' };

  // Desktop build (Tauri): the same API is implemented in Rust and called through the app bridge.
  const desktop = window.__TAURI__ && window.__TAURI__.core ? window.__TAURI__.core : null;
  async function api(path, body) {
    if (desktop) {
      try { return await desktop.invoke('api', { path: path, body: body === undefined ? null : body }); }
      catch (e) { throw new Error(typeof e === 'string' ? e : (e && e.message) || 'Application error on ' + path); }
    }
    const opt = body === undefined ? {} : { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) };
    const r = await fetch('/api' + path, opt);
    if (!r.ok) throw new Error('Server error ' + r.status + ' on ' + path);
    return r.json();
  }
  function bar(v, cls) {
    if (v == null) return '<span class="bar"><i style="width:0"></i></span>—';
    const c = cls === 'acc' ? ' acc' + (v < 0.6 ? ' low' : v < 0.8 ? ' mid' : '') : '';
    return '<span class="bar' + c + '"><i style="width:' + Math.round(v * 100) + '%"></i></span>' + pct(v);
  }
  function name(id) { return S.names[id] || id || ''; }
  function crumbs(q) { return [q.s || q.subject, q.t || q.topic, q.st || q.subtopic].filter(Boolean).map(name).join(' › '); }
  function saveSession() { if (S.session) storage.setItem(SESSION_KEY, JSON.stringify(S.session)); else storage.removeItem(SESSION_KEY); }
  function toast(msg) { modal('<p>' + esc(msg) + '</p><div class="row end"><button class="btn" data-act="close">OK</button></div>'); }
  let modalOpener = null;
  function modal(html) {
    if ($modal.hidden) modalOpener = document.activeElement;
    $modal.innerHTML = '<div role="dialog" aria-modal="true" aria-label="Message">' + html + '</div>'; $modal.hidden = false;
    const dlg = $modal.firstChild, h2 = dlg.querySelector('h2');
    if (h2) { h2.id = 'modal-title'; dlg.removeAttribute('aria-label'); dlg.setAttribute('aria-labelledby', 'modal-title'); }
    const f = $modal.querySelector('select, textarea, input, button'); if (f) f.focus();
  }
  function closeModal() {
    if ($modal.hidden) return;
    $modal.hidden = true; $modal.innerHTML = '';
    if (modalOpener && document.contains(modalOpener)) modalOpener.focus();
    modalOpener = null;
  }
  function download(filename, text, type) {
    if (desktop) {
      desktop.invoke('save_text_file', { filename: filename, contents: text })
        .then(saved => { if (saved) toast('Saved to ' + saved); })
        .catch(e => toast('The file could not be saved: ' + (typeof e === 'string' ? e : e.message)));
      return;
    }
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([text], { type: type || 'application/json' }));
    a.download = filename; document.body.appendChild(a); a.click();
    setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 500);
  }
  function tierTag(t) { return '<span class="tag ' + esc(t) + '">' + esc(TIER[t] || t) + '</span>'; }

  // ---------- boot ----------
  async function boot() {
    try {
      const [meta, idx] = await Promise.all([api('/meta'), api('/index')]);
      S.meta = meta; S.index = idx.questions;
      S.index.forEach(q => { S.byId[q.id] = q; });
      meta.subjects.forEach(s => {
        S.names[s.id] = s.name; S.kids[s.id] = [];
        s.topics.forEach(t => {
          S.names[t.id] = t.name; S.parent[t.id] = s.id; S.kids[s.id].push(t.id); S.kids[t.id] = [];
          t.subtopics.forEach(st => { S.names[st.id] = st.name; S.parent[st.id] = t.id; S.kids[t.id].push(st.id); });
        });
      });
      document.getElementById('foot-bank').textContent = 'Question bank v' + meta.bank_version + ' · ' + meta.totals.archived + ' questions archived · ' +
        (meta.totals.trusted + meta.totals.provisional) + ' eligible for scored training';
      try { S.session = JSON.parse(storage.getItem(SESSION_KEY) || 'null'); } catch (e) { S.session = null; }
      if (idx.count !== meta.totals.archived) console.warn('Index/meta count mismatch', idx.count, meta.totals.archived);
      window.addEventListener('hashchange', route);
      route();
    } catch (e) {
      $main.innerHTML = '<p class="error">The question bank could not be loaded: ' + esc(e.message) + '</p>';
    }
  }

  let firstRoute = true;
  function route() {
    if (location.hash && location.hash.indexOf('#/') !== 0) return;      // not an application route (e.g. the skip link)
    closeModal();
    ensureTimer();
    const hash = location.hash.replace(/^#\/?/, '');
    const [view, arg] = hash.split('/');
    const nav = { '': 'dashboard', train: 'train', exam: 'exam', quiz: S.session && S.session.mode === 'exam' ? 'exam' : 'train', results: 'train', browse: 'browse', q: 'browse', data: 'data' }[view] || 'dashboard';
    document.querySelectorAll('header nav a').forEach(a => a.classList.toggle('on', a.dataset.nav === nav));
    const views = { '': dashboard, train: () => configView('study'), exam: () => configView('exam'), quiz: quizView, results: resultsView, browse: browseView, q: () => detailView(arg), data: dataView };
    const initial = firstRoute; firstRoute = false;
    Promise.resolve((views[view] || dashboard)()).catch(e => { $main.innerHTML = '<p class="error">' + esc(e.message) + '</p>'; })
      .then(() => { if (!initial && !$main.contains(document.activeElement) && $modal.hidden) $main.focus({ preventScroll: true }); });
    window.scrollTo(0, 0);
  }

  // ---------- dashboard ----------
  function dashboard() {
    const d = store.dashboard(S.index, S.meta.min_attempts_for_ranking);
    const t = d.totals, g = d.groups, m = S.meta.totals;
    let h = '<h1>Dashboard</h1>';
    if (!storage.persistent || storage.failed) h += '<p class="note">This browser does not allow the application to save data (storage is blocked or full). Your progress will be lost when you close this page — export it from “Progress &amp; data” before leaving.</p>';
    if (store.loadError) h += '<p class="note">Stored progress could not be read (' + esc(store.loadError) + '). A new empty history is in use; your old data was not overwritten until you answer a question.</p>';
    if (S.session && !S.session.finished) h += '<p class="note info">You have an unfinished ' + (S.session.mode === 'exam' ? 'exam simulation' : 'training session') + ' (' + S.session.ids.length + ' questions)' + (S.session.endsAt ? ' — its clock is still running' : '') + '. <a href="#/quiz">Resume</a></p>';
    h += '<div class="grid kpis">' +
      kpi(m.archived, 'questions archived') + kpi(t.scorable, 'eligible for scored training') + kpi(t.attempted, 'unique questions attempted') +
      kpi(t.unseen, 'not yet attempted') + kpi(pct(t.completion), 'of scorable bank completed') + kpi(pct(t.accuracy), 'overall accuracy (all attempts)') +
      kpi(pct(t.firstAccuracy), 'first-attempt accuracy') + kpi(pct(t.lastAccuracy), 'most-recent-attempt accuracy') +
      kpi(t.toReview, 'currently requiring review') + kpi(t.mastered, 'mastered (2 correct in a row)') + '</div>';
    h += '<p class="small muted">Archived = every question preserved from the source documents. Eligible for scored training = multiple-choice questions with a usable answer (' + m.trusted + ' trusted, ' + m.provisional + ' provisional). ' +
      m.self_assessed + ' recalled questions and oral topics have no options and are studied as self-assessed cards (' + t.selfSeen + ' seen); ' + m.unscorable + ' MCQs have no usable answer and appear only in the question bank browser.</p>';
    h += '<div class="row"><a class="btn" href="#/train">Start training</a>' +
      (t.toReview ? '<button class="btn ghost" data-act="quick" data-pool="current_incorrect">Review current mistakes (' + t.toReview + ')</button>' : '') +
      '<button class="btn ghost" data-act="quick" data-pool="unseen">Practise unseen questions</button><a class="btn quiet" href="#/exam">Exam simulation</a></div>';

    h += '<h2>Performance by subject, topic and subtopic</h2><p class="small muted">Coverage = share of scorable questions you have attempted. Accuracy = correct answers ÷ scored attempts. They measure different things.</p>';
    h += '<div class="card tablewrap"><table><thead><tr><th>Subject / topic</th><th class="num">Questions</th><th class="num">Scorable</th><th>Coverage</th><th>Accuracy</th><th class="num">To review</th><th>Mastery</th></tr></thead><tbody>';
    S.meta.subjects.forEach(s => {
      const b = g['subject:' + s.id]; if (!b) return;
      h += rowG(b, '<b>' + esc(s.name) + '</b> <button class="link small" data-act="toggle" data-target="s-' + s.id + '">topics</button>', '');
      s.topics.forEach(tp => {
        const tb = g['topic:' + tp.id]; if (!tb) return;
        h += rowG(tb, esc(tp.id + ' ' + tp.name), 'sub s-' + s.id, true);
        tp.subtopics.forEach(st => { const sb = g['subtopic:' + st.id]; if (sb) h += rowG(sb, esc(st.name), 'subsub s-' + s.id, true); });
      });
    });
    h += '</tbody></table></div>';

    const ranked = Object.values(g).filter(b => b.kind === 'topic' && b.rankable).sort((a, b) => a.lastAccuracy - b.lastAccuracy);
    h += '<div class="grid cols2"><div class="card"><h3>Weakest topics</h3>';
    if (!ranked.length) h += '<p class="muted small">Topics are ranked only after at least ' + S.meta.min_attempts_for_ranking + ' of their questions have been attempted, to avoid misleading rankings.</p>';
    else h += '<table><tbody>' + ranked.slice(0, 6).map(b => '<tr><td>' + esc(b.id + ' ' + name(b.id)) + '</td><td class="num">' + b.attempted + ' attempted</td><td>' + bar(b.lastAccuracy, 'acc') + '</td></tr>').join('') + '</tbody></table><p class="small muted">Based on your most recent answer to each question.</p>';
    h += '</div><div class="card"><h3>Topic mastery</h3>';
    const mast = Object.values(g).filter(b => b.kind === 'topic' && b.scorable > 0);
    h += '<table><tbody>' + mast.sort((a, b) => a.id.localeCompare(b.id, undefined, { numeric: true })).map(b => {
      const lab = !b.attempted ? 'Unseen' : b.mastery >= 0.8 ? 'Strong' : b.mastery >= 0.5 ? 'Developing' : 'Weak';
      return '<tr><td>' + esc(b.id + ' ' + name(b.id)) + '</td><td>' + bar(b.mastery) + '</td><td class="small">' + lab + '</td></tr>';
    }).join('') + '</tbody></table><p class="small muted">Mastery = share of a topic\'s scorable questions answered correctly on your two most recent attempts.</p></div></div>';

    h += '<h2>Syllabus coverage</h2><div class="heat">' + Object.values(g).filter(b => b.kind === 'topic').sort((a, b) => a.id.localeCompare(b.id, undefined, { numeric: true })).map(b => {
      const c = b.coverage, lvl = !b.scorable ? 0 : c == null || c === 0 ? 0 : c < 0.25 ? 1 : c < 0.5 ? 2 : c < 0.75 ? 3 : 4;
      return '<div class="h' + lvl + '"><b>' + esc(b.id + ' ' + name(b.id)) + '</b>' + (b.scorable ? b.attempted + ' / ' + b.scorable + ' attempted' : 'no scorable questions') + '</div>';
    }).join('') + '</div>';
    $main.innerHTML = h;
    $main.querySelectorAll('tr.sub, tr.subsub').forEach(r => { r.hidden = true; });
  }
  function kpi(v, label) { return '<div class="kpi"><b>' + esc(v) + '</b><span>' + esc(label) + '</span></div>'; }
  function rowG(b, label, cls) {
    return '<tr class="' + cls + '"><td>' + label + '</td><td class="num">' + b.total + '</td><td class="num">' + b.scorable + '</td><td>' + bar(b.coverage) + '</td><td>' + bar(b.accuracy, 'acc') +
      '</td><td class="num">' + b.toReview + '</td><td>' + bar(b.mastery) + '</td></tr>';
  }

  // ---------- pool building ----------
  function loadConfig(mode) { try { return JSON.parse(storage.getItem(CONFIG_KEY + '.' + (mode === 'exam' ? 'exam' : 'study')) || '{}'); } catch (e) { return {}; } }
  function inScope(q, leaves) {
    if (!leaves) return true;
    if (q.st && leaves.has(q.st)) return true;
    for (const x of q.x) {
      if (leaves.has(x)) return true;
      const kids = S.kids[x];
      if (kids && kids.length) {   // topic or subject tag: only when the whole branch is selected
        const all = kids.every(k => (S.kids[k] ? S.kids[k].every(kk => leaves.has(kk)) : leaves.has(k)));
        if (all) return true;
      }
    }
    return false;
  }
  function poolTest(q, pool) {
    const s = store.of(q.id);
    const self = q.tier === 'self_assessed';
    switch (pool) {
      case 'unseen': return self ? !s.selfAttempts : !s.attempts;
      case 'ever_incorrect': return self ? (store.history(q.id).some(a => a.self && a.ok === false)) : s.everIncorrect;
      case 'current_incorrect': return self ? s.selfLast === false : s.currentlyIncorrect;
      case 'prev_correct': return self ? s.selfLast === true : s.correct > 0;
      case 'bookmarked': return store.isBookmarked(q.id);
      default: return true;
    }
  }
  /** Returns unique question ids (a cross-tagged question can match several scopes but is listed once). */
  function buildPool(c) {
    const leaves = c.leaves && c.leaves.length ? new Set(c.leaves) : null;
    const seen = new Set();
    return S.index.filter(q => {
      if (seen.has(q.id)) return false;
      if (q.tier === 'unscorable') return false;                       // intentional exclusion: no usable answer
      if (q.tier === 'self_assessed' && !(c.cards && c.mode !== 'exam')) return false;
      if (q.tier === 'provisional' && c.reliability !== 'provisional') return false;
      if (!inScope(q, leaves)) return false;
      if (c.highYield && q.ses < 2) return false;
      if (c.bookmarkedOnly && !store.isBookmarked(q.id)) return false;
      if (!poolTest(q, c.pool)) return false;
      seen.add(q.id);
      return true;
    });
  }
  function pick(pool, c) {
    const rnd = arr => EMGShuffle.fisherYates(arr, Math.random);
    const n = c.count === 'all' ? pool.length : Math.max(1, Math.min(pool.length, parseInt(c.count, 10) || 20));
    let chosen;
    if (c.mode === 'exam' && c.distribution !== 'pool') {
      const bySub = {};
      pool.forEach(q => { (bySub[q.s] = bySub[q.s] || []).push(q); });
      const subs = Object.keys(bySub);
      let want = {};
      if (c.distribution === 'custom') subs.forEach(s => { want[s] = Math.max(0, parseInt((c.custom || {})[s], 10) || 0); });
      else {
        // equal shares; a subject with too few questions gives its unused share to the others
        subs.forEach(s => { want[s] = 0; });
        let left = n, open = subs.slice();
        while (left > 0 && open.length) {
          const share = Math.max(1, Math.floor(left / open.length));
          open = open.filter(s => {
            if (left <= 0) return true;
            const add = Math.min(share, bySub[s].length - want[s], left);
            want[s] += add; left -= add;
            return want[s] < bySub[s].length;
          });
        }
      }
      chosen = [];
      subs.forEach(s => { chosen = chosen.concat((c.order === 'sequential' ? bySub[s] : rnd(bySub[s])).slice(0, want[s])); });
      if (c.order !== 'sequential') chosen = rnd(chosen);
    } else {
      chosen = (c.order === 'sequential' ? pool : rnd(pool)).slice(0, n);
    }
    if (c.order === 'sequential') chosen.sort((a, b) => a.id.localeCompare(b.id));
    return chosen.map(q => q.id);
  }
  /** Asks before discarding an unfinished session that already holds answers. */
  function guardedStart(c) {
    const ses = S.session;
    if (ses && !ses.finished && Object.keys(ses.items).some(k => ses.items[k].submitted || (ses.items[k].sel || []).length)) {
      modal('<h2>Replace the unfinished session?</h2><p>You have an unfinished session. Answers already submitted in study mode are saved in your history; unsubmitted exam answers will be discarded.</p><div class="row end"><button class="btn quiet" data-act="close">Cancel</button><button class="btn" id="go">Start new session</button></div>');
      document.getElementById('go').onclick = () => { closeModal(); startSession(c); };
    } else startSession(c);
  }
  function startSession(c) {
    const pool = buildPool(c);
    const custom = c.mode === 'exam' && c.distribution === 'custom';
    if (custom && !Object.keys(c.custom || {}).some(s => parseInt(c.custom[s], 10) > 0)) { toast('Custom subject distribution: enter how many questions you want for at least one subject.'); return; }
    const ids = pick(pool, c);
    if (!ids.length) { toast('No question matches this selection. Widen the filters.'); return; }
    const asked = custom ? Object.keys(c.custom).reduce((a, s) => a + (Math.max(0, parseInt(c.custom[s], 10)) || 0), 0) : (c.count === 'all' ? ids.length : parseInt(c.count, 10) || ids.length);
    const shortBy = asked - ids.length;
    const limit = c.mode === 'exam' && parseFloat(c.minutes) > 0 ? Math.round(parseFloat(c.minutes) * 60) : null;
    S.session = {
      id: Date.now().toString(36), mode: c.mode === 'exam' ? 'exam' : 'study',
      feedback: c.mode === 'exam' ? (c.feedback === 'immediate' ? 'immediate' : 'delayed') : 'immediate',
      ids: ids, pos: 0, items: {}, started: new Date().toISOString(), endsAt: limit ? Date.now() + limit * 1000 : null, limitSec: limit,
      scoring: { right: parseFloat(c.ptsRight), wrong: parseFloat(c.ptsWrong), blank: parseFloat(c.ptsBlank) },
      finished: false, poolSize: pool.length, reliability: c.reliability,
      notice: shortBy > 0 ? 'Only ' + ids.length + ' of the ' + asked + ' requested questions match this selection.' : null,
    };
    ['right', 'wrong', 'blank'].forEach(k => { if (isNaN(S.session.scoring[k])) S.session.scoring[k] = k === 'right' ? 1 : 0; });
    saveSession();
    if (location.hash === '#/quiz') route(); else location.hash = '#/quiz';
  }

  // ---------- configuration view ----------
  function configView(mode) {
    const c = Object.assign({ pool: 'all', reliability: 'trusted', count: 20, order: 'random', cards: false, highYield: false, bookmarkedOnly: false, leaves: [],
      minutes: '', feedback: 'delayed', distribution: 'pool', custom: {}, ptsRight: 1, ptsWrong: 0, ptsBlank: 0 }, loadConfig(mode), { mode: mode });
    const exam = mode === 'exam';
    const counts = {};
    S.index.forEach(q => { [q.s, q.t, q.st].forEach(k => { if (k) counts[k] = (counts[k] || 0) + 1; }); });
    const sel = new Set(c.leaves);
    let h = '<h1>' + (exam ? 'Exam simulation' : 'Configure a training session') + '</h1>';
    if (exam) h += '<p class="note info">The official duration, pass mark, negative marking and subject distribution of the real exam were not supplied, so every setting below is customisable and none should be read as official.</p>';
    h += '<form id="cfg"><fieldset><legend>Subjects, topics and subtopics</legend><p class="small muted">Leave everything unticked to include all subjects. Numbers are archived questions.</p>' +
      '<div class="row"><button type="button" class="btn quiet" data-act="tree-all">Select all</button><button type="button" class="btn quiet" data-act="tree-none">Clear</button></div><div class="tree">';
    S.meta.subjects.forEach(s => {
      h += '<details><summary><label><input type="checkbox" data-node="' + s.id + '" data-level="1"> <b>' + esc(s.name) + '</b></label><span class="n">' + (counts[s.id] || 0) + '</span></summary>';
      s.topics.forEach(t => {
        h += '<details class="lvl2"><summary><label><input type="checkbox" data-node="' + t.id + '" data-parent="' + s.id + '" data-level="2"> ' + esc(t.id + ' ' + t.name) + '</label><span class="n">' + (counts[t.id] || 0) + '</span></summary>';
        t.subtopics.forEach(st => {
          if (!counts[st.id] && !st.official) return;
          h += '<label class="block lvl3"><input type="checkbox" data-leaf="' + st.id + '" data-parent="' + t.id + '"' + (sel.has(st.id) ? ' checked' : '') + '> ' + esc(st.name) + '<span class="n">' + (counts[st.id] || 0) + '</span></label>';
        });
        h += '</details>';
      });
      h += '</details>';
    });
    h += '</div></fieldset>';
    const radio = (n, v, label, hint) => '<label class="block"><input type="radio" name="' + n + '" value="' + v + '"' + (String(c[n]) === v ? ' checked' : '') + '> <span>' + label + (hint ? ' <span class="muted small">' + hint + '</span>' : '') + '</span></label>';
    const check = (n, label, hint) => '<label class="block"><input type="checkbox" name="' + n + '"' + (c[n] ? ' checked' : '') + '> <span>' + label + (hint ? ' <span class="muted small">' + hint + '</span>' : '') + '</span></label>';
    h += '<fieldset><legend>Which questions</legend>' +
      radio('pool', 'all', 'All questions') + radio('pool', 'unseen', 'Never attempted') +
      radio('pool', 'ever_incorrect', 'Previously incorrect', '— every question you have ever got wrong') +
      radio('pool', 'current_incorrect', 'Currently unresolved mistakes', '— your latest answer was wrong') +
      radio('pool', 'prev_correct', 'Previously correct') + radio('pool', 'bookmarked', 'Bookmarked') +
      check('highYield', 'Only frequently recurring exam questions', '— asked in two or more dated exam sessions') + '</fieldset>';
    h += '<fieldset><legend>Answer reliability</legend>' +
      radio('reliability', 'trusted', 'Trusted answers only', '— the source mark and two independent AI reviews agree (' + S.meta.totals.trusted + ' questions)') +
      radio('reliability', 'provisional', 'Provisional-answer mode: also include provisional answers', '— AI-proposed, conflicting, lower-confidence or possibly outdated (' + S.meta.totals.provisional + ' more); each is clearly marked') +
      (exam ? '' : check('cards', 'Include questions without options as self-assessed cards', '— recalled questions and oral topics (' + S.meta.totals.self_assessed + '); never counted in your accuracy')) +
      '<p class="small muted">No official answer key exists for this bank and no answer was verified against medical literature.</p></fieldset>';
    h += '<fieldset><legend>Session</legend><div class="row"><label class="field"><span>Number of questions</span><input type="number" name="count" min="1" max="1000" value="' + esc(c.count === 'all' ? '' : c.count) + '" placeholder="all"></label>' +
      '<label class="field"><span>Order</span><select name="order"><option value="random"' + (c.order === 'random' ? ' selected' : '') + '>Random</option><option value="sequential"' + (c.order === 'sequential' ? ' selected' : '') + '>Sequential (bank order)</option></select></label>';
    if (exam) {
      h += '<label class="field"><span>Time limit (minutes, optional)</span><input type="number" name="minutes" min="1" max="600" value="' + esc(c.minutes) + '" placeholder="none"></label>' +
        '<label class="field"><span>Feedback</span><select name="feedback"><option value="delayed"' + (c.feedback !== 'immediate' ? ' selected' : '') + '>Delayed — at the end</option><option value="immediate"' + (c.feedback === 'immediate' ? ' selected' : '') + '>Immediate</option></select></label></div>' +
        '<h3>Subject distribution</h3>' + radio('distribution', 'pool', 'As it falls in the selected pool') + radio('distribution', 'equal', 'Equal number per subject') + radio('distribution', 'custom', 'Custom number per subject:') +
        '<div class="row">' + S.meta.subjects.map(s => '<label class="field"><span>' + esc(s.name) + '</span><input type="number" min="0" max="500" data-custom="' + s.id + '" value="' + esc((c.custom || {})[s.id] || 0) + '"></label>').join('') + '</div>' +
        '<h3>Scoring rules (customisable, not official)</h3><div class="row"><label class="field"><span>Points per correct answer</span><input type="number" step="0.25" name="ptsRight" value="' + esc(c.ptsRight) + '"></label>' +
        '<label class="field"><span>Points per wrong answer</span><input type="number" step="0.25" name="ptsWrong" value="' + esc(c.ptsWrong) + '"></label>' +
        '<label class="field"><span>Points per blank</span><input type="number" step="0.25" name="ptsBlank" value="' + esc(c.ptsBlank) + '"></label></div>';
    } else h += '</div>';
    h += '<p class="small muted">Answer options are shuffled every time a question is shown, except where an option refers to other options by position.</p></fieldset>' +
      '<div class="row between card"><span>Matching questions: <span class="poolcount" id="poolcount">…</span></span><button class="btn" type="submit">' + (exam ? 'Start exam simulation' : 'Start training') + '</button></div></form>';
    $main.innerHTML = h;
    const form = document.getElementById('cfg');
    const read = () => {
      const f = new FormData(form);
      const o = { mode: mode, pool: f.get('pool') || 'all', reliability: f.get('reliability') || 'trusted', count: f.get('count') ? f.get('count') : 'all', order: f.get('order'),
        cards: f.has('cards'), highYield: f.has('highYield'), bookmarkedOnly: false, minutes: f.get('minutes') || '', feedback: f.get('feedback') || 'delayed',
        distribution: f.get('distribution') || 'pool', custom: {}, ptsRight: f.get('ptsRight') || 1, ptsWrong: f.get('ptsWrong') || 0, ptsBlank: f.get('ptsBlank') || 0 };
      o.leaves = Array.from(form.querySelectorAll('[data-leaf]:checked')).map(x => x.dataset.leaf);
      form.querySelectorAll('[data-custom]').forEach(x => { o.custom[x.dataset.custom] = x.value; });
      return o;
    };
    const syncParents = () => {
      form.querySelectorAll('[data-level="2"]').forEach(tp => {
        const ks = form.querySelectorAll('[data-leaf][data-parent="' + tp.dataset.node + '"]');
        const n = Array.from(ks).filter(k => k.checked).length;
        tp.checked = ks.length > 0 && n === ks.length; tp.indeterminate = n > 0 && n < ks.length;
      });
      form.querySelectorAll('[data-level="1"]').forEach(sb => {
        const ks = Array.from(form.querySelectorAll('[data-level="2"][data-parent="' + sb.dataset.node + '"]'));
        const all = ks.every(k => k.checked), some = ks.some(k => k.checked || k.indeterminate);
        sb.checked = ks.length > 0 && all; sb.indeterminate = !all && some;
      });
    };
    const refresh = () => {
      syncParents();
      const cfg = read();
      const pool = buildPool(cfg);
      const bySub = {};
      pool.forEach(q => { bySub[q.s] = (bySub[q.s] || 0) + 1; });
      document.getElementById('poolcount').textContent = pool.length + ' (' + (Object.keys(bySub).sort().map(s => name(s) + ' ' + bySub[s]).join(', ') || 'none') + ')';
    };
    form.addEventListener('change', e => {
      const t = e.target;
      if (t.dataset.level === '2') form.querySelectorAll('[data-leaf][data-parent="' + t.dataset.node + '"]').forEach(k => { k.checked = t.checked; });
      if (t.dataset.level === '1') form.querySelectorAll('[data-level="2"][data-parent="' + t.dataset.node + '"]').forEach(tp => {
        form.querySelectorAll('[data-leaf][data-parent="' + tp.dataset.node + '"]').forEach(k => { k.checked = t.checked; });
      });
      refresh();
    });
    form.addEventListener('input', refresh);
    form.addEventListener('click', e => {
      const a = e.target.dataset.act;
      if (a === 'tree-all' || a === 'tree-none') { form.querySelectorAll('[data-leaf]').forEach(k => { k.checked = a === 'tree-all'; }); refresh(); }
      if (e.target.matches('.tree summary input')) e.stopPropagation();
    });
    form.addEventListener('submit', e => {
      e.preventDefault();
      const cfg = read();
      storage.setItem(CONFIG_KEY + '.' + (mode === 'exam' ? 'exam' : 'study'), JSON.stringify(cfg));
      guardedStart(cfg);
    });
    refresh();
  }

  // ---------- quiz ----------
  async function ensureQuestions(ids) {
    const need = ids.filter(id => !S.qcache[id]);
    for (let i = 0; i < need.length; i += 200) {
      const r = await api('/questions', { ids: need.slice(i, i + 200) });
      r.questions.forEach(q => { S.qcache[q.id] = q; });
      if (r.missing.length) console.warn('Questions missing from the bank:', r.missing);
    }
  }
  function item(qid) {
    const ses = S.session;
    if (!ses.items[qid]) {
      const q = S.qcache[qid];
      ses.items[qid] = { order: EMGShuffle.order(q.options, q.shuffle, q.pinned_last, Math.random).map(o => o.id), sel: [], submitted: false, ok: undefined, flag: false };
      saveSession();
    }
    return ses.items[qid];
  }
  function displayOptions(q, it) {
    const byId = {}; q.options.forEach(o => { byId[o.id] = o; });
    const labels = q.options.map(o => String(o.label || '').toUpperCase());
    const keep = q.shuffle === 'fixed_order' && labels.every(l => l.length > 0 && l.length <= 2) && new Set(labels).size === labels.length;
    return it.order.filter(id => byId[id]).map((id, i) => ({ id: id, text: byId[id].text, letter: keep ? String(byId[id].label).toUpperCase() : String.fromCharCode(65 + i) }));
  }
  async function getReveal(qid, sel) {
    const key = qid + '|' + sel.slice().sort().join(',');
    if (!S.reveal[key]) S.reveal[key] = (await api('/answer', { id: qid, selected: sel })).results[0];
    return S.reveal[key];
  }
  function timerHtml() { return S.session.endsAt && !S.session.finished ? '<span class="timer" id="timer" aria-live="off"></span>' : ''; }
  /** One clock per session, independent of the view: the exam also ends while another page is open. */
  function paintTimer(ses) {
    const left = Math.max(0, Math.round((ses.endsAt - Date.now()) / 1000));
    const el = document.getElementById('timer');
    if (el) { el.textContent = 'Time left ' + Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0'); el.classList.toggle('low', left < 300); }
    return left;
  }
  function ensureTimer() {
    clearInterval(S.timer); S.timer = null;
    const ses = S.session;
    if (!ses || !ses.endsAt || ses.finished) return;
    const tick = () => {
      if (S.session !== ses || ses.finished) { clearInterval(S.timer); S.timer = null; return; }
      if (paintTimer(ses) <= 0) {
        clearInterval(S.timer); S.timer = null;
        finishSession(true).catch(err => {
          modal('<h2>Time is up</h2><p>The exam could not be submitted (' + esc(err.message) + '). Your answers are still saved in this browser.</p><div class="row end"><button class="btn" id="retry">Try again</button></div>');
          document.getElementById('retry').onclick = () => { closeModal(); ensureTimer(); };
        });
      }
    };
    S.timer = setInterval(tick, 1000); tick();
  }
  function timeIsUp(ses) { return !!(ses && ses.endsAt && !ses.finished && Date.now() >= ses.endsAt); }

  async function quizView() {
    const ses = S.session;
    if (!ses) { location.hash = '#/train'; return; }
    await ensureQuestions(ses.ids);
    const known = ses.ids.filter(id => S.qcache[id]);
    if (known.length !== ses.ids.length) { ses.ids = known; saveSession(); }
    if (!ses.ids.length) { S.session = null; saveSession(); location.hash = '#/train'; toast('The saved session refers to questions that are no longer in the bank, so it was closed.'); return; }
    if (ses.pos >= ses.ids.length) ses.pos = Math.max(0, ses.ids.length - 1);
    const qid = ses.ids[ses.pos], q = S.qcache[qid], it = item(qid);
    const delayed = ses.feedback === 'delayed' && !ses.finished;
    const self = q.tier === 'self_assessed' || q.options.length < 2;
    const done = it.submitted || ses.finished;
    const focusKey = (() => { const a = document.activeElement; if (!a || !$main.contains(a) || !a.dataset || !a.dataset.act) return null; return '[data-act="' + a.dataset.act + '"]' + (a.dataset.o ? '[data-o="' + a.dataset.o + '"]' : '') + (a.dataset.i ? '[data-i="' + a.dataset.i + '"]' : ''); })();
    const renderedFor = S.lastShown; S.lastShown = qid;
    let h = (ses.notice && !ses.finished ? '<p class="note info">' + esc(ses.notice) + '</p>' : '') + '<div class="q-head"><div><b id="qtitle" tabindex="-1">Question ' + (ses.pos + 1) + ' of ' + ses.ids.length + '</b> <span class="muted small">· ' + (ses.mode === 'exam' ? 'exam simulation' : 'study mode') + ' · ' + esc(q.id) + '</span></div>' +
      '<div class="row">' + timerHtml() + '<button class="btn quiet' + (store.isBookmarked(qid) ? ' on' : '') + '" data-act="bookmark" data-q="' + qid + '" aria-pressed="' + store.isBookmarked(qid) + '">' + (store.isBookmarked(qid) ? '★ Bookmarked' : '☆ Bookmark') + '</button>' +
      '<button class="btn quiet" data-act="report" data-q="' + qid + '">Report</button></div></div>' +
      '<div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="' + ses.ids.length + '" aria-valuenow="' + (ses.pos + 1) + '"><i style="width:' + ((ses.pos + 1) / ses.ids.length * 100) + '%"></i></div>';
    h += '<div class="card"><div class="tags"><span class="tag crumb">' + esc(crumbs(q)) + '</span>' + tierTag(q.tier) +
      (q.exam_sessions.length >= 2 ? '<span class="tag hy">Asked in ' + q.exam_sessions.length + ' exam sessions</span>' : '') +
      (q.multiple ? '<span class="tag">Select all that apply</span>' : '') + (q.negative_stem ? '<span class="tag">Negative stem</span>' : '') + '</div>';
    q.pre_answer_warnings.forEach(w => { h += '<p class="note">' + esc(w) + '</p>'; });
    h += '<p class="stem">' + esc(q.stem) + '</p>';
    (q.media || []).forEach(m => { h += '<img class="srcimg" src="/' + esc(m) + '" alt="Figure for this question">'; });
    let rev = null;
    if (done && !(delayed)) rev = await getReveal(qid, it.submitted ? it.sel : []);
    if (!self) {
      h += '<ul class="opts">' + displayOptions(q, it).map(o => {
        let cls = 'opt' + (q.multiple ? ' multi' : '') + (it.sel.indexOf(o.id) !== -1 ? ' sel' : ''), mark = '';
        if (rev) {
          const right = rev.correct_option_ids.indexOf(o.id) !== -1, chosen = it.sel.indexOf(o.id) !== -1;
          if (right) { cls += ' correct'; mark = chosen ? 'Correct — your answer' : 'Correct answer'; }
          else if (chosen) { cls += ' wrong'; mark = rev.scorable ? 'Your answer' : 'Your answer (not scored)'; }
        }
        return '<li><button type="button" class="' + cls + '" data-act="select" data-o="' + o.id + '"' + (done && !delayed ? ' disabled' : '') + ' aria-pressed="' + (it.sel.indexOf(o.id) !== -1) + '"><span class="letter">' + esc(o.letter) + '</span><span>' + esc(o.text) + '</span>' + (mark ? '<span class="mark">' + mark + '</span>' : '') + '</button></li>';
      }).join('') + '</ul>';
      if (q.shuffle === 'fixed_order') h += '<p class="small muted">Options are shown in their original order because one of them refers to other options by position.</p>';
    } else if (!rev) h += '<p class="muted">This question was recalled without answer options. Think of your answer, then reveal the model answer and rate yourself. It does not count towards your scored accuracy.</p>';
    if (rev) h += feedbackHtml(q, it, rev, self);
    h += '</div><div class="row between">';
    h += '<div class="row">' + (ses.pos > 0 ? '<button class="btn quiet" data-act="prev">← Previous</button>' : '') +
      (delayed ? '<button class="btn quiet' + (it.flag ? ' on' : '') + '" data-act="flag">' + (it.flag ? '⚑ Flagged' : '⚐ Flag for review') + '</button>' : '') + '</div><div class="row">';
    const last = ses.pos === ses.ids.length - 1;
    if (ses.finished) h += (last ? '' : '<button class="btn" data-act="next">Next →</button>') + '<a class="btn ghost" href="#/results">Back to results</a>';
    else if (delayed) h += (last ? '' : '<button class="btn" data-act="next">Next →</button>') + '<button class="btn ' + (last ? '' : 'ghost') + '" data-act="finish">Finish exam</button>';
    else if (!it.submitted) h += (self ? '<button class="btn" data-act="reveal">Show answer</button>' : '<button class="btn" data-act="submit"' + (it.sel.length ? '' : ' disabled') + '>Submit answer</button>') +
      '<button class="btn quiet" data-act="' + (last ? 'finish' : 'next') + '">' + (last ? 'Skip and finish' : 'Skip') + '</button>';
    else h += last ? '<button class="btn" data-act="finish">Finish session</button>' : '<button class="btn" data-act="next">Next question →</button>';
    h += '</div></div>';
    h += '<div class="navgrid" role="group" aria-label="Question navigator">' + ses.ids.map((id, i) => {
      const x = ses.items[id] || {};
      let c = i === ses.pos ? 'cur ' : '', state = 'not answered', glyph = '';
      if (ses.finished || (!delayed && x.submitted)) {
        if (x.ok === true) { c += 'ok'; state = 'correct'; glyph = ' ✓'; }
        else if (x.ok === false) { c += 'bad'; state = 'incorrect'; glyph = ' ✗'; }
        else if (x.submitted && ((x.sel && x.sel.length) || x.revealed)) { c += 'done'; state = 'seen, not scored'; glyph = ' •'; }
      } else if (x.sel && x.sel.length) { c += 'done'; state = 'answered'; glyph = ' •'; }
      if (x.flag && !ses.finished) { c += ' flag'; state += ', flagged'; glyph += ' ⚑'; }
      return '<button class="' + c + '" data-act="goto" data-i="' + i + '" aria-label="Question ' + (i + 1) + ', ' + state + '"' + (i === ses.pos ? ' aria-current="true"' : '') + '>' + (i + 1) + glyph + '</button>';
    }).join('') + '</div>';
    $main.innerHTML = h;
    if (ses.endsAt && !ses.finished) paintTimer(ses);
    // keep keyboard users where they were: the verdict after answering, the same control after a re-render,
    // the question title after moving to another question
    const v = $main.querySelector('.verdict');
    const same = focusKey && renderedFor === qid ? $main.querySelector(focusKey) : null;
    if (v && renderedFor === qid && focusKey && /submit|reveal/.test(focusKey)) v.focus();
    else if (same && !same.disabled) same.focus({ preventScroll: true });
    else if (renderedFor && renderedFor !== qid) { const t = document.getElementById('qtitle'); if (t) t.focus({ preventScroll: true }); }
  }

  function feedbackHtml(q, it, rev, self) {
    let h = '';
    if (self) {
      h += '<div class="verdict na" tabindex="-1">Model answer</div><p class="explain">' + esc(rev.model_answer_text || 'No model answer is available for this item.') + '</p>';
      if ((rev.recalled_items || []).length) h += '<p class="small"><b>Answer listed in the source documents:</b></p><ul>' + rev.recalled_items.map(x => '<li>' + esc(x) + '</li>').join('') + '</ul>';
      else if (rev.source_summary.source_answer_texts.length) h += '<p class="small"><b>Answer recalled in the sources:</b> ' + esc(rev.source_summary.source_answer_texts.join(' · ')) + '</p>';
      if (it.pendingSelf) h += '<div class="row"><span>How did you do?</span><button class="btn" data-act="selfrate" data-ok="1">I knew it</button><button class="btn ghost" data-act="selfrate" data-ok="0">I did not know it</button></div>';
      else if (it.ok === true || it.ok === false) h += '<p class="small muted">Self-rating recorded: ' + (it.ok ? 'knew it' : 'did not know it') + '.</p>';
    } else if (!rev.scorable) h += '<div class="verdict na" tabindex="-1">Not scored — no reliable answer is established for this question. It is not counted as a mistake.</div>';
    else if (!it.sel.length || !it.submitted) h += '<div class="verdict na" tabindex="-1">Not answered.</div>';
    else h += rev.correct ? '<div class="verdict ok" tabindex="-1">✓ Correct' + (rev.scoring_tier === 'provisional' ? ' (against a provisional answer)' : '') + '</div>' : '<div class="verdict bad" tabindex="-1">✗ Incorrect' + (rev.scoring_tier === 'provisional' ? ' (against a provisional answer)' : '') + '</div>';
    rev.warnings.forEach(w => { h += '<p class="note">' + esc(w) + '</p>'; });
    const letterOf = {}; if (!self) displayOptions(q, it).forEach(o => { letterOf[o.id] = o.letter; });
    const letters = ids => ids.map(i => letterOf[i] || i).join(', ');
    const sm = rev.source_summary;
    if (!self && (sm.source_marked_option_ids.length || sm.sources_conflict)) {
      const diff = sm.source_marked_option_ids.join() !== rev.medically_supported_option_ids.join();
      h += '<p class="small"><b>Marked in the source documents:</b> ' + (sm.sources_conflict ? 'sources disagree — ' + sm.conflicting_sets.map(c => letters(c.option_ids) + ' (' + c.source_families.length + ' source group' + (c.source_families.length > 1 ? 's' : '') + ')').join(' vs ')
        : letters(sm.source_marked_option_ids) + ' (' + sm.independent_source_families_agreeing + ' independent source group' + (sm.independent_source_families_agreeing > 1 ? 's' : '') + ')') +
        (rev.medically_supported_option_ids.length ? ' · <b>Supported by the medical review:</b> ' + letters(rev.medically_supported_option_ids) + (diff && !sm.sources_conflict ? ' — differs from the source mark' : '') : '') + '</p>';
    }
    if (rev.explanation && !(self && !rev.explanation)) h += '<h3>Explanation <span class="muted small">(' + (rev.explanation_provenance === 'ai_generated_incorporating_source_explanation' ? 'AI-generated, incorporating a source explanation' : 'AI-generated, not verified against references') + ')</span></h3><p class="explain">' + esc(rev.explanation) + '</p>';
    rev.review_notes.forEach(n => { h += '<p class="note info">' + esc(n) + '</p>'; });
    if (rev.source_explanations.length) h += '<details class="more"><summary>Explanation written in the source documents</summary>' + rev.source_explanations.map(x => '<p class="explain">' + esc(x.text) + '</p>').join('') + '</details>';
    if (rev.source_annotations.length) h += '<details class="more"><summary>Student annotations in the sources (' + rev.source_annotations.length + ')</summary><ul>' + Array.from(new Set(rev.source_annotations.map(x => x.text))).map(x => '<li>' + esc(x) + '</li>').join('') + '</ul></details>';
    h += sourceHtml(rev);
    return h;
  }
  function sourceHtml(rev) {
    return '<details class="more"><summary>Source information (' + rev.occurrences.length + ' occurrence' + (rev.occurrences.length > 1 ? 's' : '') + ')</summary><div class="tablewrap"><table><thead><tr><th>Occurrence</th><th>Document</th><th>Session</th><th>Location</th><th>No.</th><th>Scan</th></tr></thead><tbody>' +
      rev.occurrences.map(o => '<tr><td>' + esc(o.occurrence_id) + '</td><td>' + esc(o.source_id + ' — ' + o.filename) + '</td><td>' + esc(o.exam_session || '—') + '</td><td>' + esc(o.location || '') + '</td><td>' + esc(o.original_number || '—') + '</td><td>' +
        (o.media.length ? o.media.map(m => '<button class="link" data-act="showimg" data-src="/' + esc(m) + '">view</button>').join(' ') : '—') + '</td></tr>').join('') + '</tbody></table></div>' +
      (rev.original_question_text ? '<p class="small muted">Original wording: “' + esc(rev.original_question_text) + '”</p>' : '') + '<div data-imgslot></div></details>';
  }

  async function submitCurrent() {
    const ses = S.session, qid = ses.ids[ses.pos], it = item(qid);
    if (it.submitted || !it.sel.length || pending.has(qid)) return;
    if (timeIsUp(ses)) { await finishSession(true); return; }
    const sel = it.sel.slice();
    pending.add(qid);
    const btn = $main.querySelector('[data-act=submit]'); if (btn) btn.setAttribute('aria-busy', 'true');
    let rev;
    try { rev = await getReveal(qid, sel); } finally { pending.delete(qid); if (btn) btn.removeAttribute('aria-busy'); }
    if (S.session !== ses || it.submitted || ses.finished) return;
    it.sel = sel; it.submitted = true; it.ok = rev.scorable ? rev.correct : null;
    store.record(qid, { sel: sel, ok: it.ok, mode: ses.mode });
    saveSession(); if (location.hash === '#/quiz' && ses.ids[ses.pos] === qid) quizView();
  }
  const pending = new Set();
  let finishing = null;
  /** Re-entrant safe: concurrent calls (double click, timer + click) share one run. */
  function finishSession(timeUp) {
    if (!finishing) finishing = doFinish(timeUp).finally(() => { finishing = null; });
    return finishing;
  }
  async function doFinish(timeUp) {
    const ses = S.session;
    if (!ses || ses.finished) return;
    if (ses.feedback === 'delayed') {
      await ensureQuestions(ses.ids);
      const answers = ses.ids.map(id => ({ id: id, selected: (ses.items[id] || {}).sel || [] }));
      let res = [];
      for (let i = 0; i < answers.length; i += 200) res = res.concat((await api('/answer', { answers: answers.slice(i, i + 200) })).results);
      if (res.length !== answers.length || res.some(r => r.error)) throw new Error('The server did not score every answer; nothing was recorded. Please try again.');
      if (S.session !== ses || ses.finished) return;
      const now = new Date().toISOString();
      res.forEach(r => {
        const it = ses.items[r.id] = ses.items[r.id] || { order: S.qcache[r.id].options.map(o => o.id), sel: [], flag: false };
        S.reveal[r.id + '|' + it.sel.slice().sort().join(',')] = r;
        it.submitted = true;
        if (it.sel.length) { it.ok = r.scorable ? r.correct : null; store.record(r.id, { sel: it.sel.slice(), ok: it.ok, mode: ses.mode, t: now }); }
        else it.ok = undefined;                           // blank: not recorded as an attempt
      });
    }
    else Object.keys(ses.items).forEach(k => { const x = ses.items[k]; if (!x.submitted) x.sel = []; });   // selected but never submitted = not answered
    ses.finished = true; ses.ended = new Date().toISOString(); ses.timeUp = !!timeUp;
    clearInterval(S.timer); S.timer = null;
    saveSession(); location.hash = '#/results';
    if (location.hash === '#/results') route();
  }

  function resultsView() {
    const ses = S.session;
    if (!ses || !ses.finished) { location.hash = ses ? '#/quiz' : '#/train'; return; }
    let right = 0, wrong = 0, blank = 0, unscored = 0, selfN = 0;
    const bySub = {};
    ses.ids.forEach(id => {
      const it = ses.items[id] || {}, q = S.byId[id] || {};
      const b = bySub[q.s] = bySub[q.s] || { right: 0, wrong: 0, other: 0 };
      if (q.tier === 'self_assessed') { selfN++; b.other++; }
      else if (it.ok === true) { right++; b.right++; } else if (it.ok === false) { wrong++; b.wrong++; }
      else if (it.submitted && it.sel && it.sel.length) { unscored++; b.other++; } else { blank++; b.other++; }
    });
    const sc = ses.scoring, pts = right * sc.right + wrong * sc.wrong + blank * sc.blank, max = (right + wrong + blank) * sc.right;
    let h = '<h1>' + (ses.mode === 'exam' ? 'Exam simulation results' : 'Session results') + '</h1>' + (ses.timeUp ? '<p class="note">Time was up: the exam was submitted automatically.</p>' : '');
    h += '<div class="grid kpis">' + kpi(right, 'correct') + kpi(wrong, 'incorrect') + kpi(blank, 'not answered') + kpi(pct(right + wrong ? right / (right + wrong) : null), 'accuracy on answered') +
      (ses.mode === 'exam' ? kpi(pts.toFixed(2).replace(/\.00$/, '') + ' / ' + max, 'score with your custom rules') : '') + (unscored ? kpi(unscored, 'not scored (no reliable answer)') : '') + (selfN ? kpi(selfN, 'self-assessed cards') : '') + '</div>';
    if (ses.mode === 'exam') h += '<p class="small muted">Scoring rules used: +' + sc.right + ' correct, ' + sc.wrong + ' wrong, ' + sc.blank + ' blank. These are your own settings, not the official exam rules.' + (ses.reliability === 'provisional' ? ' Provisional answers were included.' : '') + '</p>';
    h += '<div class="card tablewrap"><table><thead><tr><th>Subject</th><th class="num">Correct</th><th class="num">Incorrect</th><th class="num">Other</th></tr></thead><tbody>' +
      Object.keys(bySub).sort().map(s => '<tr><td>' + esc(name(s)) + '</td><td class="num">' + bySub[s].right + '</td><td class="num">' + bySub[s].wrong + '</td><td class="num">' + bySub[s].other + '</td></tr>').join('') + '</tbody></table></div>';
    h += '<h2>Review the questions</h2><div class="navgrid">' + ses.ids.map((id, i) => {
      const x = ses.items[id] || {};
      return '<button class="' + (x.ok === true ? 'ok' : x.ok === false ? 'bad' : '') + '" data-act="goto" data-i="' + i + '" aria-label="Review question ' + (i + 1) + ', ' + (x.ok === true ? 'correct' : x.ok === false ? 'incorrect' : 'not scored or not answered') + '">' + (i + 1) + (x.ok === true ? ' ✓' : x.ok === false ? ' ✗' : '') + '</button>';
    }).join('') + '</div><div class="row"><a class="btn" href="#/' + (ses.mode === 'exam' ? 'exam' : 'train') + '">New session</a>' +
      (wrong ? '<button class="btn ghost" data-act="quick" data-pool="current_incorrect">Retrain current mistakes</button>' : '') + '<a class="btn quiet" href="#/">Dashboard</a></div>';
    $main.innerHTML = h;
  }

  // ---------- browser ----------
  const B = { q: '', tag: '', source: '', tier: '', status: '', completeness: '', type: '', min_sessions: '', mine: '', variants: false, page: 1 };
  async function browseView() {
    const opt = (v, label, cur) => '<option value="' + esc(v) + '"' + (String(cur) === String(v) ? ' selected' : '') + '>' + esc(label) + '</option>';
    let tagOpts = opt('', 'All subjects and topics', B.tag);
    S.meta.subjects.forEach(s => { tagOpts += opt(s.id, s.name, B.tag); s.topics.forEach(t => { tagOpts += opt(t.id, '  ' + t.id + ' ' + t.name, B.tag); t.subtopics.forEach(st => { tagOpts += opt(st.id, '      ' + st.name, B.tag); }); }); });
    let h = '<h1>Question bank</h1><p class="muted">' + S.meta.totals.archived + ' archived questions — every record is listed here, including incomplete and unverified ones. ' + (S.meta.totals.trusted + S.meta.totals.provisional) + ' are currently eligible for scored training.</p>' +
      '<form id="bf" class="card"><div class="filters"><label class="field"><span>Keywords or question ID</span><input type="search" name="q" value="' + esc(B.q) + '"></label>' +
      '<label class="field"><span>Subject / topic / subtopic</span><select name="tag">' + tagOpts + '</select></label>' +
      '<label class="field"><span>Source document</span><select name="source">' + opt('', 'All sources', B.source) + S.meta.sources.map(s => opt(s.id, s.id + ' ' + s.filename.slice(0, 38), B.source)).join('') + '</select></label>' +
      '<label class="field"><span>Answer reliability</span><select name="tier">' + opt('', 'Any', B.tier) + Object.keys(TIER).map(k => opt(k, TIER[k], B.tier)).join('') + '</select></label>' +
      '<label class="field"><span>Answer status</span><select name="status">' + opt('', 'Any', B.status) + Object.keys(STATUS).map(k => opt(k, STATUS[k], B.status)).join('') + '</select></label>' +
      '<label class="field"><span>Completeness</span><select name="completeness">' + opt('', 'Any', B.completeness) + ['complete', 'incomplete', 'partially_illegible', 'no_options', 'topic_prompt_only'].map(k => opt(k, k.replace(/_/g, ' '), B.completeness)).join('') + '</select></label>' +
      '<label class="field"><span>Recurrence</span><select name="min_sessions">' + opt('', 'Any', B.min_sessions) + opt(1, 'In a dated exam session', B.min_sessions) + opt(2, 'In 2+ exam sessions', B.min_sessions) + opt(3, 'In 3+ exam sessions', B.min_sessions) + '</select></label>' +
      '<label class="field"><span>My progress</span><select name="mine">' + opt('', 'Any', B.mine) + opt('bookmarked', 'Bookmarked', B.mine) + opt('current_incorrect', 'Currently incorrect', B.mine) + opt('ever_incorrect', 'Ever incorrect', B.mine) + opt('unseen', 'Never attempted', B.mine) + '</select></label></div>' +
      '<div class="row between" style="margin-top:.7rem"><label><input type="checkbox" name="variants"' + (B.variants ? ' checked' : '') + '> Only questions with variants / potential duplicates</label><button class="btn" type="submit">Search</button></div></form><div id="blist"><p class="loading">Searching…</p></div>';
    $main.innerHTML = h;
    const form = document.getElementById('bf');
    form.addEventListener('submit', e => { e.preventDefault(); const f = new FormData(form); ['q', 'tag', 'source', 'tier', 'status', 'completeness', 'min_sessions', 'mine'].forEach(k => { B[k] = f.get(k) || ''; }); B.variants = f.has('variants'); B.page = 1; runBrowse(); });
    form.addEventListener('change', e => { if (e.target.name !== 'q') form.requestSubmit(); });
    await runBrowse();
  }
  async function runBrowse() {
    const body = { q: B.q, source: B.source, tier: B.tier, status: B.status, completeness: B.completeness, min_sessions: B.min_sessions, variants: B.variants, page: B.page, per_page: 25 };
    if (B.tag) body.tags = [B.tag];
    if (B.mine) body.ids = S.index.filter(q => B.mine === 'bookmarked' ? store.isBookmarked(q.id) : poolTest(q, B.mine)).map(q => q.id);
    Object.keys(body).forEach(k => { if (body[k] === '' || body[k] === false) delete body[k]; });
    const box0 = document.getElementById('blist'); if (box0) { box0.setAttribute('aria-live', 'polite'); box0.innerHTML = '<p class="loading">Searching…</p>'; }
    let r;
    try { r = await api('/browse', body); } catch (e) { const b = document.getElementById('blist'); if (b) b.innerHTML = '<p class="error">The search failed (' + esc(e.message) + '). Check that the server is running and try again.</p>'; return; }
    const box = document.getElementById('blist'); if (!box) return;
    const pages = Math.max(1, Math.ceil(r.total / r.per_page));
    let h = '<p><b>' + r.total + '</b> question' + (r.total === 1 ? '' : 's') + ' found' + (r.total ? ' · page ' + r.page + ' of ' + pages : '') + '</p><ul class="qlist">';
    r.questions.forEach(q => {
      const s = store.of(q.id);
      h += '<li><a class="qtitle" href="#/q/' + q.id + '">' + esc(q.stem.length > 220 ? q.stem.slice(0, 220) + '…' : q.stem) + '</a><div class="tags" style="margin-top:.3rem"><span class="tag">' + esc(q.id) + '</span><span class="tag">' +
        esc([q.subject_id, q.topic_id].filter(Boolean).map(name).join(' › ')) + '</span>' + tierTag(q.scoring_tier) + (q.exam_sessions >= 2 ? '<span class="tag hy">' + q.exam_sessions + ' sessions</span>' : '') +
        '<span class="tag">' + q.occurrence_count + ' occurrence' + (q.occurrence_count > 1 ? 's' : '') + '</span>' + (q.variant_group ? '<span class="tag">' + esc(q.variant_group) + '</span>' : '') +
        (q.completeness !== 'complete' ? '<span class="tag">' + esc(q.completeness.replace(/_/g, ' ')) + '</span>' : '') + (store.isBookmarked(q.id) ? '<span class="tag">★</span>' : '') +
        (s.attempts ? '<span class="tag ' + (s.last ? 'trusted' : 'bad') + '">' + s.correct + '/' + s.attempts + ' correct</span>' : '') + '</div></li>';
    });
    h += '</ul><div class="row">' + (r.page > 1 ? '<button class="btn quiet" data-act="bpage" data-p="' + (r.page - 1) + '">← Previous</button>' : '') + (r.page < pages ? '<button class="btn quiet" data-act="bpage" data-p="' + (r.page + 1) + '">Next →</button>' : '') + '</div>';
    box.innerHTML = h;
  }
  async function detailView(id) {
    const d = await api('/question/' + encodeURIComponent(id));
    const q = d.question, s = store.of(id);
    let h = '<p><a href="#/browse">← Question bank</a></p><div class="q-head"><h1 style="margin:0">' + esc(q.id) + '</h1><div class="row"><button class="btn quiet' + (store.isBookmarked(id) ? ' on' : '') + '" data-act="bookmark" data-q="' + id + '">' + (store.isBookmarked(id) ? '★ Bookmarked' : '☆ Bookmark') + '</button><button class="btn quiet" data-act="report" data-q="' + id + '">Report</button></div></div>';
    h += '<div class="card"><div class="tags"><span class="tag crumb">' + esc(crumbs(q)) + '</span><span class="tag">' + esc(TYPE[q.type] || q.type) + '</span>' + tierTag(q.tier) + '<span class="tag">' + esc(STATUS[q.status] || q.status) + '</span>' +
      (q.exam_sessions.length ? '<span class="tag hy">Exam sessions: ' + esc(q.exam_sessions.join(', ')) + '</span>' : '') + '<span class="tag">' + q.occurrences + ' source occurrence' + (q.occurrences > 1 ? 's' : '') + '</span><span class="tag">' + esc(q.completeness.replace(/_/g, ' ')) + '</span></div>';
    q.pre_answer_warnings.forEach(w => { h += '<p class="note">' + esc(w) + '</p>'; });
    h += '<p class="stem">' + esc(q.stem) + '</p>';
    if (q.options.length) h += '<ul class="opts" id="dopts">' + q.options.map((o, i) => '<li><div class="opt" data-o="' + o.id + '"><span class="letter">' + esc((o.label || String.fromCharCode(65 + i)).toString().toUpperCase().slice(0, 2)) + '</span><span>' + esc(o.text) + '</span></div></li>').join('') + '</ul><p class="small muted">Shown in the original order of the source. Shuffle rule in training: ' + esc(q.shuffle.replace(/_/g, ' ')) + '.</p>';
    h += '<div id="dreveal"><button class="btn" data-act="dreveal">Show answer and explanation</button></div></div>';
    h += '<div class="card"><h3>Classification</h3><p>' + esc(crumbs(q)) + ' <span class="muted small">(confidence: ' + esc(d.classification.confidence) + ')</span></p>' +
      (d.classification.secondary_subjects.concat(d.classification.secondary_tags).length ? '<p class="small">Also tagged: ' + esc(d.classification.secondary_subjects.concat(d.classification.secondary_tags).map(x => x + ' ' + name(x)).join(' · ')) + '</p>' : '') +
      (d.classification.rationale ? '<p class="small muted">' + esc(d.classification.rationale) + '</p>' : '') + '</div>';
    if (d.variants.length) h += '<div class="card"><h3>Variants and potential duplicates (' + esc(d.variant_group) + ')</h3><ul>' + d.variants.map(v => '<li><a href="#/q/' + v.id + '">' + esc(v.id) + '</a> — ' + esc(v.stem.slice(0, 160)) + '</li>').join('') + '</ul></div>';
    h += '<div class="card"><h3>Your history</h3>' + (s.seen ? '<p>' + s.attempts + ' scored attempt' + (s.attempts === 1 ? '' : 's') + ': ' + s.correct + ' correct, ' + s.incorrect + ' incorrect' + (s.selfAttempts ? ' · ' + s.selfAttempts + ' self-assessed' : '') + (s.unscored ? ' · ' + s.unscored + ' not scored' : '') + '. Last attempt ' + esc(fmtDate(s.lastAt)) + '.' +
      (s.currentlyIncorrect ? ' <b>Currently in your review queue.</b>' : s.mistakeCorrected ? ' Previous mistake corrected.' : '') + '</p>' : '<p class="muted">Not attempted yet.</p>') + '</div>';
    $main.innerHTML = h;
    const show = async () => {
      const rev = (await api('/question/' + encodeURIComponent(id) + '?reveal=1')).reveal;
      rev.correct_option_ids.forEach(o => { const el = $main.querySelector('#dopts [data-o="' + o + '"]'); if (el) { el.classList.add('correct'); el.insertAdjacentHTML('beforeend', '<span class="mark">Answer used for training</span>'); } });
      const self = q.options.length < 2;
      const fake = { sel: [], submitted: true, ok: null, order: q.options.map(o => o.id) };
      const origShuffle = q.shuffle; q.shuffle = 'fixed_order';
      let fh = feedbackHtml(q, fake, Object.assign({}, rev, { scorable: true, correct: null }), self).replace(/<div class="verdict[^>]*>.*?<\/div>/, self ? '<div class="verdict na">Model answer</div>' : '');
      q.shuffle = origShuffle;
      if (!self && !rev.correct_option_ids.length) fh = '<p class="note">No usable answer is established for this question.</p>' + fh;
      document.getElementById('dreveal').innerHTML = fh + '<p class="small muted">Quality flags: ' + esc(rev.quality_flags.join(', ') || 'none') + '</p>';
      const v = $main.querySelector('#dreveal .verdict'); if (v) { v.tabIndex = -1; v.focus(); }
    };
    $main.querySelector('[data-act=dreveal]').onclick = () => {
      const ses = S.session;
      if (ses && !ses.finished && ses.mode === 'exam' && ses.ids.indexOf(id) !== -1) {
        modal('<h2>This question is in your running exam</h2><p>Showing the answer now defeats the simulation.</p><div class="row end"><button class="btn quiet" data-act="close">Keep it hidden</button><button class="btn" id="showit">Show the answer anyway</button></div>');
        document.getElementById('showit').onclick = () => { closeModal(); show().catch(e => toast(e.message)); };
      } else show().catch(e => toast(e.message));
    };
  }

  // ---------- data / about ----------
  function dataView() {
    const n = Object.keys(store.data.attempts).reduce((a, k) => a + store.data.attempts[k].length, 0);
    const st = S.meta.statistics || {};
    let h = '<h1>Progress &amp; data</h1><div class="card"><h2 style="margin-top:0">Your progress</h2><p>' + n + ' recorded attempts on ' + Object.keys(store.data.attempts).length + ' questions · ' + Object.keys(store.data.bookmarks).length + ' bookmarks · ' + store.data.reports.length + ' reported questions.</p>' +
      '<p class="small muted">Your history is stored only in this browser on this device. It is not synchronised and is lost if you clear the browser data — export a backup regularly, and import it on another device to continue there. No personal information is collected.</p>' +
      '<div class="row"><button class="btn" data-act="export">Export progress (JSON)</button><button class="btn ghost" type="button" data-act="import">Import progress…</button><input type="file" id="impfile" accept="application/json,.json" hidden>' +
      '<button class="btn quiet" data-act="export-reports"' + (store.data.reports.length ? '' : ' disabled') + '>Export reported questions (CSV)</button><button class="btn danger" data-act="reset">Erase all progress</button></div></div>';
    h += '<div class="card"><h2 style="margin-top:0">About this question bank</h2><p>Version ' + esc(S.meta.bank_version) + ', generated ' + esc(S.meta.bank_generated) + '.</p><ul>' +
      '<li><b>' + st.total_source_occurrences + '</b> question occurrences were extracted from <b>' + S.meta.sources.length + '</b> source documents and consolidated into <b>' + st.total_canonical_questions + '</b> canonical questions (' + st.variant_groups + ' variant groups kept as separate questions).</li>' +
      '<li><b>' + S.meta.totals.trusted + '</b> trusted answers, <b>' + S.meta.totals.provisional + '</b> provisional answers, <b>' + S.meta.totals.self_assessed + '</b> questions without options (self-assessed), <b>' + S.meta.totals.unscorable + '</b> MCQs without a usable answer (browse only).</li>' +
      (S.meta.notes || []).map(x => '<li>' + esc(x) + '</li>').join('') + '</ul>';
    if (S.meta.import_issues.length) h += '<p class="note">' + S.meta.import_issues.length + ' record problem(s) were reported when the bank was loaded:</p><ul>' + S.meta.import_issues.map(i => '<li>' + esc(i.record + ': ' + i.problem) + '</li>').join('') + '</ul>';
    else h += '<p class="small muted">Integrity: the application database holds exactly the questions and occurrences of the bank files; no invalid record was reported at import.</p>';
    h += '<h3>Source documents</h3><div class="tablewrap"><table><thead><tr><th>ID</th><th>Document</th><th>Exam session</th><th class="num">Occurrences</th><th>Answers in the document</th></tr></thead><tbody>' +
      S.meta.sources.map(s => '<tr><td>' + esc(s.id) + '</td><td>' + esc(s.filename) + '<br><span class="small muted">' + esc(s.description || '') + '</span></td><td>' + esc(s.exam_session || 'compilation') + '</td><td class="num">' + s.occurrences + '</td><td class="small">' + esc(s.answer_keys_present || '') + '</td></tr>').join('') + '</tbody></table></div></div>';
    $main.innerHTML = h;
    document.getElementById('impfile').addEventListener('change', e => {
      const file = e.target.files[0]; if (!file) return;
      e.target.value = '';                                  // allow choosing the same file again
      const rd = new FileReader();
      rd.onload = () => {
        let info;
        try { info = EMGProgress.validate(JSON.parse(rd.result)); } catch (err) { toast('Import failed: ' + err.message); return; }
        const cnt = Object.keys(info.data.attempts).reduce((a, k) => a + info.data.attempts[k].length, 0);
        const unknown = Object.keys(info.data.attempts).filter(k => !S.byId[k]).length;
        modal('<h2>Import progress</h2><p>The file contains ' + cnt + ' attempts on ' + Object.keys(info.data.attempts).length + ' questions and ' + Object.keys(info.data.bookmarks).length + ' bookmarks.' + (info.skipped ? ' ' + info.skipped + ' invalid entries will be skipped.' : '') + (unknown ? ' ' + unknown + ' questions are not in the current bank version; their history is kept but not shown.' : '') + '</p>' +
          '<div class="row end"><button class="btn quiet" data-act="close">Cancel</button><button class="btn ghost" id="imp-merge">Merge with current progress</button><button class="btn danger" id="imp-replace">Replace current progress</button></div>');
        const run = mode => { const r = store.importJSON(rd.result, mode); closeModal(); toast('Import complete: ' + r.attemptsAdded + ' attempts ' + (mode === 'merge' ? 'added' : 'loaded') + '.'); dataView(); };
        document.getElementById('imp-merge').onclick = () => run('merge');
        document.getElementById('imp-replace').onclick = () => run('replace');
      };
      rd.readAsText(file);
    });
  }

  // ---------- global actions ----------
  document.addEventListener('click', async e => {
    const el = e.target.closest('[data-act]'); if (!el) { if (e.target === $modal) closeModal(); return; }
    const act = el.dataset.act, ses = S.session;
    try {
      switch (act) {
        case 'close': closeModal(); break;
        case 'toggle': $main.querySelectorAll('tr.' + el.dataset.target).forEach(r => { r.hidden = !r.hidden; }); break;
        case 'skip': e.preventDefault(); $main.focus(); break;
        case 'import': document.getElementById('impfile').click(); break;
        case 'quick': {
          // mistakes are reviewed whatever their answer reliability (the counter on the button includes both tiers)
          const mistakes = el.dataset.pool === 'current_incorrect';
          guardedStart({ mode: 'study', pool: el.dataset.pool, reliability: mistakes ? 'provisional' : (loadConfig('study').reliability || 'trusted'), count: mistakes ? 'all' : 20, order: 'random', leaves: [], highYield: false, cards: false });
          break;
        }
        case 'select': {
          const qid = ses.ids[ses.pos], q = S.qcache[qid], it = item(qid), o = el.dataset.o;
          if (ses.finished || pending.has(qid) || (it.submitted && ses.feedback !== 'delayed')) break;
          if (timeIsUp(ses)) { await finishSession(true); break; }
          if (q.multiple) { const i = it.sel.indexOf(o); if (i === -1) it.sel.push(o); else it.sel.splice(i, 1); } else it.sel = it.sel[0] === o && ses.feedback === 'delayed' ? [] : [o];
          saveSession(); quizView(); break;
        }
        case 'submit': await submitCurrent(); break;
        case 'reveal': { const qid = ses.ids[ses.pos], it = item(qid); if (it.submitted || pending.has(qid)) break; pending.add(qid); try { await getReveal(qid, []); } finally { pending.delete(qid); } it.revealed = true; it.submitted = true; it.ok = undefined; it.pendingSelf = true; saveSession(); quizView(); break; }
        case 'selfrate': { const qid = ses.ids[ses.pos], it = item(qid); if (!it.pendingSelf) break; it.pendingSelf = false; it.ok = el.dataset.ok === '1'; store.record(qid, { sel: [], ok: it.ok, mode: ses.mode, self: true }); saveSession(); quizView(); break; }
        case 'next': if (ses.pos < ses.ids.length - 1) { ses.pos++; saveSession(); quizView(); window.scrollTo(0, 0); } break;
        case 'prev': if (ses.pos > 0) { ses.pos--; saveSession(); quizView(); window.scrollTo(0, 0); } break;
        case 'goto': ses.pos = parseInt(el.dataset.i, 10); saveSession(); if (location.hash !== '#/quiz') location.hash = '#/quiz'; else quizView(); break;
        case 'flag': { const it = item(ses.ids[ses.pos]); it.flag = !it.flag; saveSession(); quizView(); break; }
        case 'finish': {
          const blank = ses.ids.filter(id => !((ses.items[id] || {}).sel || []).length && !(ses.items[id] || {}).submitted).length;
          if (ses.feedback === 'delayed' && blank) {
            modal('<h2>Finish the exam?</h2><p>' + blank + ' question' + (blank > 1 ? 's are' : ' is') + ' unanswered. Unanswered questions are not recorded as mistakes in your history.</p><div class="row end"><button class="btn quiet" data-act="close">Keep working</button><button class="btn" id="fin">Finish and see results</button></div>');
            document.getElementById('fin').onclick = () => { closeModal(); finishSession(false); };
          } else await finishSession(false);
          break;
        }
        case 'bookmark': store.toggleBookmark(el.dataset.q); route(); break;
        case 'report':
          modal('<h2>Report ' + esc(el.dataset.q) + '</h2><p class="small muted">Reports are saved in this browser and can be exported from “Progress &amp; data” to send to whoever maintains the bank. They do not change the shared question bank.</p>' +
            '<label class="field"><span>Problem</span><select id="rep-reason"><option>Answer seems wrong</option><option>Question is ambiguous</option><option>Text error / typo</option><option>Wrong subject or topic</option><option>Duplicate of another question</option><option>Other</option></select></label>' +
            '<label class="field" style="margin-top:.6rem"><span>Details (optional)</span><textarea id="rep-note" rows="4"></textarea></label><div class="row end" style="margin-top:.8rem"><button class="btn quiet" data-act="close">Cancel</button><button class="btn" id="rep-go">Save report</button></div>');
          document.getElementById('rep-go').onclick = () => { store.report(el.dataset.q, document.getElementById('rep-reason').value, document.getElementById('rep-note').value); closeModal(); toast('Report saved.'); };
          break;
        case 'showimg': { const slot = el.closest('details').querySelector('[data-imgslot]'); slot.innerHTML = '<img class="srcimg" src="' + esc(el.dataset.src) + '" alt="Scan of the source page (may show the answer selected by the student who sat the exam)">'; break; }
        case 'bpage': B.page = parseInt(el.dataset.p, 10); await runBrowse(); window.scrollTo(0, 0); break;
        case 'export': download('emg-progress-' + new Date().toISOString().slice(0, 10) + '.json', store.exportJSON()); break;
        case 'export-reports': {
          const cell = v => '"' + String(v).replace(/"/g, '""') + '"';
          download('emg-reported-questions.csv', 'question_id,date,reason,note\r\n' + store.data.reports.map(r => [r.qid, r.t, r.reason, r.note].map(cell).join(',')).join('\r\n'), 'text/csv');
          break;
        }
        case 'reset':
          modal('<h2>Erase all progress?</h2><p>This deletes every attempt, bookmark and report stored in this browser. It cannot be undone — export a backup first if you may need it.</p><div class="row end"><button class="btn quiet" data-act="close">Cancel</button><button class="btn danger" id="rst">Erase everything</button></div>');
          document.getElementById('rst').onclick = () => { store.reset(); S.session = null; saveSession(); closeModal(); dataView(); };
          break;
      }
    } catch (err) { toast(err.message); }
  });
  document.addEventListener('keydown', e => {
    if ($modal.hidden) return;
    if (e.key === 'Escape') { closeModal(); return; }
    if (e.key === 'Tab') {                                   // keep focus inside the dialog
      const f = Array.from($modal.querySelectorAll('button, input, select, textarea, a[href]')).filter(x => !x.disabled);
      if (!f.length) return;
      const first = f[0], last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
      else if (!$modal.contains(document.activeElement)) { e.preventDefault(); first.focus(); }
    }
  });

  window.EMGApp = { S: S, store: store, buildPool: buildPool, pick: pick };
  boot();
})();

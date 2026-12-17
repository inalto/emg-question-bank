# Test report — 16 December 2026

Bank version 1.0.0 · 1,083 canonical questions · 2,939 source occurrences · 14 sources · 93 media files.

## 1. Results

| Suite | Command | Result |
|---|---|---|
| Bank acceptance criteria | `php tools/bank/finalize_bank.php` | 11 of 11 pass (run twice; identical output) |
| Deterministic extraction check | `php tools/bank/build_occurrences.php` | no problems; 0 coverage gaps |
| Import | `php artisan bank:import` | 1,083 questions, 2,939 occurrences, 14 sources, 93 media; no import issues |
| Server tests (PHPUnit) | `php artisan test` | 20 of 20 pass, 72,123 assertions |
| Browser-logic tests (Node) | `node --test tests/js` | 11 of 11 pass |
| Manual browser walk-through | built-in Chromium, 1024 px and 375 px | all flows below worked; no console errors from the app |

## 2. What the automated tests cover

Reconciliation (`tests/Feature/BankReconciliationTest.php`)
- Database counts equal the bank files and the bank's own statistics; every occurrence belongs to one imported question; stored payload equals the JSON record.
- Every canonical question is reachable in the browser listing and counted once; incomplete and unscorable ones open individually.
- Subject, topic and subtopic filters return exactly the expected IDs (12 tags checked), with no question listed twice when it is cross-tagged; primary subjects partition the bank.
- Tier, status, completeness, recurrence, source, variant and keyword filters match counts computed from the JSON.
- `/api/questions` and `/api/index` contain no answer, explanation or source mark; scans of answered exams are not offered before submission; the detail endpoint returns the answer only with `?reveal=1`.
- Unknown IDs are reported, not ignored; batches over 500 answers are refused rather than truncated; search treats `%` and `_` literally and non-string input does not cause an error.
- Every media file in the manifest is served; every scan link of every occurrence points to a known file; path traversal returns 404.

Scoring (`tests/Feature/ScoringTest.php`)
- All 538 scorable questions scored under every permutation of their options (all permutations up to 5 options, 120 random ones above): choosing the correct IDs is always correct, and position alone never decides.
- Multiple-answer questions need the exact set (subset, superset and empty are wrong; order and duplicates are irrelevant).
- Questions without a usable answer, and self-assessed cards, are never marked incorrect.
- Tier rules hold for every question; unreliable statuses always carry a warning.
- Study-note prompts whose listed items are the answer are not offered as options before the reveal.

Shuffling and progress (`tests/js/logic.test.mjs`)
- 40 shuffles of each scorable question (21,520 orders): same option set, text stays with its ID, unique display letters, ID-based scoring unaffected.
- 15 fixed-order questions never move; in 52 pinned questions the pinned options stay last in original order while the others do move.
- Shuffle is uniform over the 24 orders of 4 options and reproducible for a seed.
- Wrong then right: leaves "currently incorrect", stays in "ever incorrect", history keeps both attempts; a new mistake returns it to the queue.
- Unscored and self-assessed attempts never count as mistakes or in accuracy.
- Progress survives reload; corrupt storage does not crash; export → import reproduces progress; merge does not duplicate; foreign or malformed files are rejected without touching existing data.
- Dashboard totals: coverage and accuracy computed separately; subjects add up to the whole bank.

## 3. Manual walk-through

- Study session of 20: feedback, explanation, source table; results 5 correct / 15 incorrect matched the stored attempts.
- "Retrain current mistakes" gave 15 questions; correcting one changed the queue to 14 while "ever incorrect" stayed 15.
- Reload mid-session resumed at the same question.
- Exam of 8 with custom scoring (+1 / −0.25 / 0): no feedback during the exam, 5 answered and 3 blank gave 1.25 / 8; blanks were not recorded as mistakes.
- Timed exam: expiry while another page was open submitted it automatically once, with one timer running.
- Double click on "Submit answer" and on "Finish exam" recorded each answer once.
- "Equal number per subject" with 300 questions gave 83 / 82 / 82 / 53 (the small subject's share is redistributed).
- Self-assessed card: reveal, self-rating recorded apart from scored accuracy.
- Question bank: keyword search, detail page, reveal on request, scan image displayed.
- Progress: erase, rejected foreign file, import restored the identical history.
- Phone width (375 px): no horizontal overflow of the page; tables scroll inside their cards.

## 4. Defects found by testing and fixed

| Found by | Defect | Fix |
|---|---|---|
| Scoring test | 5 study-note prompts were offered as multiple-choice with every listed item "correct" | now self-assessed cards; the list is shown as the answer after the reveal |
| Shuffle test | one question with source labels "a, b, b, c" showed duplicate letters | relettered when source labels repeat |
| Browser test | rebuilding the bank a second time corrupted scan links (`UNRESOLVED:` prefix) and wrongly flagged 147 questions "media missing" | finaliser made idempotent; test added |
| Code review | exam timer started a new interval on every click and could end later sessions | single session clock, also running outside the quiz page |
| Code review | double click could record an answer or a whole exam twice | in-flight guards |
| Code review | exams over 500 questions lost the answers beyond 500 | client sends batches of 200; server refuses oversize batches |
| Code review | selected-but-unsubmitted answers showed a verdict in the review | treated as not answered |
| Code review | quick "review mistakes" could discard a running exam without asking, and ignored provisional mistakes | confirmation added; includes both tiers |
| Code review | equal/custom subject distribution silently gave fewer questions | redistribution, validation message, notice when short |
| Code review | keyword search with `%` or `_` returned nothing; array input caused a server error | literal substring search; input type checks |
| Code review | detail endpoint sent the answer before "Show answer" was clicked | sent only on request; warning if the question is in a running exam |
| Code review | keyboard focus lost after each action; skip link jumped to the dashboard; import control not keyboard-operable; navigator state shown by colour only; dialog without focus handling; two contrast failures; breadcrumb overflow on phones; no message when browser storage is blocked | all fixed |

The review reported 47 findings (several duplicated across reviewers). A second, independent check confirmed 45 and refuted 2 (they assumed the bank contains separate question figures; it does not). All confirmed findings were fixed except one, accepted as a limitation of a server without accounts: scan images and `?reveal=1` answers can be fetched directly by URL by someone who bypasses the interface (see README, deployment section).

## 5. Not tested / not done

- Not deployed; no test on a real hosting environment or under load.
- Only one browser engine (Chromium); no Firefox/Safari, no screen reader, no real phone.
- The accessibility fixes were verified by script (focus targets, labels), not by an assistive-technology user.
- Timer accuracy across device sleep was not tested (the clock uses wall time, so it should end on wake).
- Medical correctness of answers was not tested against literature — see README, "Answer reliability".
- The Rust crate in `tools/emgbank/` was never compiled or run.

## 6. Desktop application (Tauri) — 17 December 2026

| Check | Where | Result |
|---|---|---|
| Parity: 284 requests recorded from Laravel replayed against the Rust API (public view of all 1,083 questions, one scored submission per question, 70 browser filter combinations, 194 detail views, error cases) | Windows 11 x64, macOS arm64 | identical JSON for all 281 successful requests; same status for the 3 error cases |
| No answer in any public view; detail view reveals only on request; scoring by option ID | Windows, macOS | pass |
| Release build and installers | Windows (MSI 15 MB, setup.exe 14 MB), macOS arm64 (.app 27 MB, .dmg 15 MB) | built |
| End-to-end in the real application window (driven through the web view's debugging port): dashboard, study question with feedback, search, detail with scan image, exam of 5 with results, progress page, error for an unknown question, no console errors or content-security-policy violations | Windows | pass |
| Start-up of the built app | macOS (started over SSH, stayed running, database opened) | pass; the window itself was not looked at |

Not tested on the desktop app: the native "save file" dialog used by Export (it needs a person to click),
the file picker for Import inside the app window, Linux outside CI, installation from the installers on a
clean machine, and Intel Macs.

**Release build (GitHub Actions, tag v1.0.0, run 49981587116):** web-app tests (20 PHP, 11 JS) passed on
Linux; the Rust parity tests passed on Windows, macOS and Linux; installers were built and attached to the
release: Windows `.msi` and `-setup.exe`, macOS universal `.dmg`, Linux `.deb`, `.rpm` and `.AppImage`.
The two earlier runs failed on CI-only test invocation details (an empty PHPUnit suite folder, a folder
argument to `node --test`), both fixed. The CI-built installers themselves were not installed or started.

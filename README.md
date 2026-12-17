# EndoMet & Gastro — exam question bank and training app

A question bank built from the 14 student documents in this folder, and a local web application
(Laravel 13 + SQLite, plain JavaScript front end) to train on it.

| Folder | Content |
|---|---|
| `bank/` | The finished question bank (JSON/CSV), reports, media. This is the authoritative data. |
| `bank/work/` | Intermediate files of the extraction pipeline (dumps, chunks, agent outputs). Needed only to rebuild. |
| `tools/bank/` | PHP scripts of the pipeline (inventory → extraction checks → dedup → finalisation). |
| `tools/emgbank/` | An **uncompiled, untested** Rust port of the document dumper. See "Limitations". |
| `webapp/` | The Laravel application. |
| `desktop/` | The desktop application (Tauri: Rust + SQLite, same front end) for Windows, macOS and Linux. |
| `TEST_REPORT.md` | What was tested and with what result. |

## Run it locally

Requirements: PHP 8.3+ with `pdo_sqlite`, Composer. Node 20+ only for the JavaScript tests. No build step.

```powershell
cd webapp
composer install
copy .env.example .env        # skip if .env exists
php artisan key:generate      # skip if APP_KEY is set
if (-not (Test-Path database/database.sqlite)) { New-Item database/database.sqlite }
php artisan migrate --force   # creates the tables
php artisan bank:import       # loads ../bank into SQLite
php -S 127.0.0.1:8123 -t public dev-router.php
```

Open <http://127.0.0.1:8123>. (`php artisan serve` also works.)

The app reads the bank from `../bank` by default; set `BANK_PATH` in `.env` to use another folder, then
run `php artisan bank:import` again. The import is transactional and repeatable: it replaces the whole
content, validates every record, and reports problems in the `import_issues` table and on the
"Progress & data" page.

### Tests

```powershell
cd webapp
php artisan test              # 20 server tests (uses database/testing.sqlite)
node --test tests/js/logic.test.mjs   # 11 tests of shuffling and progress logic
```

## Desktop application (Windows, macOS, Linux)

`desktop/` wraps the same front end in a [Tauri](https://tauri.app) window. There is no PHP inside: the
API is re-implemented in Rust (`desktop/src-tauri/src/bank.rs`) over the SQLite file that
`php artisan bank:import` produces, so both applications read identical data. A parity test replays
about 280 requests recorded from the Laravel application (every question's public view, one scored
answer per question, the browser filters, detail views, error cases) and requires identical JSON.

Build it on the machine you want an installer for (Rust, Node 22.13+ and, for the first step, PHP):

```powershell
cd desktop
npm install
node scripts/prepare.mjs --import   # front end + scans -> dist/, database -> src-tauri/resources/, parity fixture
cd src-tauri
cargo test                          # Rust API == Laravel API
cd ..
npx tauri build                     # installers in src-tauri/target/release/bundle/
```

A machine without PHP can build too: copy `desktop/dist`, `desktop/src-tauri/resources/bank.sqlite` and
`desktop/src-tauri/tests/parity.json` from a machine that ran `prepare.mjs`.

Releases: pushing a tag `vX.Y.Z` runs `.github/workflows/release.yml`, which tests the web application,
prepares the data once, then builds and tests on Windows, macOS (universal) and Linux and attaches the
installers to a GitHub release. Running the workflow by hand builds without releasing.

The installers are **not code-signed**. Windows shows "Windows protected your PC" (More info → Run
anyway); macOS needs right-click → Open the first time. Signing needs a Windows code-signing certificate
and an Apple Developer account.

In the desktop app the whole bank, answers included, is on the user's computer; hiding answers before
submission is for honest self-testing only. Progress is stored in the app's own web-view storage; use
"Progress & data" → Export to back it up or move it.

## How the app works

- **Dashboard** – coverage and accuracy (kept separate) by subject, topic and subtopic, review queue, mastery.
- **Train** – choose subjects/topics/subtopics, question pool (all, never attempted, ever incorrect,
  currently incorrect, previously correct, bookmarked, recurring in 2+ exam sessions), answer reliability
  (trusted only, or also provisional), number and order. Feedback is immediate.
- **Exam simulation** – optional timer, delayed or immediate feedback, subject distribution, custom points.
  The official exam rules were not in the documents, so nothing here is presented as official.
- **Question bank** – every one of the 1,083 questions is searchable and filterable, including incomplete
  and unanswered ones, with source occurrences, scans, variants and classification.
- **Progress & data** – export/import of progress (JSON), export of reported questions (CSV), erase.

Scoring rules: answers are stored and compared as stable option IDs (`o1`, `o2`, …), never as letters or
positions, so shuffling cannot change the result. Options are shuffled on every display unless an option
refers to other options ("all of the above", "both A and B"): those are pinned last or the order is kept.
The server never sends an answer before the student submits.

Progress lives **only in the browser** (localStorage); there are no accounts and nothing personal is
stored on the server. Export a backup to move to another device.

### Answer reliability (read this before trusting a score)

No document contains an official answer key. Each answer comes from student marks in the documents and
from two AI medical reviews (one blind, one adjudicating). **No answer was checked against medical
literature**; `medical_references` is empty for every question.

| Tier | Questions | Meaning |
|---|---|---|
| trusted | 282 | student mark, blind AI review and adjudicating AI review agree, high confidence, complete question |
| provisional | 256 | an answer exists but is AI-only, disputed, lower confidence, possibly outdated or on a defective question |
| self-assessed | 543 | recalled questions and oral topics without options, shown as flash cards; never counted in accuracy |
| unscorable | 2 | multiple-choice without a usable answer; browse only, never marked wrong |

## Deploying to a shareable URL

**The app has not been deployed.** It runs on any host with PHP 8.3 and SQLite:

1. Copy `webapp/` and `bank/` (without `bank/work/`) to the server, keeping them side by side, or set `BANK_PATH`.
2. `composer install --no-dev --optimize-autoloader`
3. In `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://your-host`, a generated `APP_KEY`.
4. `php artisan migrate --force && php artisan bank:import && php artisan config:cache && php artisan route:cache`
5. Point the web server's document root at `webapp/public` (Nginx/Apache with PHP-FPM, or Laravel Forge/Cloud, Fly.io, Railway…).
6. Make `webapp/storage`, `webapp/bootstrap/cache` and `webapp/database` writable by the PHP user.

Before making it public, consider that (a) the bank reproduces exam questions recalled by students and
scans of answered exam papers, (b) there is no login, and (c) `/api/question/{id}?reveal=1` and the scan
images are reachable by anyone who knows the URL — hiding answers before submission protects honest
self-testing, it is not access control. Put the site behind a password (HTTP basic auth at the web server)
if it should stay within the class.

## Adding questions later

The bank is versioned and keeps stable IDs (`bank/id_registry.json`): re-running the pipeline never
renumbers existing occurrences or questions.

1. Put the new document next to the others.
2. `php tools/bank/inventory.php` – registers it as the next `SRC-0xx` and dumps its text/images.
3. `php tools/bank/make_chunks.php` – creates extraction chunks for it in `bank/work/chunks/`.
4. Extract each new chunk into `bank/work/extract/<chunk>.json` following `bank/work/EXTRACTION_GUIDE.md`,
   and audit it independently into `bank/work/audit/<chunk>.json` (this is the AI/human step).
5. `php tools/bank/build_occurrences.php` – coverage and fidelity checks; must report `problems: []`.
6. `php tools/bank/cluster_occurrences.php`, review the new candidate families
   (`bank/work/dedup/decision_*.json`), then `php tools/bank/build_canonical.php`.
7. Classify and answer-review the new questions (`bank/work/classify/result_*.json`, `final_*.json`).
8. `php tools/bank/finalize_bank.php` – writes the bank files and must end with all 11 acceptance criteria passing.
9. `cd webapp && php artisan bank:import && php artisan test`.

Add the new source's metadata (exam session, family of copies) to `tools/bank/source_meta.php` in step 2.
Students' saved progress stays valid because question IDs do not change.

## Limitations and unresolved points

- **Rust**: the desktop application's back end is Rust. The bank-building pipeline (`tools/bank/`) is PHP,
  because Rust programs could not run on the build machine when it was written; `tools/emgbank/` is an
  early Rust port of the document dumper that was never compiled or tested and is not used.
- No official answer key; no verification against medical literature (see the table above).
- 153 occurrences (SRC-007 and the two scanned PDFs) were transcribed from images, so their text could not
  be checked mechanically against a text layer; they were read twice independently.
- One extraction ambiguity remains documented (SRC-009, question 42: lettered list vs annotations).
- 209 questions are flagged ambiguous or defective, 59 incomplete, 18 with conflicting answers, 27
  possibly outdated, 32 with a low-confidence classification — all listed in `bank/unresolved_issues.csv`.
- All 93 images are photographs/scans of source pages, shown after answering as evidence. The documents
  contain no separate clinical figures.
- The app was tested in one Chromium-based browser at desktop and phone width; no screen-reader test was done.
- The Laravel skeleton's `webapp/CLAUDE.md` suggests installing Laravel Boost; it was not installed.

See `bank/completeness_report.md` for the page-by-page audit and counts.

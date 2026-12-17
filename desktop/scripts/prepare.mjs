// Prepares everything the desktop build needs from the Laravel application and the bank:
//   desktop/dist/                         front end (same css/js as the web app) + source scans
//   desktop/src-tauri/resources/bank.sqlite   the database produced by `php artisan bank:import`
//   desktop/src-tauri/tests/parity.json   responses recorded from Laravel, replayed by `cargo test`
//
// Usage: node scripts/prepare.mjs [--import] [--no-fixture]
//   --import      run the Laravel migration + bank import first (needs PHP and `composer install`)
//   --no-fixture  do not record the parity fixture (PHP not needed if the database already exists)
import { cpSync, existsSync, mkdirSync, readFileSync, rmSync, writeFileSync, statSync, copyFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { DatabaseSync } from 'node:sqlite';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const desktop = path.resolve(here, '..');
const root = path.resolve(desktop, '..');
const webapp = path.join(root, 'webapp');
const bank = path.join(root, 'bank');
const args = new Set(process.argv.slice(2));
const php = (a, cwd = webapp) => execFileSync('php', a, { cwd, stdio: 'inherit' });

const db = path.join(webapp, 'database', 'database.sqlite');
if (args.has('--import') || !existsSync(db)) {
  if (!existsSync(db)) writeFileSync(db, '');
  php(['artisan', 'migrate', '--force']);
  php(['artisan', 'bank:import']);
}

// ---- front end ----
const dist = path.join(desktop, 'dist');
rmSync(dist, { recursive: true, force: true });
mkdirSync(dist, { recursive: true });
for (const d of ['css', 'js']) cpSync(path.join(webapp, 'public', d), path.join(dist, d), { recursive: true });
let html = readFileSync(path.join(webapp, 'resources', 'views', 'app.blade.php'), 'utf8');
html = html
  .replace(/\{\{\s*config\('app\.name'\)\s*\}\}/g, 'EndoMet &amp; Gastro')
  .replace(/\{\{\s*asset\('([^']+)'\)\s*\}\}\?v=\{\{[^}]*\}\}/g, '$1')
  .replace('<meta name="robots" content="noindex">\n', '');
if (/\{\{|@\w+\(/.test(html)) throw new Error('index.html still contains Blade syntax — update prepare.mjs');
writeFileSync(path.join(dist, 'index.html'), html);
cpSync(path.join(bank, 'media'), path.join(dist, 'media'), { recursive: true });

// ---- database ----
const out = path.join(desktop, 'src-tauri', 'resources', 'bank.sqlite');
mkdirSync(path.dirname(out), { recursive: true });
copyFileSync(db, out);
const s = new DatabaseSync(out);
s.exec("delete from bank_meta where key = 'bank_path'");   // a path of the build machine; the desktop app serves media from its own assets
s.exec('drop table if exists migrations');
s.exec('pragma journal_mode = delete');
s.exec('vacuum');
const n = s.prepare('select count(*) as n from questions').get().n;
const media = s.prepare('select id from media where missing = 0').all();
s.close();
for (const m of media) if (!existsSync(path.join(dist, m.id))) throw new Error('media file missing from dist: ' + m.id);

// ---- parity fixture ----
const fixture = path.join(desktop, 'src-tauri', 'tests', 'parity.json');
if (!args.has('--no-fixture')) php([path.join(here, 'parity.php'), fixture], root);

console.log(`desktop data ready: ${n} questions, ${media.length} media files, database ${(statSync(out).size / 1e6).toFixed(1)} MB` +
  (existsSync(fixture) ? `, parity fixture ${(statSync(fixture).size / 1e6).toFixed(1)} MB` : ', no parity fixture'));

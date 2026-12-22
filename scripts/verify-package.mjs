// Smoke check paczki deploy/. Wywoływany na końcu scripts/package.mjs; samodzielnie:
//   node scripts/verify-package.mjs [katalog]   (domyślnie deploy/) — kod wyjścia 1, jeśli coś nie gra.
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { cspFromHtaccess, inlineHashes } from './csp.mjs';

/** Trasy prerenderowane (app.routes.server.ts: '**' → Prerender); każda musi mieć <trasa>/index.html. */
export const PRERENDERED_ROUTES = [
  'aktualnosci',
  'deklaracja-dostepnosci',
  'dla-rodzicow',
  'dokumenty',
  'grupy',
  'kontakt',
  'o-nas',
  'rekrutacja',
  'rodo',
  'specjalisci',
  'z-zycia-przedszkola',
];

/** Trasy renderowane tylko w przeglądarce — nie mogą mieć prerenderowanego katalogu. */
const CLIENT_ONLY = ['admin', 'wpis'];

const read = (path) => (existsSync(path) ? readFileSync(path, 'utf8') : '');

/** `.env`, `.env.prod`, `.env.local`… — ale nie `.env.example` (szablon bez sekretów). */
const isEnvFile = (name) => name === '.env' || (name.startsWith('.env.') && name !== '.env.example');

/** Rzeczy, które nie mają czego szukać na serwerze (repo, narzędzia, testy — także przycięte z vendor/). */
const isForbidden = (name, isDir) =>
  isDir
    ? ['.git', 'node_modules', 'tests'].includes(name)
    : name === 'Dockerfile' || name === '.dockerignore' || /^(docker-)?compose(\.[\w-]+)?\.ya?ml$/.test(name);

/**
 * Archiwa, stan i pliki robocze kopii zapasowych (bin/backup.php) — zawierają hashe haseł, nie mogą trafić do paczki.
 * Każdy `*.part` (niedokończone archiwum, db-export.part z eksportem bazy) i `last-backup.json.tmp` (stan w trakcie zapisu).
 */
const isBackupFile = (name, isDir) =>
  !isDir && (/^backup-.*\.tar$/.test(name) || name.endsWith('.part') || /^last-backup\.json(\.tmp)?$/.test(name));

/** Ścieżki (względne) spełniające `match(name, isDir)`; nie schodzi do dopasowanych katalogów. */
function findPaths(dir, match, base = dir) {
  if (!existsSync(dir)) return [];
  const found = [];
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    const path = join(dir, entry.name);
    if (match(entry.name, entry.isDirectory())) found.push(relative(base, path));
    else if (entry.isDirectory()) found.push(...findPaths(path, match, base));
  }
  return found;
}

/** api/.htaccess: odmowa po HTTP, przekazanie Authorization, wszystko przez index.php, blokada sekretów. */
function apiHtaccessOk(text) {
  return (
    /^RewriteCond %\{HTTPS\} !=on$/m.test(text) &&
    /^RewriteCond %\{HTTP:X-Forwarded-Proto\} !=https$/m.test(text) &&
    /^RewriteRule \^ - \[F\]$/m.test(text) &&
    /^RewriteRule \.\* - \[E=HTTP_AUTHORIZATION:%\{HTTP:Authorization\}\]$/m.test(text) &&
    /^RewriteRule \^ index\.php \[QSA,L\]$/m.test(text) &&
    /^<FilesMatch ".*\^\\\.env.*">$/m.test(text) &&
    // FilesMatch ".*" + Require all denied blokuje całe API (kontrola dostępu działa przed mod_rewrite)
    !/<FilesMatch "\.\*">/.test(text)
  );
}

/** uploads/.htaccess: domyślnie odmowa, dozwolone tylko jpg/webp/pdf, jawne typy MIME (nosniff!). */
function uploadsHtaccessOk(text) {
  return (
    /^Options -Indexes/m.test(text) &&
    /^Require all denied$/m.test(text) &&
    /^<FilesMatch "\(\?i\)\\\.\(jpe\?g\|webp\|pdf\)\$">$/m.test(text) &&
    /^\s*AddType image\/webp \.webp$/m.test(text) &&
    /^\s*AddType image\/jpeg \.jpg \.jpeg$/m.test(text) &&
    /^\s*AddType application\/pdf \.pdf$/m.test(text)
  );
}

/** api/backups/.htaccess: odmowa wszystkiego, bez wyjątków (katalog na kopie, gdy open_basedir blokuje zapis poza WWW). */
function backupsHtaccessOk(text) {
  return /^Require all denied$/m.test(text) && !/^\s*Require all granted/m.test(text);
}

/** Rozszerzenia, dla których brakujący plik ma dać 404 (stare chunki po aktualizacji), a nie index.csr.html. */
export const STATIC_EXTENSIONS = ['js', 'css', 'map', 'woff2', 'png', 'jpg', 'webp', 'svg', 'ico', 'json'];

/** /.htaccess: reguła `RewriteRule <wzorzec> - [...R=404...]` obejmuje wszystkie rozszerzenia i stoi przed fallbackiem SPA. */
function staticAssets404Ok(text) {
  const lines = text.split(/\r?\n/).map((l) => l.trim());
  const fallback = lines.findIndex((l) => /^RewriteRule \^ \//.test(l));
  const rule = lines.findIndex((l) => /^RewriteRule \S+ - \[[^\]]*\bR=404\b[^\]]*\]$/.test(l));
  if (rule === -1 || fallback === -1 || rule > fallback) return false;
  const pattern = new RegExp(lines[rule].split(/\s+/)[1], /\bNC\b/.test(lines[rule]) ? 'i' : '');
  return STATIC_EXTENSIONS.every((ext) => pattern.test(`/stary-chunk-ABC123.${ext}`)) && !pattern.test('/wpis/jesienny-spacer');
}

/** /.htaccess: przekierowanie www → bez www oraz wpisy, grupy i sitemap do PHP (App\\Seo) — przed fallbackiem SPA. */
function seoRulesOk(text) {
  const lines = text.split(/\r?\n/).map((l) => l.trim());
  const fallback = lines.findIndex((l) => /^RewriteRule \^ \//.test(l));
  const before = (re) => {
    const i = lines.findIndex((l) => re.test(l));
    return i !== -1 && fallback !== -1 && i < fallback;
  };
  return (
    before(/^RewriteCond %\{HTTP_HOST\} \^www\\\.\(\.\+\)\$ \[NC\]$/) &&
    before(/^RewriteRule \^ https:\/\/%1%\{REQUEST_URI\} \[L,R=301\]$/) &&
    before(/^RewriteRule \^\(wpis\|grupy\)\/\[\^\/\.\]\+\$ api\/index\.php \[L\]$/) &&
    before(/^RewriteRule \^sitemap\\\.xml\$ api\/index\.php \[L\]$/)
  );
}

/** /.htaccess: `RewriteRule <wzorzec> - [F]` bez warunku, przed pierwszą regułą przepuszczającą `- [L]`; /.well-known zostaje. */
function dotfilesDeniedOk(text) {
  const lines = text.split(/\r?\n/).map((l) => l.trim());
  const pass = lines.findIndex((l) => /^RewriteRule \S+ - \[L\]$/.test(l));
  const rule = lines.findIndex((l) => /^RewriteRule \S+ - \[F\]$/.test(l));
  if (rule === -1 || pass === -1 || rule > pass || /^RewriteCond /.test(lines[rule - 1] ?? '')) return false;
  const pattern = new RegExp(lines[rule].split(/\s+/)[1]);
  return (
    ['.ovhconfig', '.env', '.git/config', 'media/.ukryty', '.well-known-kopia'].every((p) => pattern.test(p)) &&
    !['', 'index.html', 'logo.jpg', 'grupy/pingwinki', '.well-known/acme-challenge/x1'].some((p) => pattern.test(p))
  );
}

/** Cache-Control, jaki Apache ustawi dla pliku: ostatni pasujący blok <FilesMatch> wygrywa. */
function cacheControlFor(text, file) {
  const blocks = [...text.matchAll(/<FilesMatch "([^"]+)">\s*Header set Cache-Control "([^"]+)"\s*<\/FilesMatch>/g)];
  return blocks.filter(([, pattern]) => new RegExp(pattern).test(file)).at(-1)?.[2] ?? '';
}

/**
 * /.htaccess: rok + immutable tylko dla nazw z hashem buildu (Angular outputHashing: `-` + 8 znaków A–Z0–9, np.
 * chunk-Z5T2DTCG.js); pliki o stałej nazwie najwyżej dzień. `scripts`: JS i CSS z buildu — wykrywa zmianę postaci hasha.
 */
function cacheRulesOk(text, scripts) {
  const cache = (file) => cacheControlFor(text, file);
  const maxAge = (file) => Number(/max-age=(\d+)/.exec(cache(file))?.[1] ?? NaN);
  const hashed = ['chunk-Z5T2DTCG.js', 'styles-IF7ISGPO.css', 'nunito-latin-400-normal-STXQN3YV.woff2', ...scripts];
  const fixed = ['logo.jpg', 'favicon.ico', 'apple-touch-icon.png', '10-960.webp', 'spring-1920.webp', 'candy-cane.svg'];
  return (
    hashed.every((f) => maxAge(f) === 31536000 && cache(f).includes('immutable')) &&
    fixed.every((f) => maxAge(f) <= 86400 && !cache(f).includes('immutable')) &&
    cache('index.html') === 'no-cache'
  );
}

/** /.htaccess: HSTS, zakaz osadzania w ramkach, CSP z object-src/base-uri/frame-ancestors. */
function securityHeadersOk(text) {
  const csp = cspFromHtaccess(text) ?? '';
  return (
    /^\s*Header always set Strict-Transport-Security "max-age=\d{7,}[^"]*"$/m.test(text) &&
    /^\s*Header always set X-Frame-Options "DENY"$/m.test(text) &&
    ["default-src 'self'", "object-src 'none'", "base-uri 'self'", "frame-ancestors 'none'"].every((d) => csp.includes(d)) &&
    !/'unsafe-eval'|script-src[^;]*'unsafe-inline'/.test(csp)
  );
}

/** Hashe skryptów inline i handlerów on*="…" z HTML, których brakuje w CSP (zablokowałaby je przeglądarka). */
function missingCspHashes(dir, text) {
  const scriptSrc = (cspFromHtaccess(text) ?? '').split(';').find((d) => d.trim().startsWith('script-src')) ?? '';
  const { scripts, handlers } = inlineHashes(dir);
  const missing = [...scripts, ...handlers].filter((h) => !scriptSrc.includes(h));
  if (handlers.length && !scriptSrc.includes("'unsafe-hashes'")) missing.push("'unsafe-hashes'");
  return missing;
}

/** @returns {{check: string, ok: boolean, detail?: string}[]} */
export function verifyPackage(dir) {
  const has = (p) => existsSync(join(dir, p));
  const results = [];
  const check = (name, ok, detail) => results.push(detail && !ok ? { check: name, ok, detail } : { check: name, ok });

  check('index.csr.html', has('index.csr.html'));
  check('index.html', has('index.html'));
  for (const route of PRERENDERED_ROUTES) check(`${route}/index.html`, has(`${route}/index.html`));
  for (const route of CLIENT_ONLY) check(`brak ${route}/`, !has(route));

  const htaccess = read(join(dir, '.htaccess'));
  check(
    '.htaccess: fallback SPA na /index.csr.html',
    /^\s*RewriteRule \^ \/index\.csr\.html \[L\]/m.test(htaccess) && !/RewriteRule \^ \/index\.html\b/.test(htaccess),
  );
  check(
    '.htaccess: brakujące pliki statyczne (js, css, map, czcionki, obrazki, json) → 404, nie fallback SPA',
    staticAssets404Ok(htaccess),
  );
  check('.htaccess: www → bez www (301); /wpis/*, /grupy/*, /sitemap.xml → api/index.php przed fallbackiem SPA', seoRulesOk(htaccess));
  check('.htaccess: nagłówki bezpieczeństwa (CSP, HSTS, X-Frame-Options)', securityHeadersOk(htaccess));
  check('.htaccess: pliki ukryte (.ovhconfig, .env, .git) → 403, /.well-known (Let’s Encrypt) dostępne', dotfilesDeniedOk(htaccess));
  const scripts = existsSync(dir) ? readdirSync(dir).filter((f) => /\.(js|css)$/.test(f)) : [];
  check('.htaccess: cache na rok tylko dla plików z hashem buildu, reszta najwyżej dzień, HTML no-cache', cacheRulesOk(htaccess, scripts));
  const missingHashes = missingCspHashes(dir, htaccess);
  check('.htaccess: CSP obejmuje wszystkie skrypty inline z HTML', missingHashes.length === 0, `brak: ${missingHashes.join(' ')}`);
  check('robots.txt ze wskazaniem sitemap.xml', /^Sitemap: https:\/\/\S+\/sitemap\.xml$/m.test(read(join(dir, 'robots.txt'))));
  check('.ovhconfig: PHP 8.4', /^app\.engine\.version=8\.4\s*$/m.test(read(join(dir, '.ovhconfig'))));

  check('api/index.php', has('api/index.php'));
  check('api/vendor/autoload.php', has('api/vendor/autoload.php'));
  check('brak api/vendor/phpunit (composer --no-dev)', !has('api/vendor/phpunit'));
  check('api/.htaccess: tylko HTTPS, Authorization, front controller, blokada .env', apiHtaccessOk(read(join(dir, 'api/.htaccess'))));
  const userIni = read(join(dir, 'api/.user.ini'));
  check(
    'api/.user.ini: upload_max_filesize=12M, post_max_size=13M',
    /^upload_max_filesize=12M\s*$/m.test(userIni) && /^post_max_size=13M\s*$/m.test(userIni),
  );
  check('uploads/.htaccess: deny-all poza jpg/webp/pdf, typy MIME', uploadsHtaccessOk(read(join(dir, 'uploads/.htaccess'))));

  check('api/backups/.htaccess: Require all denied (archiwa z hashami haseł)', backupsHtaccessOk(read(join(dir, 'api/backups/.htaccess'))));

  const envFiles = findPaths(dir, (name, isDir) => !isDir && isEnvFile(name));
  check('brak plików .env', envFiles.length === 0, `znaleziono: ${envFiles.join(', ')}`);
  const forbidden = findPaths(dir, isForbidden);
  check('brak .git, node_modules, plików Dockera, katalogów tests', forbidden.length === 0, `znaleziono: ${forbidden.join(', ')}`);
  const backups = findPaths(dir, isBackupFile);
  check('brak kopii zapasowych (backup-*.tar, *.part, last-backup.json)', backups.length === 0, `znaleziono: ${backups.join(', ')}`);
  return results;
}

export function printResults(results) {
  for (const r of results) console.log(`${r.ok ? 'OK  ' : 'BŁĄD'} ${r.check}${r.detail ? ` — ${r.detail}` : ''}`);
  const failed = results.filter((r) => !r.ok).length;
  console.log(failed ? `\nSmoke check: ${failed} błędów` : `\nSmoke check: wszystkie ${results.length} sprawdzeń OK`);
  return failed === 0;
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const dir = resolve(process.argv[2] ?? join(dirname(fileURLToPath(import.meta.url)), '..', 'deploy'));
  console.log(`Smoke check: ${dir}`);
  process.exit(printResults(verifyPackage(dir)) ? 0 : 1);
}

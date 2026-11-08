#!/usr/bin/env python3
"""Independent safety check of a Hostinger deploy ZIP before anyone uploads it (does not trust the builder).

    python3 -I tools/validate_release_zip.py LIGHTVALA_PRODUCTION_DEPLOY_ONLY_<v>.zip [--manifest RELEASE_MANIFEST.json]

Fails (exit 1) on: path traversal / absolute / backslash names, symlinks, duplicates, nested public_html/ root,
ZIP-bomb ratio, secrets or live config, runtime storage, .env/.git/.user.ini/staging/tests/mobile/docs, nested archives,
PHP syntax errors (php -l on every PHP file), invalid JSON, JavaScript syntax errors (node --check), manifest mismatch,
missing release.json/schema, staging hosts or debug flags in shipped code.
"""
import hashlib, json, os, re, shutil, stat, subprocess, sys, tempfile, zipfile

def fail(msg): print('FAIL ', msg); FAILS.append(msg)
def ok(msg): print('PASS ', msg)
FAILS = []
zp = sys.argv[1]; man = sys.argv[sys.argv.index('--manifest') + 1] if '--manifest' in sys.argv else None
z = zipfile.ZipFile(zp); infos = z.infolist(); names = [i.filename for i in infos]
bad = [n for n in names if n.startswith('/') or '\\' in n or '..' in n.split('/') or re.match(r'^[A-Za-z]:', n)]
fail(f'unsafe names {bad[:5]}') if bad else ok('no traversal / absolute / backslash names')
links = [i.filename for i in infos if stat.S_ISLNK(i.external_attr >> 16)]
fail(f'symlinks {links[:5]}') if links else ok('no symlinks')
fail('duplicate names') if len(set(names)) != len(names) else ok('no duplicate names')
fail('nested public_html/ root') if any(n.startswith('public_html/') for n in names) else ok('ZIP root = contents of public_html (no nested folder)')
for need in ('index.html', '.htaccess', 'app.js', 'api/index.php', 'app/src/App.php', 'app/release.json', 'app/config/.htaccess', 'app/storage/.htaccess'):
    if need not in names: fail(f'missing {need}')
ok('required entry points present') if not [n for n in ('index.html', 'api/index.php', 'app/release.json') if n not in names] else None
usize = sum(i.file_size for i in infos); csize = sum(i.compress_size for i in infos) or 1
fail(f'suspicious ratio {usize/csize:.0f}') if usize / csize > 20 or usize > 50_000_000 else ok(f'size {usize} bytes, ratio {usize/csize:.1f}')
deny = [r'(^|/)\.env', r'(^|/)\.git(/|$)', r'\.user\.ini$', r'^app/config/(?!\.htaccess$|index\.html$)', r'installed\.lock', r'setup_token', r'initial_credentials',
        r'staging', r'default\.php$', r'^app/docs/', r'(^|/)(tests?|mobile|node_modules|\.github)/', r'\.(enc|jks|keystore|p12|pem|key|sql\.gz|ndjson(\.gz)?|zip|apk|aab|bak|log|tar|gz)$', r'key\.properties$']
hits = [n for n in names if not n.endswith('/') and any(re.search(p, n) for p in deny)]
fail(f'forbidden paths {hits[:8]}') if hits else ok('no secrets/config/runtime/staging/tests/mobile/docs/archives by path')
store = [n for n in names if n.startswith('app/storage/') and not n.endswith('/') and not re.search(r'/(\.htaccess|index\.html)$', n)]
fail(f'runtime storage files {store[:5]}') if store else ok('app/storage contains only protective placeholders')
secrets = [rb'-----BEGIN [A-Z ]*PRIVATE KEY-----', rb"APP_KEY'?\s*=>\s*'[0-9a-f]{32,}'", rb"DB_PASS'?\s*=>\s*'[^']{4,}'", rb'staging\.lightvala\.com',
           rb'(?i)ghp_[A-Za-z0-9]{30,}', rb'(?i)sk-[A-Za-z0-9]{32,}', rb'(?i)AKIA[0-9A-Z]{16}']
sh = [(n, p) for n in names if not n.endswith('/') for p in secrets if re.search(p, z.read(n))]
fail(f'secret-like content {[(n, p[:30]) for n, p in sh[:5]]}') if sh else ok('no secret-like strings or staging hosts in any file')
dbg = [n for n in names if n.endswith('.js') and re.search(rb'debugger;|console\.log\(', z.read(n))]
fail(f'debug statements in {dbg}') if dbg else ok('no debugger/console.log in shipped JS')
rel = json.loads(z.read('app/release.json')); ok(f"release.json version={rel.get('version')} commit={str(rel.get('commit'))[:12]} schema={rel.get('schema_required')}")
mig = sorted(n for n in names if re.fullmatch(r'app/migrations/\d{3}_[a-z0-9_]+\.(sql|php)', n))
fail('schema_required does not match newest migration') if not mig or not mig[-1].split('/')[-1].startswith(rel.get('schema_required', '#')) else ok(f'newest migration {mig[-1]} matches schema_required')
tmp = tempfile.mkdtemp(prefix='lvzip_')
try:
    for i in infos:
        dest = os.path.realpath(os.path.join(tmp, i.filename))
        if not dest.startswith(os.path.realpath(tmp) + os.sep) and dest != os.path.realpath(tmp): fail(f'escapes extraction root: {i.filename}'); continue
        if i.is_dir(): os.makedirs(dest, exist_ok=True); continue
        os.makedirs(os.path.dirname(dest), exist_ok=True); open(dest, 'wb').write(z.read(i))
    php = [n for n in names if n.endswith('.php')]
    perr = [n for n in php if subprocess.run(['php', '-l', os.path.join(tmp, n)], capture_output=True).returncode != 0]
    fail(f'php -l errors {perr}') if perr else ok(f'php -l: {len(php)}/{len(php)} PHP files OK')
    jerr = []
    for n in [n for n in names if n.endswith('.json')]:
        try: json.loads(z.read(n))
        except Exception: jerr.append(n)
    fail(f'invalid JSON {jerr}') if jerr else ok('all JSON files parse')
    js = [n for n in names if n.endswith('.js')]
    jserr = [n for n in js if subprocess.run(['node', '--check', os.path.join(tmp, n)], capture_output=True).returncode != 0]
    fail(f'node --check errors {jserr}') if jserr else ok(f'node --check: {len(js)} JS file(s) OK')
    idx = z.read('index.html').decode()
    m1 = re.search(r'/app\.js\?v=([0-9a-f]{12})', idx); m2 = re.search(r'/app\.css\?v=([0-9a-f]{12})', idx)
    good = m1 and m2 and m1.group(1) == hashlib.sha256(z.read('app.js')).hexdigest()[:12] and m2.group(1) == hashlib.sha256(z.read('app.css')).hexdigest()[:12]
    ok('index.html asset versions match app.js/app.css') if good else fail('index.html asset versions do not match')
    for ht in ('.htaccess', 'app/.htaccess', 'app/config/.htaccess', 'app/storage/.htaccess'):
        t = z.read(ht).decode(errors='replace')
        if not re.search(r'(?i)(Require all denied|Deny from all|RewriteRule|\[F\])', t): fail(f'{ht} lacks deny/rewrite rules')
    ok('protective .htaccess files present with deny/rewrite rules')
    if man:
        m = json.load(open(man))
        diff = [n for n, v in m['files'].items() if n not in names or hashlib.sha256(z.read(n)).hexdigest() != v['sha256']]
        extra = [n for n in names if not n.endswith('/') and n not in m['files']]
        fail(f'manifest mismatch {diff[:5]} extra {extra[:5]}') if diff or extra else ok(f"manifest: all {len(m['files'])} file hashes match")
        zsha = hashlib.sha256(open(zp, 'rb').read()).hexdigest()
        fail('zip sha256 differs from manifest') if zsha != m['zip_sha256'] else ok(f'zip sha256 {zsha}')
finally:
    shutil.rmtree(tmp)
print(f"\nRESULT: {'PASS' if not FAILS else 'FAIL (' + str(len(FAILS)) + ')'}  files={sum(1 for n in names if not n.endswith('/'))}")
sys.exit(1 if FAILS else 0)

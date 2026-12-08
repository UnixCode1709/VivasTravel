"""Read-only deployment audit. Uses curl's Windows trust store without disabling TLS.

Run from the repository root after deploying: python hosting/audit_live.py
Reports are saved under ignored release/. No application is submitted.
"""
from pathlib import Path
from concurrent.futures import ThreadPoolExecutor
from collections import Counter
from urllib.parse import urlsplit, unquote, urljoin
import json, re, subprocess, zipfile, io
from lxml import html

ROOT = Path(__file__).resolve().parents[1]
BASE = 'https://vivas-travel.ru/'
OUT = ROOT / 'release' / 'qa-live-2026-12-08'
OUT.mkdir(parents=True, exist_ok=True)
errors = []
timings = []

def get(path, follow=True):
    args = ['curl.exe', '-sS', '--max-time', '30', '--max-redirs', '4']
    if follow:
        args.append('-L')
    url = path if path.startswith(('http://', 'https://')) else urljoin(BASE, path)
    result = subprocess.run(args + ['-w', '\n%{http_code}\t%{content_type}\t%{time_total}\t%{redirect_url}', url], capture_output=True)
    if result.returncode:
        raise RuntimeError((path, result.stderr.decode(errors='replace')))
    body, metadata = result.stdout.rsplit(b'\n', 1)
    code, kind, elapsed, redirect = metadata.decode().split('\t')
    return path, int(code), kind, float(elapsed), redirect, body

def batch(paths):
    with ThreadPoolExecutor(max_workers=4) as pool:
        return list(pool.map(get, paths))

pages = {}
assets = set()
external = set()
for path, code, kind, elapsed, redirect, body in batch(sorted(p.name for p in ROOT.glob('*.html'))):
    timings.append((path, elapsed))
    if code != 200 or 'text/html' not in kind:
        errors.append((path, 'page response', code, kind))
        continue
    text = body.decode('utf-8')
    if '@@FIELD_' in text or re.search(r'<b>(?:Warning|Fatal error|Notice)</b>', text):
        errors.append((path, 'unrendered fields or PHP error'))
    doc = html.fromstring(text)
    pages[path] = doc
    if len(doc.xpath('//main//h1')) != 1:
        errors.append((path, 'main heading count'))
    ids = Counter(doc.xpath('//@id'))
    if any(v > 1 for v in ids.values()):
        errors.append((path, 'duplicate ids', [k for k,v in ids.items() if v > 1]))
    if not doc.xpath('//form[@id="bookingForm"]//input[@name="personalConsent" and @required and not(@checked)]'):
        errors.append((path, 'missing mandatory consent'))
    if 'vivastravel@mail.ru' not in text:
        errors.append((path, 'missing recipient'))
    if doc.xpath('//img[not(@alt)]'):
        errors.append((path, 'image missing alt'))
    for node in doc.xpath('//*[@href or @src]'):
        value = node.get('href') or node.get('src')
        url = urlsplit(value)
        if url.scheme:
            if url.scheme in {'http','https'}:
                external.add(value)
            if node.tag in {'img','script','iframe'} and url.scheme == 'http':
                errors.append((path, 'mixed content', value))
            if 'wa.me/' in value and ('%20' in value or ' ' in value):
                errors.append((path, 'malformed WhatsApp', value))
        elif url.path and not url.path.endswith('.html'):
            assets.add(unquote(url.path))

for path, doc in pages.items():
    for value in doc.xpath('//@href'):
        url = urlsplit(value)
        if url.scheme or not url.fragment:
            continue
        destination = pages.get(unquote(url.path) or path)
        if destination is not None and not destination.xpath('//*[@id=$id or @name=$id]', id=unquote(url.fragment)):
            errors.append((path, 'missing anchor', value))

responses = batch(sorted(assets))
for path, code, kind, elapsed, redirect, body in responses:
    timings.append((path, elapsed))
    if code != 200 or not body:
        errors.append((path, 'asset response', code))
    if path.endswith('.pdf') and not body.startswith(b'%PDF'):
        errors.append((path, 'invalid PDF'))
    if path.endswith('.docx'):
        try:
            with zipfile.ZipFile(io.BytesIO(body)) as document:
                if 'word/document.xml' not in document.namelist():
                    errors.append((path, 'invalid DOCX'))
        except zipfile.BadZipFile:
            errors.append((path, 'invalid DOCX archive'))
    if path.endswith('.css'):
        for value in re.findall(r'url\([\s\"\x27]*([^\)\"\x27]+)', body.decode()):
            if not urlsplit(value).scheme and not value.startswith('data:'):
                assets.add(urljoin(path, value.strip()))
extra = assets - {row[0] for row in responses}
for path, code, kind, elapsed, redirect, body in batch(sorted(extra)):
    if code != 200 or not body:
        errors.append((path, 'CSS asset response', code))

probes = {'missing-page-qa.html':404, 'index.php?page%5B%5D=index':404,
          'private/config.php':404, 'private/catalog.json':404, 'private/applications.json':404,
          'uploads/':403, 'editor.php':503, 'application.php':405}
for path, code, kind, elapsed, redirect, body in batch(probes):
    if code != probes[path]:
        errors.append((path, 'unexpected protected/invalid route response', code, probes[path]))
for url in ['http://vivas-travel.ru/italy.html?qa=1', 'http://www.vivas-travel.ru/italy.html?qa=1']:
    _, code, kind, elapsed, redirect, body = get(url, follow=False)
    if code != 301 or redirect != BASE + 'italy.html?qa=1':
        errors.append((url, 'invalid HTTPS redirect', code, redirect))
_, code, kind, elapsed, redirect, body = get('https://www.vivas-travel.ru/')
if code != 200:
    errors.append(('www HTTPS',code))
report = {'pages':len(pages), 'assets':len(assets), 'route_probes':len(probes),
          'failures':errors, 'slowest_requests':sorted(timings,key=lambda x:x[1],reverse=True)[:5]}
(OUT / 'report.json').write_text(json.dumps(report,ensure_ascii=False,indent=2),encoding='utf-8')
print(json.dumps(report,ensure_ascii=False,indent=2))
raise SystemExit(bool(errors))

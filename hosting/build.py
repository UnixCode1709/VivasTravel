"""Create a portable hosting package without secrets or visitor data."""
from pathlib import Path
from html import escape
import json
import shutil
import sys
import zipfile
from lxml import html, etree

ROOT = Path(__file__).resolve().parents[1]
target = Path(sys.argv[1]).resolve()
target.mkdir(parents=True, exist_ok=False)
docs = target / 'docs'
private = target / 'private'
shutil.copytree(ROOT / 'hosting' / 'web', docs)
(private / 'templates').mkdir(parents=True)
for name in ['runtime.php', 'purge.php', 'config.example.php']:
    shutil.copyfile(ROOT / 'hosting' / name, private / name)
(private / '.htaccess').write_text('Require all denied\n', encoding='utf-8')
for name in ['assets', 'documents']:
    shutil.copytree(ROOT / name, docs / name)
# Correct the site address in deployment copies while retaining supplied originals in Git.
for path in (docs / 'documents').glob('*.docx'):
    with zipfile.ZipFile(path) as archive:
        entries=[(item,archive.read(item.filename)) for item in archive.infolist()]
    with zipfile.ZipFile(path,'w',zipfile.ZIP_DEFLATED) as archive:
        for item,body in entries:
            if item.filename.endswith('.xml'):
                body=body.replace(b'http://www.vivastravel.ru',b'https://vivas-travel.ru').replace(b'https://www.vivastravel.ru',b'https://vivas-travel.ru')
            archive.writestr(item,body)
for name in ['style.css', 'updates.css', 'script.js', 'updates.js', 'site-config.js']:
    shutil.copyfile(ROOT / name, docs / name)
(docs / 'uploads').mkdir()
(docs / 'uploads' / '.htaccess').write_text('Options -Indexes\n<FilesMatch "\\.(?!jpg$|png$|webp$)">\nRequire all denied\n</FilesMatch>\n', encoding='utf-8')
catalog = {}
for path in sorted(ROOT.glob('*.html')):
    doc = html.document_fromstring(path.read_text(encoding='utf-8'))
    fields = {}
    def field(node, label, kind='text', attr=None):
        token = f'@@FIELD_{len(fields):03d}@@'
        original = escape(node.get(attr, ''), quote=True) if attr else escape(node.text or '', quote=False) + ''.join(etree.tostring(c, method='html', encoding='unicode') for c in node)
        value = node.get(attr, '') if attr else '\n\n'.join(filter(None, [(node.text or '').strip(), *[' '.join(c.text_content().split()) for c in node if isinstance(c.tag,str)]]))
        fields[token] = dict(label=label, kind=kind, value=value, original=original, paragraphs=node.tag=='div')
        if attr:
            node.set(attr, token)
        else:
            for child in list(node): node.remove(child)
            node.text = token
    title = doc.xpath('//main//h1/text()')
    if path.stem not in {'privacy', 'consent', 'cookies', 'terms'}:
        for node in doc.xpath('//main//h1'): field(node, 'Заголовок')
        for node in doc.xpath('//main//*[contains(concat(" ",normalize-space(@class)," ")," detail-lead ")]'): field(node, 'Вступление', 'area')
        for node in doc.xpath('//main//*[@id="price-title"] | //main//*[contains(concat(" ",normalize-space(@class)," ")," price-line ")]'): field(node, 'Цена')
        for node in doc.xpath('//main//section[contains(@class,"visa-price-panel")]//p'): field(node, 'Пояснение к цене', 'area')
        for node in doc.xpath('//main//details//div[contains(@class,"source-article")]'):
            downloads = ''.join(etree.tostring(a, method='html', encoding='unicode') for a in node.xpath('.//a[starts-with(@href,"documents/")]'))
            field(node, 'Документы и условия', 'area')
            fields[next(reversed(fields))]['downloads'] = downloads
        page_images=doc.xpath('//main//img[not(@alt="")]')
        # World had no photos before this release. Append its new fields after
        # existing text IDs so saved edits keep their original meaning.
        if path.stem!='world':
            for node in page_images: field(node, 'Фотография', 'image', 'src')
        for node in doc.xpath('//main//section[contains(@class,"detail-section")]//p | //main//section[contains(@class,"detail-section")]//li[not(.//a)] | //main//*[@id="about"]//p | //main//*[contains(concat(" ",normalize-space(@class)," ")," tour-card ")]//p | //main//*[contains(concat(" ",normalize-space(@class)," ")," tour-card ")]//h3/a | //main//*[contains(concat(" ",normalize-space(@class)," ")," tour-card ")]//h3[not(a)] | //main//*[contains(concat(" ",normalize-space(@class)," ")," tour-card ")]//*[contains(concat(" ",normalize-space(@class)," ")," price-value ")]'):
            if '@@FIELD_' not in ''.join(node.itertext()) and not node.xpath('.//a'):
                field(node, 'Текст страницы', 'area')
        if path.stem=='world':
            for node in page_images: field(node, 'Фотография', 'image', 'src')
    catalog[path.stem] = dict(title=' '.join(title) or ('Главная' if path.stem=='index' else path.stem), fields=fields)
    # Forms and analytics are enabled at request time, after host configuration.
    source = '<!doctype html>\n' + etree.tostring(doc, method='html', encoding='unicode')
    source=source.replace('http://www.vivastravel.ru','https://vivas-travel.ru').replace('https://www.vivastravel.ru','https://vivas-travel.ru')
    (private / 'templates' / path.name).write_text(source, encoding='utf-8')
(private / 'catalog.json').write_text(json.dumps(catalog,ensure_ascii=False,indent=2),encoding='utf-8')
(private / 'content.json').write_text('{}',encoding='utf-8')
print(f'Built {len(catalog)} pages, {sum(len(p["fields"]) for p in catalog.values())} editable fields at {target}')

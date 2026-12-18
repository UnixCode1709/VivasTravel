"""Independent content audit and live PHP regression checks using synthetic data."""
from pathlib import Path
import json, re, subprocess, sys, tempfile, time, urllib.request, urllib.parse, http.cookiejar, socket, shutil
from lxml import html

root=Path(__file__).resolve().parents[1]
php=Path(sys.argv[1]).resolve()
content=json.loads((root/'visa-content.json').read_text(encoding='utf-8'))
assert len(content)==36
errors=[]
for path in root.glob('*.html'):
    text=path.read_text(encoding='utf-8'); doc=html.fromstring(text)
    assert not re.search(r'порно|секс-русских|Ебака|casino',text,re.I),path.name
    forms=doc.xpath('//form[@id="bookingForm"]'); assert len(forms)==1,path.name
    consent=forms[0].xpath('.//input[@name="personalConsent"]')[0]
    assert 'required' in consent.attrib and 'checked' not in consent.attrib
    assert 'vivastravel@mail.ru' in text
    for value in doc.xpath('//@href|//@src'):
        parts=urllib.parse.urlsplit(value)
        if not parts.scheme and parts.path and not (root/urllib.parse.unquote(parts.path)).exists(): errors.append((path.name,value))
assert not errors,errors
assert content['spain']['price']=='7 000 ₽'
italy=html.fromstring((root/'italy.html').read_text(encoding='utf-8'))
assert len(italy.xpath('//div[@class="detail-lead"]/p'))>=4
for country in content:
    page=html.fromstring((root/(country+'.html')).read_text(encoding='utf-8'))
    assert page.xpath('//*[@id="price-title"]') and page.xpath('//details//div[@class="source-article"]'),country
css=(root/'updates.css').read_text(encoding='utf-8')
assert '#e6e6e6' in css and '.footer .social-links .text-button { font-weight:700' in css
config=(root/'site-config.js').read_text(encoding='utf-8')
assert '"metrikaId": null' in config
assert all(x in config for x in ['https://t.me/vivasTravel','https://max.ru/','https://yandex.ru/maps/','https://aviasales.tpo.li/'])
print('PASS A: 48 pages, 36 countries, local links, consent, Mail.ru, Italy paragraphs, Spain price, contacts, footer, deferred analytics.')

with tempfile.TemporaryDirectory(prefix='vivas-test-') as tmp:
    target=Path(tmp)/'site'
    subprocess.run([sys.executable,str(root/'hosting/build.py'),str(target)],check=True)
    docs=target/'docs'; private=target/'private'
    for p in list(docs.glob('*.php'))+list(private.glob('*.php')):
        subprocess.run([str(php),'-l',str(p)],check=True,capture_output=True)
    password='Synthetic-test-password-2026'
    digest=subprocess.check_output([str(php),'-r',"echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);"],input=password.encode()).decode()
    config_path=private/'config.php'
    config_path.write_text("<?php return ['admin_password_hash'=>'"+digest+"','applications_enabled'=>true,'retention_days'=>30,'notification_to'=>'test@example.invalid','notification_from'=>'test@example.invalid','public_url'=>'https://example.invalid','metrika_id'=>''];",encoding='utf-8')
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0)); port=sock.getsockname()[1]
    base=f'http://127.0.0.1:{port}/'
    # Mail may only contact a closed loopback port, never a real recipient.
    log=open(Path(tmp)/'server.log','w')
    server=subprocess.Popen([str(php),'-d','SMTP=127.0.0.1','-d','smtp_port=1','-d',f'session.save_path={tmp}','-d',f'upload_tmp_dir={tmp}','-S',f'127.0.0.1:{port}',str(root/'hosting/local-router.php')],cwd=docs,stdout=log,stderr=log)
    opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    def request(path, data=None, headers=None):
        if isinstance(data,dict): data=urllib.parse.urlencode(data).encode()
        try:
            with opener.open(urllib.request.Request(base+path,data=data,headers=headers or {}),timeout=10) as response: return response.status,response.read().decode()
        except urllib.error.HTTPError as ex: return ex.code,ex.read().decode()
    def field(page,name): return html.fromstring(page).xpath('//input[@name="'+name+'"]/@value')[0]
    try:
        for attempt in range(30):
            try: status,page=request('italy.html'); break
            except OSError: time.sleep(.1)
        assert status==200 and '@@FIELD_' not in page
        for path in root.glob('*.html'):
            code,rendered=request(path.name)
            assert code==200 and '@@FIELD_' not in rendered,path.name
        assert request('private/config.php')[0]==403
        assert 'action="application.php"' in page and 'Подготовить письмо</button>' not in page
        assert 'Проверьте его и нажмите' not in page
        csrf=field(page,'csrf'); nonce=field(page,'request_id')
        assert request('editor.php')[0]==200
        post=dict(csrf=csrf,request_id=nonce,name='Тест',phone='+79990000000',email='test@example.invalid',direction='Италия',message='<script>alert(1)</script>',personalConsent='on',website='')
        assert request('application.php',post|{'csrf':'bad'})[0]==403
        assert request('application.php',post|{'personalConsent':''})[0]==422
        assert request('application.php',post|{'email':'bad'})[0]==422
        assert request('application.php',post|{'website':'spam'})[0]==400
        status,body=request('application.php',post); response=json.loads(body); assert status==200 and response['accepted']
        retry=json.loads(request('application.php',post)[1]); assert retry['reference']==response['reference']
        assert len(json.loads((private/'applications.json').read_text(encoding='utf-8')))==1
        assert 'test@example.invalid' not in request('editor.php?view=inbox')[1]
        assert request('editor.php',dict(csrf=csrf,action='save'))[0]==200
        status,editor=request('editor.php',dict(csrf=csrf,action='login',password=password)); assert 'Входящие заявки' in editor
        csrf=field(editor,'csrf')
        status,inbox=request('editor.php?view=inbox'); assert '&lt;script&gt;' in inbox and '<script>alert' not in inbox
        catalog=json.loads((private/'catalog.json').read_text(encoding='utf-8'))
        assert all(slug in catalog for slug in content)
        assert all(catalog[s]['fields'] for s in ['index','golden-ring','italy-tour','uae-tour','korea'])
        _,editor=request('editor.php?page=italy'); csrf=field(editor,'csrf')
        rev=field(editor,'revision')
        fields=catalog['italy']['fields']; values={k:v['value'] for k,v in fields.items() if v['kind']!='image'}
        price=next(k for k,v in fields.items() if v['label']=='Цена')
        intro=next(k for k,v in fields.items() if v['label']=='Вступление')
        values[price]='9 999 ₽'; values[intro]='Первый абзац\n\n<script>Безопасный текст</script>'
        status,saved=request('editor.php?page=italy',values|dict(csrf=csrf,action='save',revision=rev)); assert 'Сохранено.' in saved
        stale=request('editor.php?page=italy',values|dict(csrf=csrf,action='save',revision=rev))[1]
        assert 'в другом окне' in stale
        rev=field(saved,'revision')
        rendered=request('italy.html')[1]; assert '9 999 ₽' in rendered and '&lt;script&gt;' in rendered
        assert '9 999 ₽' in request('schengen.html')[1]
        # A following full country catalogue must not change another card's price.
        schengen_doc=html.fromstring(request('schengen.html')[1])
        hungary_card=schengen_doc.xpath('//*[contains(concat(" ",normalize-space(@class)," ")," visa-card ")][.//h3/a[@href="hungary.html"]]')[0]
        assert '9 999 ₽' not in hungary_card.text_content()
        # A document edit must retain questionnaire downloads.
        docskey=next(k for k,v in fields.items() if v['label']=='Документы и условия')
        values[docskey]='Паспорт\n\nФотография'
        _,saved=request('editor.php?page=italy',values|dict(csrf=csrf,action='save',revision=rev))
        rev=field(saved,'revision')
        assert 'documents/questionnaires/' in request('italy.html')[1]
        imagekey=next(k for k,v in fields.items() if v['kind']=='image')
        import base64
        png=base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')
        boundary='vivas-test-boundary'
        body=b''
        for key,value in (values|dict(csrf=csrf,action='save',revision=rev)).items():
            body+=f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode()
        body+=f'--{boundary}\r\nContent-Disposition: form-data; name="{imagekey}"; filename="photo.png"\r\nContent-Type: image/png\r\n\r\n'.encode()+png+f'\r\n--{boundary}--\r\n'.encode()
        status,saved=request('editor.php?page=italy',body,{'Content-Type':'multipart/form-data; boundary='+boundary})
        assert 'Сохранено.' in saved
        assert len(list((docs/'uploads').glob('*.png')))==1
        assert 'uploads/' in request('italy.html')[1]
        # Reject executable uploads, even when the file name claims to be an image.
        badbody=body.replace(png,b'<?php echo 123; ?>')
        assert 'Выберите JPG' in request('editor.php?page=italy',badbody,{'Content-Type':'multipart/form-data; boundary='+boundary})[1]
        assert len(list((docs/'uploads').glob('*.png')))==1
        disabled=config_path.read_text(encoding='utf-8').replace("'applications_enabled'=>true","'applications_enabled'=>false")
        config_path.write_text(disabled,encoding='utf-8')
        assert 'action="application.php"' not in request('italy.html')[1]
        assert request('application.php',post)[0]==503
        config_path.write_text('<?php return [];',encoding='utf-8')
        assert request('editor.php')[0]==503
    finally:
        server.terminate();server.wait(timeout=10);log.close()
print('PASS B: PHP syntax, sessions, CSRF, validation, duplicate submission, private inbox, safe editorial saves, synchronized prices, questionnaires.')

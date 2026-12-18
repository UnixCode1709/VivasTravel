"""Synthetic local-only tests for single-owner setup and agreed retention."""
from pathlib import Path
import tempfile,subprocess,sys,socket,time,json,hashlib,secrets,urllib.request,urllib.error,urllib.parse,http.cookiejar,datetime
from lxml import html
root=Path(__file__).resolve().parents[1]
php=Path(sys.argv[1]).resolve()
with tempfile.TemporaryDirectory(prefix='setup-qa-',dir=root/'release') as tmp:
    tmp=Path(tmp); site=tmp/'site'
    subprocess.run([sys.executable,str(root/'hosting/build.py'),str(site)],check=True)
    private=site/'private';docs=site/'docs'
    token=secrets.token_urlsafe(32)
    state={'token_hash':hashlib.sha256(token.encode()).hexdigest(),'expires':int(time.time())+600}
    (private/'editor-setup.json').write_text(json.dumps(state),encoding='utf-8')
    for path in [*docs.glob('*.php'),*private.glob('*.php')]:
        subprocess.run([str(php),'-l',str(path)],check=True,capture_output=True)
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    log=open(tmp/'server.log','w')
    server=subprocess.Popen([str(php),'-d',f'session.save_path={tmp}','-d',f'upload_tmp_dir={tmp}','-S',f'127.0.0.1:{port}',str(root/'hosting/local-router.php')],cwd=docs,stdout=log,stderr=log)
    opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    def request(path,data=None):
        if data is not None:data=urllib.parse.urlencode(data).encode()
        try:
            with opener.open(urllib.request.Request(f'http://127.0.0.1:{port}/'+path,data=data),timeout=10) as r:return r.status,r.read().decode()
        except urllib.error.HTTPError as ex:return ex.code,ex.read().decode()
    def field(page,name):return html.fromstring(page).xpath('//input[@name=$name]/@value',name=name)[0]
    try:
        for _ in range(30):
            try: status,page=request('editor-setup.php?token='+token);break
            except OSError:time.sleep(.1)
        assert status==200
        assert request('editor-setup.php?token=wrong')[0]==404
        assert request('editor.php')[0]==503
        csrf=field(page,'csrf')
        base={'token':token,'csrf':csrf,'password':'Synthetic-owner-password-2026','confirmation':'Synthetic-owner-password-2026'}
        assert 'Обновите' in request('editor-setup.php',base|{'csrf':'bad'})[1]
        assert 'не менее 12' in request('editor-setup.php',base|{'password':'short','confirmation':'short'})[1]
        assert 'не совпадают' in request('editor-setup.php',base|{'confirmation':'Different-password-2026'})[1]
        assert not (private/'config.php').exists()
        state['expires']=int(time.time())-1
        (private/'editor-setup.json').write_text(json.dumps(state),encoding='utf-8')
        assert request('editor-setup.php?token='+token)[0]==404
        state['expires']=int(time.time())+600
        (private/'editor-setup.json').write_text(json.dumps(state),encoding='utf-8')
        status,editor=request('editor-setup.php',base)
        assert status==200 and 'Входящие заявки' in editor
        config=(private/'config.php').read_text(encoding='utf-8')
        assert 'Synthetic-owner-password' not in config and "'retention_days' => 365" in config and "'retention_basis' => 'closed'" in config
        assert request('editor-setup.php?token='+token)[0]==404
        assert json.loads((private/'editor-setup.json').read_text())=={'used':True}
        assert 'action="application.php"' not in request('italy.html')[1]
        now=datetime.datetime.now(datetime.timezone.utc)
        def date(days):return (now-datetime.timedelta(days=days)).isoformat()
        def row(ref,age,closed=None):
            value={'reference':ref,'created':date(age),'name':'Synthetic','phone':'+79990000000','email':'qa@example.invalid','direction':'Test','message':''}
            if closed is not None:value['closed_at']=date(closed)
            return value
        rows={'pending':row('AAAAAAAAAAAA',500),'expired':row('BBBBBBBBBBBB',700,400),'recent':row('CCCCCCCCCCCC',500,100)}
        (private/'applications.json').write_text(json.dumps(rows),encoding='utf-8')
        inbox=request('editor.php?view=inbox')[1]
        csrf=field(inbox,'csrf')
        assert 'Статус заявки сохранён' in request('editor.php?view=inbox',{'csrf':csrf,'action':'close-request','reference':'AAAAAAAAAAAA'})[1]
        assert 'closed_at' in json.loads((private/'applications.json').read_text())['pending']
        request('editor.php?view=inbox',{'csrf':csrf,'action':'reopen-request','reference':'AAAAAAAAAAAA'})
        assert 'closed_at' not in json.loads((private/'applications.json').read_text())['pending']
        subprocess.run([str(php),str(private/'purge.php')],check=True,capture_output=True)
        retained=json.loads((private/'applications.json').read_text())
        assert set(retained)=={'pending','recent'},retained
        assert request('private/config.php')[0]==403
        print('PASS: setup token, expiry, CSRF, password checks, single account, hashed password, auto-login, close/reopen, retention after closure; notifications remain disabled.')
    finally:
        server.terminate();server.wait(timeout=10);log.close()

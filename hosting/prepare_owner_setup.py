"""Prepare a short-lived single-owner setup link in an ignored deployment folder.

Run only when ready to deploy. Upload editor-setup.json next to runtime.php,
outside docs. The owner must open the link and choose the password themselves.
"""
from pathlib import Path
import sys,secrets,json,time,hashlib
root=Path(__file__).resolve().parents[1]
bundle=Path(sys.argv[1]).resolve()
if root/'release' not in bundle.parents or not (bundle/'private/runtime.php').exists():
    raise SystemExit('Choose a generated bundle under release/.')
if (bundle/'private/config.php').exists():
    raise SystemExit('A configured bundle must not be re-initialized.')
token=secrets.token_urlsafe(32)
state={'token_hash':hashlib.sha256(token.encode()).hexdigest(),'expires':int(time.time())+48*3600}
(bundle/'private/editor-setup.json').write_text(json.dumps(state),encoding='utf-8')
link='https://vivas-travel.ru/editor-setup.php?token='+token
(bundle/'owner-setup-link.txt').write_text(link+'\n',encoding='utf-8')
print('Short-lived owner setup prepared. Link saved in the local bundle; never upload owner-setup-link.txt to docs or Git.')

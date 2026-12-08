"""Issue a domain certificate using HTTP-01; keep all keys outside Git in tools/acme.

Run prepare only after the owner accepts the current CA subscriber agreement.
Upload challenge.zip to the hosting site's root and extract, then run finish.
Never upload account-key.pem or state.json to the public site.
"""
from pathlib import Path
import argparse, datetime, json, zipfile
from acme import client, messages, challenges
from josepy import JWKRSA
from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import rsa
from cryptography.x509.oid import NameOID

ROOT = Path(__file__).resolve().parents[1]
DEST = ROOT / 'tools' / 'acme'
DIRECTORY = 'https://acme-v02.api.letsencrypt.org/directory'
DOMAINS = ['vivas-travel.ru', 'www.vivas-travel.ru']

def keyfile(name):
    path = DEST / name
    if path.exists():
        return serialization.load_pem_private_key(path.read_bytes(), password=None)
    key = rsa.generate_private_key(public_exponent=65537, key_size=3072)
    path.write_bytes(key.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.TraditionalOpenSSL, serialization.NoEncryption()))
    return key

def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('action', choices=['prepare', 'finish'])
    parser.add_argument('--accept-terms', action='store_true')
    args = parser.parse_args()
    if args.action == 'prepare' and not args.accept_terms:
        raise SystemExit('Explicit owner approval of CA terms is required.')
    DEST.mkdir(parents=True, exist_ok=True)
    account_key = JWKRSA(key=keyfile('account-key.pem'))
    net = client.ClientNetwork(account_key, user_agent='VivasTravel-deployment/1.0', timeout=30)
    directory = client.ClientV2.get_directory(DIRECTORY, net)
    acme = client.ClientV2(directory, net)
    statepath = DEST / 'state.json'
    if args.action == 'prepare':
        if statepath.exists():
            raise SystemExit('Existing order state found; do not create a duplicate order.')
        print('CA subscriber agreement:', directory.meta.terms_of_service)
        registration = acme.new_account(messages.NewRegistration.from_data(email='vivastravel@mail.ru', terms_of_service_agreed=True))
        cert_key = keyfile('private-key.pem')
        csr = x509.CertificateSigningRequestBuilder().subject_name(x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, DOMAINS[0])])).add_extension(x509.SubjectAlternativeName([x509.DNSName(d) for d in DOMAINS]), critical=False).sign(cert_key, hashes.SHA256()).public_bytes(serialization.Encoding.PEM)
        order = acme.new_order(csr)
        statepath.write_text(json.dumps({'registration':registration.to_json(), 'order':order.to_json()}), encoding='utf-8')
        with zipfile.ZipFile(DEST / 'challenge.zip', 'w', zipfile.ZIP_DEFLATED) as archive:
            for auth in order.authorizations:
                challenge = next(c for c in auth.body.challenges if isinstance(c.chall, challenges.HTTP01))
                response, validation = challenge.chall.response_and_validation(account_key)
                path = challenge.chall.path.lstrip('/')
                archive.writestr('docs/' + path, validation)
                print('HTTP challenge ready:', auth.body.identifier.value, path)
        print('Upload and extract tools/acme/challenge.zip into the site root.')
    else:
        state = json.loads(statepath.read_text(encoding='utf-8'))
        net.account = messages.RegistrationResource.from_json(state['registration'])
        order = messages.OrderResource.from_json(state['order'])
        for auth in order.authorizations:
            challenge = next(c for c in auth.body.challenges if isinstance(c.chall, challenges.HTTP01))
            acme.answer_challenge(challenge, challenge.chall.response(account_key))
        final = acme.poll_and_finalize(order, deadline=datetime.datetime.now() + datetime.timedelta(seconds=90))
        (DEST / 'fullchain.pem').write_text(final.fullchain_pem, encoding='ascii')
        certificates = x509.load_pem_x509_certificates(final.fullchain_pem.encode())
        (DEST / 'certificate.pem').write_bytes(certificates[0].public_bytes(serialization.Encoding.PEM))
        (DEST / 'chain.pem').write_bytes(b''.join(c.public_bytes(serialization.Encoding.PEM) for c in certificates[1:]))
        print('Issued:', certificates[0].subject.rfc4514_string())
        print('Expires:', certificates[0].not_valid_after_utc.isoformat())
        print('Certificate files saved in tools/acme; private key must stay private.')

if __name__ == '__main__':
    main()

# SPDX-License-Identifier: GPL-3.0-or-later
"""Exercise the generated Portainer stack with a disposable database and local HTTPS origin."""
from contextlib import ExitStack
import hashlib
import json
import os
from pathlib import Path
import secrets
import subprocess
import sys
import tempfile
import time

archive = Path(sys.argv[1]).resolve()
digest = hashlib.sha256(archive.read_bytes()).hexdigest()
upstream = Path(os.environ.get('ROUNDCUBE_DIR', '../roundcubemail')).resolve()
project = 'mp-bundle-' + secrets.token_hex(6)
with tempfile.TemporaryDirectory() as folder, ExitStack() as stack:
    base = Path(folder)
    site = base / 'site'
    site.mkdir()
    (site / 'custom.php').write_text("<?php $config['product_name']='Test mailbox';")
    env = {k: os.environ[k] for k in ('PATH', 'HOME', 'DOCKER_HOST', 'XDG_RUNTIME_DIR') if k in os.environ}
    env.update(COMPOSE_PROJECT_NAME=project, MP_SITE_CONFIG=str(site), MAILBOX_FORMAT='email',
               DATABASE_VOLUME=project, POSTGRES_USER='testowner', POSTGRES_PASSWORD=secrets.token_hex(),
               MP_WEB_HOST='webmail.example.org', MP_MAIL_HOST='mail.example.org',
               MP_CERT_NAME='test', EDGE_IP='192.0.2.10', RC_APACHE_TAG=os.getenv('RC_APACHE_TAG', '1.7.7-apache'))

    def run(*args, **kwargs):
        return subprocess.check_output(args, cwd=base, env=env, text=True, **kwargs).strip()

    def compose(*args, **kwargs):
        return run('docker', 'compose', *args, **kwargs)

    model = json.loads(compose('-f', str(archive.parent / 'stack.yaml'), 'config', '--format', 'json'))
    services = model['services']
    assert model['volumes']['roundcube-db']['external']
    assert model['volumes']['roundcube-db']['name'] == project
    assert model['networks']['private']['internal'] and model['networks']['common_network']['external']
    payload = 'payload_' + digest[:16]
    for name, service in services.items():
        assert 'build' not in service and not service.get('ports')
        assert ('common_network' in service['networks']) == (name == 'gateway')
        assert ('VIRTUAL_HOST' in service.get('environment', {})) == (name == 'gateway')
        if name in ('web', 'cleanup', 'admin', 'install'):
            assert service['image'] == 'roundcube/roundcubemail:' + env['RC_APACHE_TAG']
        if name not in ('provision', 'roundcubedb'):
            assert env['POSTGRES_PASSWORD'] not in json.dumps(service)
        if name not in ('roundcubedb', 'cache'):
            mounted = {mount['source']: mount for mount in service['volumes']}
            assert bool(mounted[payload].get('read_only')) == (name != 'install')
            if name in ('web', 'admin', 'cleanup'):
                keys = {'cleanup': 'worker_keys'}.get(name, name + '_keys')
                assert mounted[keys]['read_only']
                assert not (set(mounted) & {'web_keys', 'worker_keys', 'admin_keys'} - {keys})
    print('PASS official images, independent roles, verified volume and proxy isolation', flush=True)

    # Replace every external resource before starting any containers.
    for i, key in enumerate(model['networks']):
        model['networks'][key] = {'internal': True, 'ipam': {
            'config': [{'subnet': f'10.226.118.{16*i}/28'}]}}
    model['volumes'] = {k: {} for k in model['volumes'] if k != 'roundcube-db'}
    db = services['roundcubedb']
    db['volumes'] = []
    db['tmpfs'] = ['/var/lib/postgresql/data']
    db.pop('entrypoint')  # Only this ephemeral test database may start empty.
    for svc in services.values():
        svc.pop('restart', None)
    nginx = services['gateway']['image']
    services['edge'] = dict(image=nginx, networks=['common_network'], entrypoint=['sleep', 'infinity'])
    run('openssl','req','-x509','-nodes','-newkey','rsa:2048','-days','1','-subj','/CN=assets',
        '-addext','subjectAltName=DNS:assets','-keyout','key','-out','cert',stderr=subprocess.DEVNULL)
    (base / 'assets.conf').write_text('server { listen 443 ssl; ssl_certificate /cert; ssl_certificate_key /key; '
                                      'location / { root /var/www; } }')
    assets = base / 'assets'
    assets.mkdir()
    script = services['install']['entrypoint'][-1]
    url = next(word for word in script.split() if word.startswith('https://github.com/'))
    assert url.endswith('/' + archive.name) and digest in script
    fixture = assets / url.removeprefix('https://github.com/')
    fixture.parent.mkdir(parents=True)
    fixture.write_bytes(b'not a trusted release')
    for path in (assets, *assets.rglob('*')):
        path.chmod(0o755 if path.is_dir() else 0o644)
    services['assets'] = dict(image=nginx, networks=['download'], volumes=[
        f'{base}/key:/key:ro', f'{base}/cert:/cert:ro', f'{assets}:/var/www:ro',
        f'{base}/assets.conf:/etc/nginx/conf.d/default.conf:ro'])
    install = services['install']
    install['volumes'].append(f'{base}/cert:/cert:ro')
    install['environment'] = {'CURL_CA_BUNDLE': '/cert'}
    install['entrypoint'][-1] = script.replace('https://github.com/', 'https://assets/')
    config = base / 'isolated.json'
    env['COMPOSE_FILE'] = str(config)
    config.write_text(json.dumps(model))
    stack.callback(compose, 'down', '--volumes', '--remove-orphans')
    compose('up', '-d', '--wait', 'roundcubedb', 'edge', 'assets')
    edge = compose('exec', '-T', 'edge', 'hostname', '-i').split()[0]
    services['gateway']['environment']['EDGE_IP'] = edge
    config.write_text(json.dumps(model))

    def sql(data):
        return compose('exec', '-T', 'roundcubedb', 'psql', '-XAtq', '-v', 'ON_ERROR_STOP=1',
                       '-U', 'testowner', '-d', 'roundcube', input=data)

    sql(run('git', '-C', str(upstream), 'show', '1.7.7:SQL/postgres.initial.sql'))
    sql("INSERT INTO users(username,mail_host) VALUES ('lee@example.org','mail.example.org');")
    try:
        compose('run', '--rm', '--no-deps', '-T', 'install', stderr=subprocess.STDOUT)
        raise AssertionError('bad archive accepted')
    except subprocess.CalledProcessError as e:
        assert 'FAILED' in e.output, e.output
    fixture.write_bytes(archive.read_bytes())
    compose('up', '-d', 'web', 'admin', 'cleanup', 'gateway')
    compose('stop', 'assets')
    compose('start', 'install')
    compose('wait', 'install')
    assert compose('ps', '-a', '--format', '{{.ExitCode}}', 'install') == '0'
    print('PASS corrupt download rejected, verified HTTPS install and offline reuse', flush=True)
    request = ['exec', '-T', 'edge', 'curl', '--max-time', '5', '-s', '-H', 'Host: webmail.example.org',
               '-H', 'X-Real-IP: 192.0.2.100', 'http://gateway/']
    https = ['-H', 'X-Forwarded-Proto: https']
    for attempt in range(60):
        try:
            if 'id="mp-sign"' in compose(*request, *https):
                break
        except subprocess.CalledProcessError:
            pass
        time.sleep(1)
    else:
        raise RuntimeError('No passkey sign-in through the trusted test proxy')
    assert compose(*request, '-o', '/dev/null', '-w', '%{http_code}') == '403'
    compose('exec', '-T', 'web', 'php', 'plugins/passkeys/bin/passkeys.php', 'check-identities')
    compose('exec', '-T', 'admin', 'passkeys', 'enroll', 'lee@example.org')
    compose('exec', '-T', 'cleanup', 'php', 'passkeys/bin/passkeys.php', 'cleanup')
    keys = ['exec', '-T', 'web', 'sha256sum', '/run/secrets/wrapping_key', '/run/secrets/session_key']
    before = compose(*keys)
    compose('run', '--rm', '--no-deps', '-T', 'provision')
    assert compose(*keys) == before and sql('SELECT generation FROM mp_account') == '1'
    assert sql('SELECT count(*) FROM users') == '1'
    print('PASS gateway, grants, invitation, cleanup and repeat provisioning preserve keys and profiles', flush=True)
    compose('restart', 'web')
    for attempt in range(45):
        try:
            if 'id="mp-sign"' in compose(*request, *https):
                break
        except subprocess.CalledProcessError:
            pass
        time.sleep(1)
    else:
        print(compose('logs','--tail','20','web'))
        raise RuntimeError('Official image failed to restart')
    print('PASS official entrypoint restart without release server', flush=True)
    compose('exec', '-T', 'web', 'mv', 'plugins/passkeys/passkeys.php', '/tmp/plugin-off')
    assert compose(*request, *https, '-o', '/dev/null', '-w', '%{http_code}').startswith(('4','5'))
    print('PASS missing plugin denies access', flush=True)

    # Only the disposable stack is affected. Losing a key must not create a replacement.
    compose('run', '--rm', '--no-deps', '-T', '--entrypoint', 'mv', 'provision',
            '/keys/web/wrapping_key', '/keys/web/saved')
    try:
        compose('run', '--rm', '--no-deps', '-T', 'provision', stderr=subprocess.STDOUT)
        raise AssertionError('provisioned over a lost wrapping key')
    except subprocess.CalledProcessError as e:
        assert 'Missing or invalid web/wrapping_key' in e.output, e.output
    print('PASS refuses to regenerate a missing key for an enrolled site')

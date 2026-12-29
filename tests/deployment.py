# SPDX-License-Identifier: GPL-3.0-or-later
"""Exercise a locally produced deployment bundle without mail, published ports or site data."""
import json
import os
from pathlib import Path
import secrets
import subprocess
import sys
import tarfile
import tempfile
import time

from contextlib import ExitStack

archive = Path(sys.argv[1])
upstream = Path(os.environ.get('ROUNDCUBE_DIR', '../roundcubemail')).resolve()
image = 'mp-greenmail-web:latest'
project = 'mp-bundle-' + secrets.token_hex(6)
with tempfile.TemporaryDirectory() as folder, ExitStack() as stack:
    base = Path(folder)
    with tarfile.open(archive) as package:
        package.extractall(base, filter='data')
    root, = base.iterdir()
    deploy = root / 'deploy'
    tag, commit, ref = (root / 'RELEASE').read_text().splitlines()
    assert root.name == 'passkeys-' + tag
    assert commit == subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
    assert not (deploy / 'secrets').exists() and not (deploy / '.env').exists()
    assert not (deploy / 'compose.override.yaml').exists()
    site = base / 'site'
    site.mkdir()
    (site / 'zz-passkeys.php').touch()
    private = base / 'private'
    env = {k: os.environ[k] for k in ('PATH', 'HOME', 'DOCKER_HOST', 'XDG_RUNTIME_DIR') if k in os.environ}
    env.update(COMPOSE_PROJECT_NAME=project, MP_DEPLOY_DIR=str(deploy), MP_SECRET_DIR=str(private),
               MP_SITE_CONFIG=str(site), MAILBOX_FORMAT='email', DATABASE_VOLUME=project,
               MP_WEB_HOST='webmail.example.org', MP_MAIL_HOST='mail.example.org',
               MP_CERT_NAME='test', EDGE_IP='192.0.2.10')

    def run(*args, **kwargs):
        return subprocess.check_output(args, cwd=deploy, env=env, text=True, **kwargs).strip()

    def compose(*args, **kwargs):
        return run('docker', 'compose', *args, **kwargs)

    model = json.loads(compose('--profile', 'admin', 'config', '--format', 'json'))
    services = model['services']
    assert model['volumes']['roundcube-db']['external']
    assert model['volumes']['roundcube-db']['name'] == project
    assert model['networks']['private']['internal']
    assert model['networks']['common_network']['external']
    for name, service in services.items():
        assert '@sha256:' in service['image'] and 'build' not in service and not service.get('ports')
        assert ('common_network' in service['networks']) == (name == 'gateway')
        assert ('VIRTUAL_HOST' in service.get('environment', {})) == (name == 'gateway')
        if name in ('web', 'cleanup', 'admin'):
            assert service['image'] == ref
            service['image'] = image
    print('PASS digest-pinned deployment, external database volume and gateway isolation', flush=True)

    # Replace all networks and storage before starting any service.
    for i, key in enumerate(model['networks']):
        model['networks'][key] = {'internal': True, 'ipam': {
            'config': [{'subnet': f'10.226.118.{16*i}/28'}]}}
    model['volumes'] = {}
    db = services['roundcubedb']
    db['volumes'] = []
    db['tmpfs'] = ['/var/lib/postgresql/data']
    for svc in services.values():
        svc.pop('restart', None)
    services['edge'] = dict(image=services['gateway']['image'], networks=['common_network'],
                            entrypoint=['sleep', 'infinity'])
    config = base / 'isolated.json'
    env['COMPOSE_FILE'] = str(config)
    config.write_text(json.dumps(model))
    run('./create-secrets.sh')
    (private / 'db-user').write_text('postgres')
    for name in ('db-password', 'wrapping-key', 'session-key'):
        (private / name).write_text(secrets.token_hex(32))
    stack.callback(compose, 'down', '--volumes', '--remove-orphans')
    compose('up', '-d', 'roundcubedb', 'edge')
    edge = compose('exec', '-T', 'edge', 'hostname', '-i').split()[0]
    services['gateway']['environment']['EDGE_IP'] = edge
    config.write_text(json.dumps(model))
    dbexec = ['exec', '-T', 'roundcubedb']
    for attempt in range(45):
        try:
            compose(*dbexec, 'pg_isready', '-h', '127.0.0.1', '-U', 'postgres')
            break
        except subprocess.CalledProcessError:
            time.sleep(1)
    else:
        raise RuntimeError('Test database not ready')

    def sql(data):
        compose(*dbexec, 'psql', '-Xq', '-v', 'ON_ERROR_STOP=1', '-U', 'postgres', '-d', 'roundcube', input=data)

    sql(run('git', '-C', str(upstream), 'show', '1.7.7:SQL/postgres.initial.sql'))
    sql((root / 'schema.sql').read_text())
    run('./provision.sh')
    sql((root / 'tests/permissions.sql').read_text())
    compose('up', '-d', 'web', 'cleanup', 'gateway')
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
    compose('run', '--rm', '-T', '--no-deps', 'admin', 'enroll', 'lee@example.org')
    compose('exec', '-T', 'cleanup', 'php', 'plugins/passkeys/bin/passkeys.php', 'cleanup')
    print('PASS proxy, sign-in, database grants, identity check, invitation and cleanup', flush=True)

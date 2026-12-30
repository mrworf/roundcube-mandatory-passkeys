#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-or-later
"""Package the startup hooks, plugin and provisioning files. Never package Roundcube."""
import argparse
import gzip
import io
import re
import tarfile

from release import ROOT, command, members, revision, sha, verify

# Source and destination paths are deliberately explicit. No site files or secrets.
FILES = {
    'deploy/install-web.sh': 'pre-setup/20-install',
    'deploy/prepare-web.sh': 'pre-setup/10-password',
    'deploy/protect-web.sh': 'post-setup/90-check',
    'deploy/proxy.template': 'nginx/default.conf.template',
    'deploy/bootstrap.sh': 'bootstrap.sh',
    'deploy/admin.sh': 'admin.sh',
    'deploy/roles.sql': 'roles.sql',
    'schema.sql': 'schema.sql',
    'tests/permissions.sql': 'permissions.sql',
    'LICENSE': 'LICENSE',
    **{'deploy/' + name: name for name in (
        'check-version.php', 'check.php', 'guard.conf', 'config.php',
        'database.php', 'settings.php', 'host.php')},
}


def payload(plugin, commit=None):
    files = {'passkeys/' + path: data for path, data in plugin.items()}
    if commit:
        sources = members(command('git', 'archive', commit, '--', *FILES), '')
    else:
        sources = {name: (ROOT / name).read_bytes() for name in FILES}
    files.update({dest: sources[src] for src, dest in FILES.items()})
    return files


def encode(files):
    stream = io.BytesIO()
    with tarfile.open(fileobj=stream, mode='w') as package:
        for path, data in sorted(files.items()):
            info = tarfile.TarInfo(path)
            info.size = len(data)
            if path.startswith(('pre-setup/', 'post-setup/')):
                info.mode = 0o755
            package.addfile(info, io.BytesIO(data))
    return gzip.compress(stream.getvalue(), mtime=0)


def bundle(version, check=False):
    if not re.fullmatch(r'v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)', version):
        raise ValueError('Expected a release tag like v1.2.3')
    commit = revision()
    dist = ROOT / 'dist'
    plugin = dist / f'passkeys-{commit}.tar.gz'
    verify(plugin, commit)
    files = payload(members(gzip.decompress(plugin.read_bytes()), 'passkeys/', commit), commit)
    files['RELEASE'] = f'{version}\n{commit}\n'.encode()
    path = dist / f'passkeys-{version}-deploy.tar.gz'
    if check:
        # The publishing runner may use a different zlib version.
        data = path.read_bytes()
        if gzip.decompress(data) != gzip.decompress(encode(files)):
            raise ValueError('Deployment bundle differs from the verified plugin and hooks')
    else:
        data = encode(files)
        path.write_bytes(data)
    template = command('git', 'show', commit + ':deploy/compose.yaml').decode()
    digest = sha(data)
    stack = template.replace('RELEASE_TAG', version).replace('RELEASE_SHA256', digest)
    stack = stack.replace('release_payload', 'payload_' + digest[:16])
    target = dist / 'stack.yaml'
    if check:
        if target.read_text() != stack:
            raise ValueError('Stack does not match the deployment bundle')
    else:
        target.write_text(stack)
    print(path)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('version')
    parser.add_argument('--check', action='store_true')
    args = parser.parse_args()
    bundle(args.version, args.check)

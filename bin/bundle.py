#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-or-later
"""Create the deployment bundle from a clean release commit and a GHCR digest."""
import argparse
import io
import re
import tarfile

from release import ROOT, command, revision

# Include only reviewed inputs. Never walk local configuration or secret directories.
FILES = (
    'LICENSE', 'schema.sql', 'migrations/002.sql', 'tests/permissions.sql',
    'docs/OPERATIONS.md', 'docs/PORTAINER.md', 'docs/USERS.md', 'docs/screenshots',
    'docs/SECURITY.md', 'docs/REVIEW.md',
    'deploy/compose.yaml', 'deploy/config.php', 'deploy/settings.php',
    'deploy/proxy.template', 'deploy/portainer.env.example', 'deploy/roles.sql',
    'deploy/create-secrets.sh', 'deploy/provision.sh',
)


def bundle(version, image):
    if not re.fullmatch(r'v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)', version):
        raise ValueError('Expected a release tag like v1.2.3')
    if not re.fullmatch(r'ghcr\.io/[a-z0-9_.-]+/[a-z0-9_.-]+@sha256:[a-f0-9]{64}', image):
        raise ValueError('Expected a GHCR image pinned by digest')
    commit = revision()
    files = command('git', 'archive', commit, '--', *FILES)
    prefix = 'passkeys-' + version
    output = ROOT / 'dist' / f'{prefix}-deploy.tar.gz'
    output.parent.mkdir(exist_ok=True)
    with tarfile.open(fileobj=io.BytesIO(files)) as source, tarfile.open(output, 'w:gz') as dest:
        for entry in source:
            if entry.isdir():
                continue
            if not entry.isfile():
                raise ValueError('Unexpected deployment file')
            data = source.extractfile(entry).read()
            if entry.name == 'deploy/compose.yaml':
                text = data.decode()
                # Portainer owns the project name and resolves mounts on the Docker host.
                for key, value in (
                    ('name: mandatory-webmail\n', ''),
                    ('mandatory-webmail:1.7.7', image),
                    ('MP_DEPLOY_DIR:-.', 'MP_DEPLOY_DIR:?Set the release directory'),
                    ('MP_SECRET_DIR:-./secrets', 'MP_SECRET_DIR:?Set the secrets directory'),
                ):
                    if key not in text:
                        raise ValueError('Missing Compose template field ' + key)
                    text = text.replace(key, value)
                data = text.encode()
            info = tarfile.TarInfo(f'{prefix}/{entry.name}')
            info.mode = 0o755 if entry.mode & 0o111 else 0o644
            info.size = len(data)
            dest.addfile(info, io.BytesIO(data))
        data = f'{version}\n{commit}\n{image}\n'.encode()
        info = tarfile.TarInfo(f'{prefix}/RELEASE')
        info.size = len(data)
        dest.addfile(info, io.BytesIO(data))
    return output


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('version')
    parser.add_argument('image')
    args = parser.parse_args()
    print(bundle(args.version, args.image))

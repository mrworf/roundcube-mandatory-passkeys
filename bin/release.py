# SPDX-License-Identifier: GPL-3.0-or-later
"""Build or verify the passkey plugin against the current Git commit."""
import argparse
import gzip
import hashlib
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parents[1]
INPUTS = ('LICENSE', 'bin/passkeys.php', 'src', 'localization', 'composer.json', 'composer.lock',
          'passkeys.php', 'client.js', 'style.css')
LIMIT = 32 * 1024 * 1024


def command(*args, **kwargs):
    return subprocess.check_output(args, cwd=ROOT, **kwargs)


def sha(data):
    return hashlib.sha256(data).hexdigest()


def revision():
    if command('git', 'status', '--porcelain', '--untracked-files=normal'):
        raise ValueError('Commit or set aside local changes first.')
    return command('git', 'rev-parse', '--verify', 'HEAD').decode().strip()


def members(data, prefix, commit=None):
    """Read regular files only. Never extract a candidate archive to disk."""
    files = {}
    with tarfile.open(fileobj=io.BytesIO(data), mode='r:') as archive:
        if commit and archive.pax_headers.get('comment') != commit:
            raise ValueError('Embedded release revision does not match HEAD.')
        for entry in archive:
            name = entry.name.removeprefix(prefix)
            if entry.isdir() and (entry.name == prefix.rstrip('/') or not prefix):
                continue
            if (not entry.name.startswith(prefix) or set(name.split('/')) & {'', '.', '..'}
                    or '\\' in name or name in files):
                raise ValueError('Unexpected or duplicate archive path.')
            if entry.isdir():
                continue
            if not entry.isfile() or entry.size > LIMIT:
                raise ValueError('Unexpected archive entry.')
            files[name] = archive.extractfile(entry).read()
    return files


def dependencies(packages):
    return sorted([{'name': p['name'], 'version': p['version'],
                    'source': p['source']['reference'], 'dist': p['dist']['reference']}
                   for p in packages], key=lambda p: p['name'])


def inspect(archive, commit):
    if archive.stat().st_size > LIMIT:
        raise ValueError('Archive exceeds the plugin size limit.')
    raw = archive.read_bytes()
    with gzip.GzipFile(fileobj=io.BytesIO(raw)) as stream:
        data = stream.read(LIMIT + 1)
    if len(data) > LIMIT:
        raise ValueError('Archive exceeds the plugin size limit.')
    files = members(data, 'passkeys/', commit)
    source = members(command('git', 'archive', commit, '--', *INPUTS), '')
    if {k: v for k, v in files.items() if not k.startswith('vendor/')} != source:
        raise ValueError('Plugin files differ from the selected commit.')
    locked = dependencies(json.loads(source['composer.lock'])['packages'])
    installed = dependencies(json.loads(files['vendor/composer/installed.json'])['packages'])
    if installed != locked:
        raise ValueError('Installed packages differ from composer.lock.')
    for name in ('vendor/autoload.php', 'vendor/composer/LICENSE', 'vendor/lbuchs/webauthn/LICENSE',
                 'vendor/lbuchs/webauthn/src/WebAuthn.php'):
        if not files.get(name):
            raise ValueError('Missing required file ' + name)
    return {'revision': commit, 'dependencies': locked, 'sha256': sha(raw),
            'files': {path: sha(content) for path, content in files.items()}}


def verify(archive, commit):
    if archive.name != f'passkeys-{commit}.tar.gz':
        raise ValueError('Archive name does not match HEAD.')
    manifest = inspect(archive, commit)
    if manifest != json.loads(Path(str(archive) + '.manifest.json').read_text()):
        raise ValueError('Archive differs from its release manifest.')
    if Path(str(archive) + '.sha256').read_text() != checksum(archive, manifest):
        raise ValueError('Checksum mismatch.')


def checksum(archive, manifest):
    return f"{manifest['sha256']}  {archive.name}\n"


def build(commit, tested_image=None):
    if tested_image:
        # Export the plugin from the exact image exercised by GreenMail.
        image = tested_image
        directory = '/usr/src/roundcubemail/plugins/passkeys'
    else:
        directory = '/extension'
        # The build context contains only committed plugin inputs and the Dockerfile.
        context = command('git', '-c', 'tar.umask=0022', 'archive', commit, '--',
                          *INPUTS, 'deploy/Dockerfile')
        image = command('docker', 'build', '-q', '--target', 'build', '-f',
                        'deploy/Dockerfile', '-', input=context).decode().strip()
    stage = command('docker', 'run', '--rm', '--pull', 'never', '--network', 'none', '--entrypoint',
                    'tar', image, '-C', directory, '-cf', '-', '.')
    files = members(stage, './')
    dist = ROOT / 'dist'
    dist.mkdir(exist_ok=True)
    with tempfile.TemporaryDirectory(dir=dist) as work:
        archive = Path(work) / f'passkeys-{commit}.tar.gz'
        with archive.open('wb') as output, gzip.GzipFile(filename='', fileobj=output, mode='wb', mtime=0) as stream:
            with tarfile.open(fileobj=stream, mode='w', pax_headers={'comment': commit}) as package:
                for name, content in sorted(files.items()):
                    entry = tarfile.TarInfo('passkeys/' + name)
                    entry.size = len(content)
                    package.addfile(entry, io.BytesIO(content))
        manifest = inspect(archive, commit)
        metadata = Path(str(archive) + '.manifest.json')
        digest = Path(str(archive) + '.sha256')
        metadata.write_text(json.dumps(manifest, sort_keys=True, indent=2) + '\n')
        digest.write_text(checksum(archive, manifest))
        verify(archive, commit)
        if revision() != commit:
            raise ValueError('Git revision changed during build.')
        for path in (metadata, digest, archive):
            os.replace(path, dist / path.name)
    return dist / archive.name


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    command_line = parser.add_mutually_exclusive_group()
    command_line.add_argument('--from-image', help='Package the plugin from a tested local image')
    command_line.add_argument('--verify', type=Path, metavar='ARCHIVE', help='Verify offline without rebuilding')
    args = parser.parse_args()
    try:
        head = revision()
        candidate = args.verify or build(head, args.from_image)
        verify(candidate, head)
        print('Verified', candidate)
    except (OSError, ValueError, KeyError, TypeError, EOFError, tarfile.TarError,
            subprocess.CalledProcessError) as error:
        sys.exit(f'Release check failed. {error}')

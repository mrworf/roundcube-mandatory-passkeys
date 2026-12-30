# SPDX-License-Identifier: GPL-3.0-or-later
"""Stage the release under test or build an isolated copy of a developer working tree."""
import io
import os
from pathlib import Path
import shutil
import sys
import tarfile
import tempfile

root = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(root / 'bin'))
from bundle import command, encode, members, payload

if sys.argv[1] not in ('local', 'manual', 'unit'):
    raise ValueError('Expected a lab directory')
dest = root / 'tests' / sys.argv[1] / 'hooks'
if path := os.environ.get('MP_TEST_BUNDLE'):
    data = Path(path).read_bytes()
else:
    image = command('docker', 'build', '-q', '-f', 'bin/plugin.Dockerfile', '.').decode().strip()
    plugin = command('docker', 'run', '--rm', '--network', 'none', '--entrypoint',
                     'tar', image, '-C', '/extension', '-cf', '-', '.')
    data = encode(payload(members(plugin, './')))
with tempfile.TemporaryDirectory(dir=dest.parent) as temp:
    with tarfile.open(fileobj=io.BytesIO(data)) as package:
        package.extractall(temp, filter='data')
    if dest.exists():
        shutil.rmtree(dest)
    shutil.copytree(temp, dest)
    dest.chmod(0o755)

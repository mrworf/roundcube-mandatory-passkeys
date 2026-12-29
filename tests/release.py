# SPDX-License-Identifier: GPL-3.0-or-later
"""Exercise the offline verifier on copies of a freshly built archive."""
import hashlib
import io
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tarfile
import tempfile

root = Path(__file__).resolve().parents[1]
original = Path(sys.argv[1]).resolve()
tool = root / 'bin/package.sh'


def check(label, archive, expected=None):
    result = subprocess.run([tool, '--verify', archive], capture_output=True, text=True)
    if expected is None:
        result.check_returncode()
    elif not result.returncode or expected not in result.stderr:
        raise AssertionError(f'{label} returned {result.returncode} {result.stderr}')
    print('PASS', label)


check('unmodified release', original)
with tempfile.TemporaryDirectory() as folder:
    copy = Path(folder) / original.name
    digest = Path(str(copy) + '.sha256')
    metadata = Path(str(copy) + '.manifest.json')
    manifest = json.loads(Path(str(original) + '.manifest.json').read_text())
    with tarfile.open(original) as package:
        contents = {item.name: package.extractfile(item).read() for item in package if item.isfile()}

    def candidate(changes, revision=manifest['revision']):
        # Recompute the outer checksum so tests also exercise the inner checks.
        with tarfile.open(copy, 'w:gz', pax_headers={'comment': revision}) as output:
            for name, data in {**contents, **changes}.items():
                if data is not None:
                    entry = tarfile.TarInfo(name)
                    entry.size = len(data)
                    output.addfile(entry, io.BytesIO(data))
        value = hashlib.sha256(copy.read_bytes()).hexdigest()
        digest.write_text(f'{value}  {copy.name}\n')
        metadata.write_text(json.dumps({**manifest, 'sha256': value}))

    candidate({}, '0' * 40)
    check('stale revision', copy, 'Embedded release revision')
    candidate({'passkeys/LICENSE': None})
    check('missing project license', copy, 'Plugin files differ')
    candidate({'passkeys/LICENSE': b'changed'})
    check('changed project license', copy, 'Plugin files differ')
    for vendor in ('composer', 'lbuchs/webauthn'):
        name = f'vendor/{vendor}/LICENSE'
        candidate({'passkeys/' + name: None})
        check('missing ' + name, copy, 'Missing required file ' + name)
    candidate({'passkeys/src/Audit.php': None})
    check('missing source file', copy, 'Plugin files differ')
    candidate({'passkeys/client.js': b'changed'})
    check('changed client', copy, 'Plugin files differ')
    packages = 'passkeys/vendor/composer/installed.json'
    for key in ('version', 'source'):
        installed = json.loads(contents[packages])
        if key == 'version':
            installed['packages'][0]['version'] = 'v0.0.0'
        else:
            installed['packages'][0]['source']['reference'] = '0' * 40
        candidate({packages: json.dumps(installed).encode()})
        check('different dependency ' + key, copy, 'differ from composer.lock')
    candidate({'passkeys/vendor/lbuchs/webauthn/src/WebAuthn.php': b'changed'})
    check('changed dependency file', copy, 'release manifest')
    candidate({})
    digest.write_text('incorrect')
    check('incorrect checksum', copy, 'Checksum mismatch')
    shutil.copyfile(original, copy)
    metadata.write_text('{}')
    check('incorrect manifest', copy, 'release manifest')

    sandbox = Path(folder) / 'dirty'
    shutil.copytree(root / 'bin', sandbox / 'bin')
    subprocess.run(['git', 'init', '-q', sandbox], check=True)
    result = subprocess.run([sandbox / 'bin/package.sh'], capture_output=True, text=True)
    if not result.returncode or 'local changes' not in result.stderr:
        raise AssertionError('build must stop before starting Docker on a dirty checkout')
    print('PASS dirty build refused')

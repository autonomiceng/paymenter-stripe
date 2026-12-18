#!/usr/bin/env python3
# Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
"""Build an offline, deterministic native Paymenter uploader ZIP."""
import argparse
import hashlib
import re
from pathlib import Path
import subprocess
import zipfile

ROOT = Path(__file__).resolve().parents[1]
SOURCES = ('extension/AeStripe', 'LICENSE', 'UPSTREAM.md', 'NOTICES.md', 'README.md', 'docs')

SDK = 'tools/stripe-php-23.1.0.zip'
SDK_COMMIT = b'6694b4d8826927896c9a1e57a26a8dbffb69f732'
SDK_SHA256 = 'f40fea6c9b90a42babcc28ecb9a14b7290b4392501dbbef1e56c5990d2ae3cb2'
SDK_RUNTIME = 'extension/AeStripe/vendor/stripe-php'
SDK_NAMESPACE = rb'Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib'


def sdk_files():
    source = ROOT / SDK
    if hashlib.sha256(source.read_bytes()).hexdigest() != SDK_SHA256:
        raise SystemExit('Unexpected stripe-php archive digest')
    with zipfile.ZipFile(source) as archive:
        if archive.comment != SDK_COMMIT:
            raise SystemExit('Unexpected stripe-php commit')
        for name in archive.namelist():
            path = name.partition('/')[2]
            if path in ('LICENSE', 'data/ca-certificates.crt'):
                yield path, archive.read(name)
            elif path.startswith('lib/') and path.endswith('.php') and path != 'lib/version_check.php':
                source = archive.read(name)
                scoped = re.sub(rb'(?<![\w])Stripe(?=\\)|(?<=namespace )Stripe(?=;)',
                                lambda match: SDK_NAMESPACE, source)
                yield 'Lib/' + path.removeprefix('lib/'), scoped


def prepare_sdk(files, update=False):
    for name, data in files:
        path = ROOT / SDK_RUNTIME / name
        if update:
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(data)
        elif not path.is_file() or path.read_bytes() != data:
            raise SystemExit(f'Bundled stripe-php differs at {name}')


def tracked_files():
    # Package only git-tracked files: untracked .env or credential fixtures never ship.
    listing = subprocess.run(['git', '-C', str(ROOT), 'ls-files', '-z', '--', *SOURCES],
                             check=True, capture_output=True).stdout.decode()
    paths = sorted(name for name in listing.split('\0') if name)
    for name in paths:
        path = ROOT / name
        components = [path, *path.parents]
        if (any(component.is_symlink() for component in components if component != ROOT and ROOT in component.parents)
                or not path.resolve().is_relative_to(ROOT)
                or not path.is_file()):
            raise SystemExit(f'Refusing release entry {name}: not a regular tracked file')
    return paths


def build(output):
    output = Path(output).resolve()
    output.parent.mkdir(parents=True, exist_ok=True)
    entries = {}
    files = tracked_files()
    sdk = dict(sdk_files())
    expected_sdk = {f'{SDK_RUNTIME}/{name}' for name in sdk}
    if {name for name in files if name.startswith(SDK_RUNTIME + '/')} != expected_sdk:
        raise SystemExit('Tracked stripe-php runtime does not match the pinned archive')
    prepare_sdk(sdk.items())
    for name in files:
        path = ROOT / name
        if name.startswith('extension/'):
            entries[name.removeprefix('extension/')] = path
        else:
            entries['AeStripe/' + name] = path
    with zipfile.ZipFile(output, 'w', compression=zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
        for name, source in sorted(entries.items()):
            info = zipfile.ZipInfo(name, date_time=(2026, 1, 1, 0, 0, 0))
            info.create_system = 3
            info.external_attr = 0o100644 << 16
            archive.writestr(info, source.read_bytes(), compress_type=zipfile.ZIP_DEFLATED, compresslevel=9)
    digest = hashlib.sha256(output.read_bytes()).hexdigest()
    output.with_suffix(output.suffix + '.sha256').write_text(f'{digest}  {output.name}\n')
    print(f'{output}: {digest}')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', default='dist/AeStripe.zip')
    parser.add_argument('--refresh-sdk', action='store_true')
    args = parser.parse_args()
    if args.refresh_sdk:
        prepare_sdk(sdk_files(), update=True)
    else:
        build(args.output)

#!/usr/bin/env python3
# Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
"""Build an offline, deterministic native Paymenter uploader ZIP."""
import argparse
import hashlib
import io
import json
import re
from pathlib import Path
import subprocess
from urllib.request import urlopen
import zipfile

ROOT = Path(__file__).resolve().parents[1]
SOURCES = ('extension/AeStripe', 'LICENSE', 'UPSTREAM.md', 'NOTICES.md', 'README.md', 'docs')

SDK = 'tools/stripe-php.zip'
SDK_PIN = 'tools/stripe-php.pin.json'
SDK_RUNTIME = 'extension/AeStripe/vendor/stripe-php'
SDK_NAMESPACE = rb'Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib'
SDK_UPSTREAM = 'https://api.github.com/repos/stripe/stripe-php'
SDK_UPDATE_COMMAND = 'python3 tools/build_release.py --update-sdk'


def sdk_pin():
    return json.loads((ROOT / SDK_PIN).read_text())


def sdk_archive(source, pin):
    if hashlib.sha256(source).hexdigest() != pin['sha256']:
        raise SystemExit('Unexpected stripe-php archive digest')
    archive = zipfile.ZipFile(io.BytesIO(source))
    if archive.comment.decode('ascii') != pin['commit']:
        archive.close()
        raise SystemExit('Unexpected stripe-php commit')
    return archive


def sdk_files(archive):
    for name in archive.namelist():
        path = name.partition('/')[2]
        if path in ('LICENSE', 'data/ca-certificates.crt'):
            yield path, archive.read(name)
        elif path.startswith('lib/') and path.endswith('.php') and path != 'lib/version_check.php':
            source = archive.read(name)
            scoped = re.sub(rb'(?<![\w])Stripe(?=\\)|(?<=namespace )Stripe(?=;)',
                            lambda match: SDK_NAMESPACE, source)
            yield 'Lib/' + path.removeprefix('lib/'), scoped


def pinned_sdk():
    with sdk_archive((ROOT / SDK).read_bytes(), sdk_pin()) as archive:
        return dict(sdk_files(archive))


def prepare_sdk(files, update=False):
    for name, data in files:
        path = ROOT / SDK_RUNTIME / name
        if update:
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(data)
        elif not path.is_file() or path.read_bytes() != data:
            raise SystemExit(f'Bundled stripe-php differs at {name}')


def upstream(path):
    with urlopen(SDK_UPSTREAM + path, timeout=30) as reply:
        return reply.read()


def stable_version(tag):
    if not re.fullmatch(r'v[0-9]+\.[0-9]+\.[0-9]+', tag):
        raise SystemExit(f'Expected a stable stripe-php tag, got {tag!r}')
    return tuple(map(int, tag[1:].split('.')))


def check_sdk():
    pinned, latest = sdk_pin()['tag'], json.loads(upstream('/releases/latest'))['tag_name']
    newer = stable_version(latest) > stable_version(pinned)
    print(json.dumps(dict(pinned=pinned, latest=latest, update=f'{SDK_UPDATE_COMMAND} {latest}' if newer else None)))


def update_sdk(tag):
    stable_version(tag)
    release = json.loads(upstream(f'/releases/tags/{tag}'))
    if release['tag_name'] != tag or release['draft'] or release['prerelease']:
        raise SystemExit(f'Expected a published stable stripe-php release for {tag}')
    commit = json.loads(upstream(f'/commits/{tag}'))
    tree = json.loads(upstream(f'/git/trees/{commit["commit"]["tree"]["sha"]}?recursive=1'))
    if tree['truncated']:
        raise SystemExit('Incomplete upstream stripe-php tree')

    previous = sdk_pin()
    old = pinned_sdk()
    source = upstream(f'/zipball/{tag}')
    pin = dict(tag=tag, commit=commit['sha'], sha256=hashlib.sha256(source).hexdigest())
    if tag == previous['tag'] and pin != previous:
        raise SystemExit('The archive for the pinned stripe-php tag changed')

    # GitHub-generated source ZIPs have no published asset digest. Verify each file
    # against the pinned commit's Git blob digest before recording the ZIP's SHA-256.
    blobs = {entry['path']: entry['sha'] for entry in tree['tree'] if entry['type'] == 'blob'}
    with sdk_archive(source, pin) as archive:
        for entry in archive.infolist():
            if entry.is_dir():
                continue
            path = entry.filename.partition('/')[2]
            data = archive.read(entry)
            digest = hashlib.sha1(f'blob {len(data)}\0'.encode() + data).hexdigest()
            if blobs.get(path) != digest:
                raise SystemExit(f'Archive file differs from stripe-php {tag}: {path}')
        runtime = dict(sdk_files(archive))
    if not {'LICENSE', 'data/ca-certificates.crt', 'Lib/StripeClient.php'} <= runtime.keys():
        raise SystemExit(f'Incomplete stripe-php runtime for {tag}')

    for name in old.keys() - runtime.keys():
        (ROOT / SDK_RUNTIME / name).unlink(missing_ok=True)
    prepare_sdk(runtime.items(), update=True)
    (ROOT / SDK).write_bytes(source)
    (ROOT / SDK_PIN).write_text(json.dumps(pin, indent=2) + '\n')
    changed = sum(old[name] != runtime[name] for name in old.keys() & runtime.keys())
    print(f'stripe-php {previous["tag"]} -> {tag} ({pin["commit"]}, SHA-256 {pin["sha256"]})')
    print(f'Runtime diff: {len(runtime.keys() - old.keys())} added, {changed} changed, '
          f'{len(old.keys() - runtime.keys())} removed.')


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
    sdk = pinned_sdk()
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
    commands = parser.add_mutually_exclusive_group()
    commands.add_argument('--refresh-sdk', action='store_true', help='Regenerate from the pinned archive')
    commands.add_argument('--update-sdk', metavar='TAG', help='Verify and install a published stripe-php release')
    commands.add_argument('--check-sdk', action='store_true', help='Print the pinned and latest stable stripe-php as JSON; update is null when current')
    args = parser.parse_args()
    if args.refresh_sdk:
        prepare_sdk(pinned_sdk().items(), update=True)
    elif args.update_sdk:
        update_sdk(args.update_sdk)
    elif args.check_sdk:
        check_sdk()
    else:
        build(args.output)

#!/usr/bin/env python3
# Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
"""Prepare the public test dependencies or run all CI phases from a clone."""
import argparse
from contextlib import contextmanager, nullcontext
import hashlib
import json
import os
from pathlib import Path
import shutil
import signal
import subprocess
import sys
import tempfile
from urllib.request import urlopen

from paymenter_pin import ROOT, read

PIN = read()
JOBS = json.loads((ROOT / 'tools/ci-jobs.json').read_text())['jobs']
IMAGE = JOBS['mariadb-locks']['mariadb']
PLAYWRIGHT = JOBS['browser']['playwright']
CACHE = ROOT / '.test'
APP = CACHE / PIN['PAYMENTER_COMMIT']
BROWSER = CACHE / 'browser'


def check_app(app):
    if (not (app / 'vendor/autoload.php').is_file() or (app / '.env').exists()
            or (app / 'bootstrap/cache/config.php').exists()
            or hashlib.sha256((app / 'composer.lock').read_bytes()).hexdigest() != PIN['PAYMENTER_LOCK_SHA256']):
        raise SystemExit(f'Expected a pristine Paymenter release at {app}. Run python3 tools/suite.py prepare.')


def prepare():
    CACHE.mkdir(exist_ok=True)
    if not APP.exists():
        # The official asset includes vendor. Verify it before extraction and publish only a complete tree.
        with tempfile.TemporaryDirectory(dir=CACHE) as directory:
            archive = Path(directory) / 'paymenter.tar.gz'
            url = f'https://github.com/Paymenter/Paymenter/releases/download/{PIN["PAYMENTER_VERSION"]}/paymenter.tar.gz'
            with urlopen(url, timeout=90) as response, archive.open('wb') as target:
                shutil.copyfileobj(response, target)
            if hashlib.sha256(archive.read_bytes()).hexdigest() != PIN['PAYMENTER_RELEASE_SHA256']:
                raise SystemExit('Paymenter archive differs from paymenter.version')
            app = Path(directory) / 'paymenter'
            app.mkdir()
            subprocess.run(['tar', '-xzf', archive, '-C', app], check=True)
            check_app(app)
            app.rename(APP)
    else:
        check_app(APP)
    subprocess.run(['npm', 'install', '--prefix', BROWSER, '--ignore-scripts', '--no-audit', '--no-fund',
                    f'playwright@{PLAYWRIGHT}'], check=True)
    subprocess.run([BROWSER / 'node_modules/.bin/playwright', 'install', '--only-shell', 'chromium'], check=True)
    if subprocess.run(['docker', 'image', 'inspect', IMAGE], capture_output=True).returncode:
        subprocess.run(['docker', 'pull', IMAGE], check=True)
    print(f'Paymenter ready at {APP}')


@contextmanager
def mariadb():
    """The lock tests recreate their database. Give them a new server on a random loopback port."""
    container = subprocess.check_output([
        'docker', 'run', '--detach', '--rm', '--pull=never', '--memory=512m', '--memory-swap=512m',
        '--publish', '127.0.0.1::3306', '--env', 'MARIADB_ROOT_PASSWORD=locks',
        '--env', 'MARIADB_DATABASE=paymenter_locks', IMAGE], text=True).strip()
    try:
        address = subprocess.check_output(['docker', 'port', container, '3306/tcp'], text=True).strip()
        host, _, port = address.partition(':')
        if host != '127.0.0.1' or not port.isdigit():
            raise SystemExit(f'Expected a loopback MariaDB port, got {address!r}')
        subprocess.run(['docker', 'exec', container, 'sh', '-c',
                        'until healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; do sleep 0.25; done'],
                       timeout=150, check=True)
        yield {'PAY_MARIADB_PORT': port, 'PAY_MARIADB_PASSWORD': 'locks'}
    finally:
        subprocess.run(['docker', 'rm', '--force', '--volumes', container], check=True, stdout=subprocess.DEVNULL)


def test(locks_only):
    # A case selector must never narrow a complete run. No local DB setting can redirect migrate:fresh.
    controls = {'PAY_TEST_JOBS', 'PAY_TEST_CGROUP', 'PAY_TEST_BUDGET', 'PAY_TEST_RECEIPTS'}
    if locks_only:
        controls.update({'PAY_MARIADB_CASE', 'PAY_CI_ENTERED'})
    env = {key: value for key, value in os.environ.items()
           if key in controls or not key.startswith(('PAY_', 'DB_', 'APP_')) and key != 'LIVEWIRE_SCRIPT'}
    app = Path(env.get('PAYMENTER_TEST_APP', APP)).resolve()
    check_app(app)
    env['PAYMENTER_TEST_APP'] = str(app)
    phases = ['mariadb'] if locks_only else [phase for job in JOBS.values() for phase in job['phases']]
    if 'browser' in phases:
        module = Path(env.get('PLAYWRIGHT_MODULE', BROWSER / 'node_modules/playwright')).resolve()
        if not (module / 'package.json').is_file() or json.loads((module / 'package.json').read_text())['version'] != PLAYWRIGHT:
            raise SystemExit(f'Expected Playwright {PLAYWRIGHT} at {module}. Run python3 tools/suite.py prepare.')
        env['PLAYWRIGHT_MODULE'] = str(module)
    with tempfile.TemporaryDirectory(prefix='ae-stripe-entered-') as entered:
        env.setdefault('PAY_CI_ENTERED', entered)
        for phase in phases:
            print(f'Running {phase}', flush=True)
            with mariadb() if phase == 'mariadb' else nullcontext({}) as extra:
                subprocess.run(['tools/ci.sh', phase], env=env | extra, check=True)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('command', choices=['prepare', 'test', 'mariadb'])
    command = parser.parse_args().command
    os.chdir(ROOT)
    # Exit through finally blocks so a terminated run removes its database container.
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(143))
    try:
        if command == 'prepare':
            prepare()
        else:
            test(locks_only=command == 'mariadb')
    except (OSError, subprocess.SubprocessError) as error:
        raise SystemExit(str(error)) from None

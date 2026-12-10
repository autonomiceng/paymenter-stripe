#!/usr/bin/env python3
# Copyright (c) 2026 Autonomic Engineering. MIT; see LICENSE.
"""Select the tests a change needs from tests/selection.json.

  select_tests.py --base REV      the tests for the changes since REV, including uncommitted ones
  select_tests.py --all           every test (pushes and tags)
  select_tests.py --evidence DIR  fail when a CI job loaded a test file the manifest maps elsewhere

Every run first checks that each repository file matches a rule and each glob matches a file.
--run executes the printed commands (PHP names the binary); --github-output FILE writes the CI job switches.
"""
import argparse
import json
import os
from pathlib import Path
import re
import shlex
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[1]
MANIFEST = 'tests/selection.json'
JOBS = ('native', 'browser', 'mariadb')
COMMANDS = {
    'native': ['env', 'PAY_PENDING_MATRIX=1', 'php', '-d', 'memory_limit=256M', 'tests/run.php'],
    'browser': ['env', 'PAY_PENDING_MATRIX=browser', 'php', '-d', 'memory_limit=256M', 'tests/run.php'],
    'mariadb': ['php', '-d', 'memory_limit=256M', '-d', 'auto_prepend_file=tests/entered.php', 'tests/mariadb-locks.php'],
}


class Refusal(Exception):
    pass


def git(*args):
    return subprocess.run(['git', '-C', str(ROOT), *args], capture_output=True, text=True, check=True).stdout


def pattern(glob):
    parts = re.split(r'(\*\*|\*|\?)', glob)
    wild = {'**': '.*', '*': '[^/]*', '?': '[^/]'}
    return re.compile(''.join(wild.get(part, re.escape(part)) for part in parts) + r'\Z')


def load(text, source):
    try:
        rules = json.loads(text)['rules']
    except (ValueError, KeyError, TypeError) as error:
        raise Refusal(f'{source} is not a valid manifest: {error}') from error
    for rule in rules:
        offline, jobs = rule.get('offline'), rule.get('jobs')
        if (not isinstance(rule.get('area'), str) or not rule.get('paths') or not isinstance(offline, list)
                or not isinstance(jobs, list) or set(jobs) - set(JOBS) or ('all' in offline and offline != ['all'])):
            raise Refusal(f'{source}: each rule needs area, paths, offline ([] , ["all"] or suite names) and jobs from {", ".join(JOBS)}: {rule}')
        rule['patterns'] = [pattern(glob) for glob in rule['paths']]
    return rules


def match(rules, path):
    return next((rule for rule in rules if any(p.match(path) for p in rule['patterns'])), None)


def check(rules, files):
    unmapped = [path for path in files if not match(rules, path)]
    stale = [glob for rule in rules for glob, p in zip(rule['paths'], rule['patterns']) if not any(p.match(path) for path in files)]
    if unmapped or stale:
        raise Refusal('\n'.join([*(f'No rule in {MANIFEST} matches {path}; add it to the rule for its area.' for path in unmapped),
                                 *(f'{MANIFEST} glob {glob} matches no file; remove or correct it.' for glob in stale)]))


def changes(base):
    try:
        fork = git('merge-base', base, 'HEAD').strip()
    except subprocess.CalledProcessError as error:
        raise Refusal(f'Base revision {base} has no merge base with HEAD; fetch it first.') from error
    changed = git('diff', '--name-only', '--no-renames', '-z', fork).split('\0')
    deleted = set(git('diff', '--name-only', '--no-renames', '--diff-filter=D', '-z', fork).split('\0'))
    added = git('ls-files', '--others', '--exclude-standard', '-z').split('\0')
    present = [path for path in [*changed, *added] if path and path not in deleted]
    return fork, sorted(set(present)), sorted(path for path in deleted if path)


def select(rules, present, deleted, base_rules):
    chosen, unmapped = [], []
    for path, ruleset in [*((p, rules) for p in present), *((p, base_rules) for p in deleted)]:
        rule = match(ruleset, path)
        if rule is None:
            unmapped.append(path)
        else:
            chosen.append((path, rule))
    if unmapped:
        raise Refusal('\n'.join(f'No rule in {MANIFEST} matches the changed path {path}; add it to the rule for its area.' for path in unmapped))
    return chosen


def summary(chosen, everything):
    if everything:
        return ['all'], list(JOBS)
    offline = sorted({name for _, rule in chosen for name in rule['offline']})
    return (['all'] if 'all' in offline else offline), [job for job in JOBS if any(job in rule['jobs'] for _, rule in chosen)]


def commands(offline, jobs):
    runs = [['php', '-n', 'tests/run.php']] if offline == ['all'] else [
        ['env', f'PAY_OFFLINE_SUITE={name}', 'php', '-n', 'tests/run.php'] for name in offline]
    return runs + [COMMANDS[job] for job in jobs]


def evidence(rules, directory):
    problems = [] if (Path(directory) / 'offline.txt').is_file() else [f'No offline.txt evidence in {directory}; the offline job runs on every change.']
    for job in ('offline', *JOBS):
        log = Path(directory) / f'{job}.txt'
        if not log.is_file():
            continue
        for name in sorted(set(log.read_text().split())):
            rule = match(rules, 'tests/' + name)
            claimed = rule and (rule['offline'] if job == 'offline' else job in rule['jobs'])
            if not claimed:
                problems.append(f'The {job} job loaded tests/{name}, but {MANIFEST} does not map it to {job}; '
                                'a change to it would skip that job. Add the job to its rule.')
    if problems:
        raise Refusal('\n'.join(problems))


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument('--base')
    mode.add_argument('--all', action='store_true')
    mode.add_argument('--evidence')
    parser.add_argument('--run', action='store_true')
    parser.add_argument('--github-output')
    args = parser.parse_args()
    rules = load((ROOT / MANIFEST).read_text(), MANIFEST)
    files = git('ls-files', '-z', '--cached', '--others', '--exclude-standard').split('\0')
    check(rules, sorted(path for path in set(files) if path and (ROOT / path).exists()))
    if args.evidence:
        evidence(rules, args.evidence)
        print(f'PASS: every test file a CI job loaded maps to that job in {MANIFEST}')
        return 0
    chosen = []
    if args.base:
        fork, present, deleted = changes(args.base)
        try:
            base_rules = load(git('show', f'{fork}:{MANIFEST}'), f'{fork[:12]}:{MANIFEST}') if deleted else rules
        except subprocess.CalledProcessError:
            base_rules = rules
        chosen = select(rules, present, deleted, base_rules)
        print(f'Changed since {fork[:12]}: {len(chosen)} paths')
        for path, rule in chosen:
            print(f'  {rule["area"]}: {path}')
    offline, jobs = summary(chosen, args.all)
    print('Offline: ' + (', '.join(offline) or 'none') + ' (CI runs the whole offline job on every change)')
    print('Jobs: ' + (', '.join(jobs) or 'none'))
    runs = commands(offline, jobs)
    for run in runs:
        print('  ' + shlex.join(run))
    if args.github_output:
        with open(args.github_output, 'a') as output:
            output.writelines(f'{job}={str(job in jobs).lower()}\n' for job in JOBS)
            output.write('jobs=' + ' '.join(['offline', *jobs]) + '\n')
    if args.run:
        for run in runs:
            php = os.environ.get('PHP', 'php')
            if subprocess.run([php if part == 'php' else part for part in run], cwd=ROOT).returncode:
                print('FAIL: ' + shlex.join(run), file=sys.stderr)
                return 1
    return 0


if __name__ == '__main__':
    try:
        sys.exit(main())
    except Refusal as refusal:
        print(refusal, file=sys.stderr)
        sys.exit(1)

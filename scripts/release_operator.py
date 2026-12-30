#!/usr/bin/env python3
"""Supervise a reviewed private release adapter. This program has no host credentials."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import syslog
import time

SCENARIOS = {
    'normal', 'retained_rotation', 'expired_sessions', 'logout_denial',
    'interrupted_source', 'interrupted_auth', 'lost_release_response',
    'operator_takeover', 'unrelated_sessions', 'unexpected_delta', 'public_postflight',
}
TRANSITIONS = {
    'ready': 'deploy',
    'held': 'resume',
    'interrupted_auth': 'reconcile',
    'public_pending': 'postflight',
}
STATES = set(TRANSITIONS) | {'complete', 'hold'}


class Hold(Exception):
    pass


def require(ok, reason):
    if not ok:
        raise Hold(reason)


def digest(data):
    return hashlib.sha256(data).hexdigest()


def checked(path, directory=False):
    info = path.lstat()
    require(path.is_absolute() and path.resolve(strict=True) == path
            and info.st_uid == os.geteuid()
            and stat.S_IMODE(info.st_mode) == (0o700 if directory else 0o600)
            and (stat.S_ISDIR(info.st_mode) if directory
                 else stat.S_ISREG(info.st_mode) and info.st_nlink == 1), 'private packet custody')


def pinned(path, expected):
    checked(path)
    raw = path.read_bytes()
    require(digest(raw) == expected, 'packet changed')
    return raw


def validate(packet, evidence, now):
    """No new deployment unless both the real lifecycle and loss of the writer were tested."""
    for key, length in [('base', 40), ('candidate', 40), ('tree', 40),
                        ('adapter', 64), ('rehearsal', 64), ('checkpoint', 64)]:
        require(re.fullmatch('[0-9a-f]{%d}' % length, packet[key]), 'invalid release identity')
    require(packet['base'] != packet['candidate'], 'unchanged revision')
    require(all(evidence[k] == packet[k] for k in ('base', 'candidate', 'tree', 'adapter', 'session')),
            'rehearsal mismatch')
    session = packet['session']
    require(type(session['destroy']) is bool and
            all(type(session[k]) is int and session[k] > 0 for k in ('rotation', 'expiry'))
            and type(evidence['rotation_at']) is int
            and session['rotation'] < evidence['rotation_at'] < session['expiry']
            and evidence['predecessor_retained'] is (not session['destroy']), 'rotation not reproduced')
    require(all(evidence['passed'][case] is True for case in SCENARIOS), 'incomplete rehearsal')
    require(type(packet['captured']) is int and 0 <= now - packet['captured'] < 86400,
            'checkpoint needs renewal')
    require(type(packet['alert_after']) is int and 0 < packet['alert_after'] <= 3600,
            'invalid escalation interval')


def inspect_packet(folder, seal):
    checked(folder, True)
    packet = json.loads(pinned(folder / 'release.json', seal))
    evidence = json.loads(pinned(folder / 'rehearsal.json', packet['rehearsal']))
    pinned(folder / 'adapter.py', packet['adapter'])
    return packet, evidence


def call(folder, seal, operation):
    packet, evidence = inspect_packet(folder, seal)
    if operation not in ('observe', 'postflight'):
        validate(packet, evidence, int(time.time()))
    # The adapter must independently lock and reobserve before every transition.
    # Never forward its output to a terminal, system log or notification.
    response = subprocess.run([sys.executable, '-IB', str(folder / 'adapter.py'), operation, seal],
                              cwd=folder, stdin=subprocess.DEVNULL, capture_output=True,
                              timeout=60 if operation == 'observe' else 900, check=False)
    require(response.returncode == 0 and not response.stderr, 'adapter stopped, observe again')
    receipt = json.loads(response.stdout)
    require(receipt['release'] == seal and receipt['state'] in STATES, 'unbound observation')
    require(type(receipt['maintenance']) is bool, 'unknown maintenance state')
    if receipt['state'] != 'hold':
        require(receipt['maintenance'] == (receipt['state'] in ('held', 'interrupted_auth')),
                'state conflicts with maintenance')
    if receipt['maintenance'] or receipt['state'] == 'public_pending':
        require(type(receipt['entered']) is int and 0 < receipt['entered'] <= time.time(),
                'invalid start time')
    return packet, receipt


def action(command, state):
    if command == 'deploy':
        require(state == 'ready', 'deployment already started')
    elif command == 'recover':
        if state == 'complete':
            return None
        require(state in ('held', 'interrupted_auth', 'public_pending'), 'no safe recovery transition')
    else:
        raise Hold('invalid command')
    return TRANSITIONS[state]


def alert():
    message = 'DENTA release needs the application operator now. Inspect the sealed release packet.'
    syslog.syslog(syslog.LOG_CRIT, message)
    print(message, file=sys.stderr, flush=True)
    return 2


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('command', choices=['preflight', 'status', 'watch', 'deploy', 'recover'])
    parser.add_argument('folder', type=Path)
    parser.add_argument('seal', help='approved SHA-256 of release.json, from the separate handoff')
    args = parser.parse_args()
    os.umask(0o077)
    while True:
        packet, status = call(args.folder, args.seal, 'observe')
        state = status['state']
        age = int(time.time()) - status['entered'] if status['maintenance'] or state == 'public_pending' else 0
        print(state, 'elapsed_seconds', age, flush=True)
        if args.command == 'status':
            return 2 if state == 'hold' else 0
        if args.command == 'watch':
            limit = packet['alert_after']
            require(type(limit) is int and 0 < limit <= 3600, 'invalid escalation interval')
            if state == 'hold' or age >= limit:
                return alert()
            if state == 'complete':
                return 0
            time.sleep(min(15, limit - age))
            continue
        if args.command == 'preflight':
            require(state == 'ready', 'not ready')
            packet, evidence = inspect_packet(args.folder, args.seal)
            validate(packet, evidence, int(time.time()))
            return 0
        operation = action(args.command, state)
        if operation:
            _, result = call(args.folder, args.seal, operation)
            _, after = call(args.folder, args.seal, 'observe')
            print('observed', after['state'], flush=True)
            if result['state'] == 'hold' or after['state'] != 'complete':
                return alert()
        return 0


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (Hold, OSError, ValueError, TypeError, KeyError, subprocess.SubprocessError) as error:
        if isinstance(error, Hold):
            print(error, file=sys.stderr)
        sys.exit(alert())

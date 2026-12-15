#!/usr/bin/env python3
"""Запуск на хосте ФГОС. SSH-ключ и маркер аренды никогда не передаются модели."""
import argparse
import fcntl
import json
import os
from pathlib import Path
import subprocess
import sys

STATE = Path('/var/lib/fgos-journal')
LOCAL = ['docker', 'exec', '-i', 'pedagogy_web', 'php', '/var/www/html/scripts/publication-editorial.php']
REMOTE = ['ssh', '-F', '/dev/null', '-o', 'StrictHostKeyChecking=yes',
          '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=10',
          '-o', 'ServerAliveInterval=30', '-o', 'ServerAliveCountMax=3',
          '-o', 'UserKnownHostsFile=' + str(STATE / 'known_hosts'),
          '-i', str(STATE / 'worker.key'), 'codex@77.67.23.104', 'journal']


def exchange(cmd, packet, timeout=90):
    response = subprocess.run(cmd, input=json.dumps(packet, ensure_ascii=False).encode(),
                              stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                              check=True, timeout=timeout)
    if len(response.stdout) > 10_000_000:
        raise ValueError('size')
    result = json.loads(response.stdout)
    if not isinstance(result, dict):
        raise ValueError('response')
    return result


def site(action, **payload):
    return exchange(LOCAL + ['--apply', action], payload)


def remote(request):
    try:
        return exchange(REMOTE, request, 4800 if request["action"] == "process" else 60)
    except (OSError, ValueError, subprocess.SubprocessError):
        return {"status": "retry", "reason": "transport"}


def cycle(pilot=None):
    info = site('tick')
    if pilot is None and info.get('status') == 'pilot':
        pilot = info.get('resume')
    if info.get('status') != ('pilot' if pilot else 'running'):
        return info
    usage = remote({'action': 'quota'})
    job = site('claim', pilot=pilot, response=usage)
    if job.get('status') != 'claimed':
        return {'status': job.get('status'), 'applied': info['applied']}
    reply = remote(job['request'])
    final = site('receive', job=job['job'], lease=job['lease'], response=reply)
    return {'status': final['status'], 'applied': info['applied'], 'job': job['job']}


if __name__ == '__main__':
    os.umask(0o077)
    parser = argparse.ArgumentParser(description='Очередь журнала. По умолчанию только контроль состояния.')
    parser.add_argument('--apply', action='store_true')
    parser.add_argument('--pilot', type=int)
    args = parser.parse_args()
    if args.pilot is not None and (not args.apply or args.pilot < 1):
        parser.error('Для пилота нужны --apply --pilot ID')
    try:
        if not args.apply:
            print(json.dumps(exchange(LOCAL, {})))
        else:
            with open(STATE / 'driver.lock', 'a') as lock:
                fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                outcome = cycle(args.pilot)
                print(json.dumps(outcome))
                if outcome['status'] in ('not_installed', 'failed'):
                    sys.exit(1)
    except BlockingIOError:
        print('Уже выполняется задание журнала.')
    except Exception as exc:
        print('Ошибка диспетчера: ' + type(exc).__name__, file=sys.stderr)
        sys.exit(1)

#!/usr/bin/env python3
"""Запуск на хосте ФГОС. SSH-ключ остаётся на хосте вне каталога сайта."""
import fcntl
import json
import subprocess
import sys
import time

SSH = ["/usr/bin/ssh", "-F", "/dev/null", "-oBatchMode=yes", "-oIdentitiesOnly=yes",
       "-oStrictHostKeyChecking=yes", "-oUserKnownHostsFile=/etc/fgos-news/known_hosts",
       "-oConnectTimeout=12", "-oServerAliveInterval=20", "-oServerAliveCountMax=3",
       "-i", "/etc/fgos-news/id_ed25519", "codex@77.67.23.104", "news"]


def run(cmd, payload=None, timeout=60):
    data = json.dumps(payload, ensure_ascii=False) if payload is not None else ""
    proc = subprocess.run(cmd, input=data, capture_output=True, text=True, timeout=timeout, check=True)
    return json.loads(proc.stdout)


def queue(action, payload=None):
    return run(["/usr/bin/docker", "exec", "-i", "-u", "www-data", "pedagogy_web",
                "php", "/var/www/html/cron/news.php", action], payload, timeout=420)


def main():
    if len(sys.argv) == 1 or sys.argv[1:] == ["--dry-run"]:
        print(queue("--dry-run"))
        return
    if sys.argv[1:] != ["--publish"]:
        raise ValueError()
    with open("/run/fgos-news.lock", "a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        start = time.monotonic()
        summary = queue("--collect")
        print(summary, flush=True)
        if not summary["enabled"]:
            return
        for _ in range(16):
            if time.monotonic()-start > 1200:
                break
            job = queue("--claim")
            if not job:
                break
            try:
                result = run(SSH, job.pop("input"), timeout=360)
                job["answer"] = result if isinstance(result, dict) else None
            except (subprocess.SubprocessError, ValueError):
                job["answer"] = None
            state = queue("--finish", job)
            print(state, flush=True)
            if state["status"] == "failed":
                # Не расходовать лимит и не выводить в журнал содержимое запроса или ответа.
                raise RuntimeError()
        if summary["source_errors"] == 4:
            raise ConnectionError()


if __name__ == "__main__":
    try:
        main()
    except Exception as exc:
        print("Сбой обработки новостей:", type(exc).__name__, file=sys.stderr)
        sys.exit(1)

"""Штатная авторизация ChatGPT и контроль лимитов. Обращений к платному API нет."""
import json
import os
from pathlib import Path
import re
import select
import subprocess
import time

HOME = Path.home()
ROOT = HOME / "fgos-journal"
CODEX = HOME / ".local/bin/codex"
ENV = {"HOME": str(HOME), "PATH": f"{HOME}/.local/bin:/usr/local/bin:/usr/bin:/bin",
       "LANG": "C.UTF-8", "CODEX_HOME": str(HOME / ".codex")}
AUTH = ["-c", 'forced_login_method="chatgpt"', "-c", 'model_provider="openai"']


class Hold(Exception):
    """Нет подтверждённой доступной квоты."""

    def __init__(self, quota=None):
        self.quota = quota or {"percent": None, "reset": None}


class Temporary(Exception):
    """Безопасное обозначение этапа без вывода статьи или сообщений провайдера."""


def parse_limits(result, now):
    buckets = result.get("rateLimitsByLimitId") or {}
    limits = buckets.get("codex") or result.get("rateLimits") or {}
    windows = [v for v in (limits.get("primary"), limits.get("secondary")) if v]
    if not windows or limits.get("limitId") not in (None, "codex"):
        raise Hold()
    if any(type(w.get("usedPercent")) not in (int, float) or not 0 <= w["usedPercent"] <= 100
           or type(w.get("resetsAt")) is not int or w["resetsAt"] <= now for w in windows):
        raise Hold()
    import math
    percent = math.ceil(max(w["usedPercent"] for w in windows))
    reset = max(w["resetsAt"] for w in windows if w["usedPercent"] >= 70 or
                w["usedPercent"] == max(t["usedPercent"] for t in windows))
    info = {"percent": percent, "reset": reset}
    if percent >= 70 or limits.get("rateLimitReachedType"):
        raise Hold(info)
    return info


def quota():
    try:
        login = subprocess.run([CODEX, *AUTH, "login", "status"], env=ENV, cwd=ROOT,
                               stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=15)
        if login.returncode or b"Logged in using ChatGPT" not in login.stdout:
            raise Hold()
        proc = subprocess.Popen([CODEX, *AUTH, "app-server", "--listen", "stdio://"],
                                stdin=subprocess.PIPE, stdout=subprocess.PIPE, bufsize=0,
                                cwd=ROOT, env=ENV, stderr=subprocess.DEVNULL)
        try:
            def rpc(method, ident=None, params=None):
                message = {"method": method, "params": params or {}}
                if ident is not None:
                    message["id"] = ident
                proc.stdin.write((json.dumps(message) + "\n").encode())
                if ident is None:
                    return
                until = time.monotonic() + 30
                while time.monotonic() < until:
                    if not select.select([proc.stdout], [], [], 1)[0]:
                        continue
                    response = json.loads(proc.stdout.readline(2_000_000))
                    if response.get("id") == ident:
                        if "error" in response:
                            raise Hold()
                        return response["result"]
                raise Hold()
            rpc("initialize", 1, {"clientInfo": {"name": "fgos_journal", "version": "1.0"}})
            rpc("initialized")
            return parse_limits(rpc("account/rateLimits/read", 2), time.time())
        finally:
            proc.stdin.close()
            try:
                proc.wait(timeout=3)
            except subprocess.TimeoutExpired:
                proc.kill()
                proc.wait()
    except Exception as exc:
        if isinstance(exc, Hold):
            raise
        raise Hold() from None


def invoke(stage, prompt, images=(), picture=False, research=False):
    """Один изолированный вызов. Текст подаётся только в stdin и не попадает в ps."""
    quota()
    args = [CODEX, "exec", "--ephemeral", "--ignore-user-config", "--ignore-rules",
            "--skip-git-repo-check", "--sandbox", "read-only", "--json", *AUTH,
            "-c", 'web_search="live"' if research else 'web_search="disabled"',
            "-c", 'model_reasoning_effort="medium"']
    for tool in ["shell_tool", "multi_agent", "hooks", "plugins", "shell_snapshot"]:
        args += ["--disable", tool]
    if not picture:
        args += ["--disable", "image_generation"]
    for path in images:
        args += ["--image", str(path)]
    args.append("-")
    try:
        run = subprocess.run(args, cwd=ROOT / "code", env=ENV, input=prompt.encode(),
                             capture_output=True, timeout=900)
    except subprocess.TimeoutExpired:
        raise Temporary(stage + "_timeout") from None
    if run.returncode:
        # Разрешены только краткие технические категории. stderr может включать ввод.
        msg = (run.stderr + run.stdout[-2048:]).lower()
        if any(s in msg for s in (b"usage limit", b"rate limit", b"unauthorized", b"401 ")):
            raise Hold()
        reason = "config" if b"unexpected argument" in msg or b"unknown feature" in msg else "exec"
        raise Temporary(stage + "_" + reason)
    tid, body, finished = "", "", False
    for line in run.stdout.splitlines():
        obj = json.loads(line)
        if obj["type"] == "thread.started":
            tid = obj["thread_id"]
        elif obj["type"] == "item.completed":
            item = obj["item"]
            if item.get("type") == "agent_message":
                body = item["text"].strip()
            elif item.get("type") in ("command_execution", "mcp_tool_call", "file_change"):
                raise Temporary(stage + "_tool")
        elif obj["type"] == "turn.completed":
            finished = True
    if not finished:
        raise Temporary(stage + "_incomplete")
    if picture:
        if not re.fullmatch(r"[a-z0-9-]{12,80}", tid):
            raise Temporary(stage + "_thread")
        directory = HOME / ".codex/generated_images" / tid
        paths = [p for p in directory.glob("*") if not p.is_symlink() and
                 p.is_file() and p.suffix.lower() in (".png", ".jpg", ".jpeg", ".webp")]
        if len(paths) != 1 or paths[0].stat().st_size > 32_000_000:
            raise Temporary(stage + "_image")
        return paths[0]
    try:
        return json.loads(re.sub(r"^~~~(?:json)?\s*|\s*~~~$", "", body.replace(chr(96)*3, "~~~")))
    except ValueError:
        raise Temporary(stage + "_json") from None

#!/usr/bin/env python3
"""Watches the production host and tells the admin on Telegram only when something needs a person (step 14.867).

  host-watch.py check      disk, memory, containers, the site, certificates, updates and a waiting reboot (cron, 15 min)
  host-watch.py packages   security advisories of the deployed PHP packages, and old container images (cron, weekly)
  --dry-run                print what is found; send nothing and write no state

It only reads: it restarts, updates and deletes nothing. A problem is told once, again after its own number of days
while it lasts, and once more when it is over. Those that pass by themselves during a deploy (containers, the site,
memory) are told only when two runs one after another find them.

The bot's token and chat come from the backup's configuration ($FAHARES_BACKUP_CONFIG, /etc/fahares-backup/backup.env).
Crontab of the host user, with the script in ~/host-watch:
  */15 * * * *  $HOME/host-watch/host-watch.py check    >>$HOME/host-watch/watch.log 2>&1
  20 9 * * 6    $HOME/host-watch/host-watch.py packages >>$HOME/host-watch/watch.log 2>&1

Needs no root: the user must be in the docker group. State: $HOST_WATCH_STATE (~/host-watch/state.json).
"""
import datetime as dt
import fcntl
import http.client
import json
import os
import re
import shutil
import socket
import ssl
import subprocess
import sys
import time
import urllib.parse
import urllib.request

CONFIG = os.environ.get("FAHARES_BACKUP_CONFIG", "/etc/fahares-backup/backup.env")
STATE = os.environ.get("HOST_WATCH_STATE", os.path.expanduser("~/host-watch/state.json"))

DISK_PERCENT = 85
MEMORY_PERCENT = 7        # MemAvailable below this share of the whole
CERT_DAYS = 14            # Let's Encrypt renews at 30 days, so 14 means that renewing fails
UPDATES_DAYS = 3          # days without a successful apt update
IMAGE_DAYS = 120
APP_IMAGE = "ghcr.io/fahares/fahares"
# Must be there; any other container is told of only when it exists and is stopped or unhealthy
ESSENTIAL = ["coolify-proxy", "ywghcqimp5628ge4tygusi8q", "fahares-meilisearch", "fahares_mailserver"]
CERTS = [("fahares.net", 443), ("coolify.fahares.net", 443), ("mail.fahares.net", 465)]
SITE = ("fahares.net", "/up")
# The site and the certificates are asked of this host itself, not by DNS: in an outage the domain points for a while to
# Cloudflare (step 14.406), which has its own certificate and answers a script with 403
HERE = "127.0.0.1"


def run(*command, timeout=60):
    return subprocess.run(command, capture_output=True, text=True, timeout=timeout)


def problem(key, text, days=3, twice=False):
    return {"key": key, "text": text, "days": days, "twice": twice}


def disk():
    for mount in ("/", "/boot"):
        usage = shutil.disk_usage(mount)
        percent = round(100 * usage.used / (usage.used + usage.free))
        if percent >= DISK_PERCENT:
            yield problem(f"disk:{mount}", f"دیسک {mount} {percent}٪ پر است ({usage.free // 2**30} گیگابایت خالی).", 1)
        stat = os.statvfs(mount)
        if stat.f_files and 100 * (1 - stat.f_favail / stat.f_files) >= DISK_PERCENT:
            yield problem(f"inodes:{mount}", f"شمار فایل‌های {mount} به سقف نزدیک است (inode).", 1)


def memory(path="/proc/meminfo"):
    with open(path) as f:
        info = {line.split(":")[0]: int(line.split()[1]) for line in f}
    share = 100 * info["MemAvailable"] / info["MemTotal"]
    if share < MEMORY_PERCENT:
        yield problem("memory", f"تنها {share:.0f}٪ حافظۀ سرور آزاد است.", 1, True)


def containers():
    listed = run("docker", "ps", "-a", "--format", "{{.Names}}|{{.Image}}|{{.State}}|{{.Status}}")
    if listed.returncode:
        yield problem("docker", "Docker پاسخ نمی‌دهد.", 1, True)
        return
    rows = [line.split("|", 3) for line in listed.stdout.splitlines()]
    app_up = False
    for name, image, state, status in rows:
        is_app = image.startswith(APP_IMAGE)
        well = state == "running" and "(unhealthy)" not in status
        if is_app:
            # Each deploy gives the app's container another name, and an old one may linger
            app_up = app_up or well
        elif not well:
            yield problem(f"container:{name}", f"کانتینر {name} درست کار نمی‌کند: {status}", 1, True)
    if not app_up:
        yield problem("container:app", "کانتینر سالمی از سایت فهارس در کار نیست.", 1, True)
    for name in set(ESSENTIAL) - {row[0] for row in rows}:
        yield problem(f"container:{name}", f"کانتینر {name} وجود ندارد.", 1, True)


def connect(host, port, timeout=15):
    """A TLS connection to this host under one of its names, with the certificate verified for that name"""
    raw = socket.create_connection((HERE, port), timeout=timeout)
    try:
        return ssl.create_default_context().wrap_socket(raw, server_hostname=host)
    except BaseException:
        raw.close()
        raise


def site():
    host, path = SITE
    try:
        connection = http.client.HTTPSConnection(host, timeout=20)
        connection.sock = connect(host, 443, 20)
        try:
            connection.request("GET", path, headers={"User-Agent": "fahares-host-watch"})
            status = connection.getresponse().status
        finally:
            connection.close()
        if status == 200:
            return
        why = str(status)
    except (OSError, http.client.HTTPException) as error:
        why = str(error) or type(error).__name__
    yield problem("site", f"سایت روی سرور پاسخ درست نمی‌دهد (https://{host}{path}): {why}", 1, True)


def certificates():
    for host, port in CERTS:
        try:
            with connect(host, port) as tls:
                ends = ssl.cert_time_to_seconds(tls.getpeercert()["notAfter"])
        except ssl.SSLCertVerificationError as error:
            yield problem(f"cert:{host}", f"گواهی {host} پذیرفته نیست: {error.verify_message}", 1)
            continue
        except OSError as error:
            yield problem(f"cert:{host}", f"گواهی {host}:{port} خوانده نشد: {error}", 1, True)
            continue
        days = int((ends - time.time()) // 86400)
        if days < CERT_DAYS:
            yield problem(f"cert:{host}", f"گواهی {host} تا {days} روز دیگر منقضی می‌شود و تمدید نشده است.", 1)


def updates(run_dir="/var/run", periodic="/var/lib/apt/periodic"):
    if os.path.exists(f"{run_dir}/reboot-required"):
        try:
            with open(f"{run_dir}/reboot-required.pkgs") as f:
                packages = "، ".join(sorted(set(f.read().split())))
        except OSError:
            packages = ""
        yield problem("reboot", f"سرور برای کامل شدن به‌روزرسانی‌ها راه‌اندازی دوباره می‌خواهد. {packages}".strip(), 7)
    for stamp, what in (("update-success-stamp", "فهرست بسته‌های اوبونتو تازه نشده"),
                        ("unattended-upgrades-stamp", "وصله‌های خودکار اوبونتو اجرا نشده")):
        try:
            days = (time.time() - os.path.getmtime(f"{periodic}/{stamp}")) / 86400
        except OSError:
            days = None
        if days is None or days > UPDATES_DAYS:
            since = "" if days is None else f" ({int(days)} روز)"
            yield problem(f"apt:{stamp}", f"{what} است{since}.")
    failed = run("systemctl", "--failed", "--no-legend", "--plain")
    for line in failed.stdout.splitlines():
        unit = line.split()[0]
        yield problem(f"unit:{unit}", f"سرویس {unit} شکست خورده است.", 3, True)


def advisories():
    names = run("docker", "ps", "--format", "{{.Names}}|{{.Image}}").stdout.splitlines()
    app = [n.split("|")[0] for n in names if n.split("|")[1].startswith(APP_IMAGE)]
    if not app:
        yield problem("advisories", "بررسی بسته‌های PHP انجام نشد: کانتینر سایت پیدا نشد.", 0)
        return
    audit = run("docker", "exec", "-w", "/app", app[0], "composer", "audit", "--locked", "--no-dev", "--format=json",
                timeout=180)
    try:
        # composer exits non-zero when it finds advisories, so only its answer tells whether it ran
        found = json.loads(audit.stdout)["advisories"] or {}
    except (ValueError, KeyError, TypeError):
        yield problem("advisories", f"بررسی بسته‌های PHP انجام نشد: {audit.stderr.strip()[:200]}", 0)
        return
    if not found:
        return
    lines, total, high = [], 0, 0
    for package, entries in sorted(found.items()):
        entries = entries if isinstance(entries, list) else list(entries.values())
        severe = sum(e.get("severity") in ("high", "critical") for e in entries)
        total, high = total + len(entries), high + severe
        lines.append(f"• {package}: {len(entries)}" + (f" ({severe} شدید)" if severe else ""))
    # Told every week while it lasts
    yield problem("advisories", f"بسته‌های PHP سایت {total} هشدار امنیتی دارند ({high} شدید):\n" + "\n".join(lines), 0)


def images():
    ids = run("docker", "ps", "-q").stdout.split()
    if not ids:
        return
    old = []
    for line in run("docker", "inspect", "--format", "{{.Name}} {{.Config.Image}} {{.Image}}", *ids).stdout.splitlines():
        name, image, digest = line.split()
        created = run("docker", "image", "inspect", "--format", "{{.Created}}", digest).stdout[:10]
        if not re.fullmatch(r"\d{4}-\d\d-\d\d", created):
            continue
        days = (dt.date.today() - dt.date.fromisoformat(created)).days
        if days > IMAGE_DAYS:
            old.append(f"• {name.lstrip('/')} ({image}): {days} روز")
    if old:
        yield problem("images", f"ایمیج این کانتینرها بیش از {IMAGE_DAYS} روز به‌روز نشده است:\n" + "\n".join(sorted(old)), 30)


JOBS = {"check": [disk, memory, containers, site, certificates, updates], "packages": [advisories, images]}


def collect(job):
    found = {}
    for part in JOBS[job]:
        try:
            for p in part():
                found[p["key"]] = p
        except Exception as error:  # one part that breaks must not silence the others
            found[f"watch:{part.__name__}"] = problem(f"watch:{part.__name__}", f"پایش «{part.__name__}» خطا داد: {error}", 3, True)
    return found


def decide(found, known, now):
    """What to tell now, and the state to keep: (new or repeated problems, ended ones, state)"""
    tell, ended, state = [], [], {}
    for key, p in found.items():
        before = known.get(key, {})
        told = before.get("told")
        state[key] = {"text": p["text"], "told": told}
        if p["twice"] and not before:
            continue
        if told is None or now - told >= p["days"] * 86400 - 600:
            tell.append(p)
            state[key]["told"] = now
    for key, before in known.items():
        if key not in found and before.get("told") is not None:
            ended.append(before["text"].splitlines()[0])
    return tell, ended, state


def message(tell, ended):
    parts = []
    if tell:
        parts.append("⚠️ سرور فهارس\n" + "\n".join(p["text"] for p in tell))
    if ended:
        parts.append("✅ برطرف شد:\n" + "\n".join(ended))
    return "\n\n".join(parts)[:4000]


def send(text):
    # The file is shell; the token goes to Telegram in the request, never on a command line that ps shows
    out = subprocess.run(["bash", "-c", '. "$1" && printf "%s\\n" "$TG_BOT_TOKEN" "$TG_CHAT_ID" "${TG_API_BASE:-https://api.telegram.org}"',
                          "-", CONFIG], capture_output=True, text=True, check=True).stdout.split("\n")
    token, chat, base = out[:3]
    if not token or not chat:
        raise RuntimeError("TG_BOT_TOKEN or TG_CHAT_ID is empty")
    data = urllib.parse.urlencode({"chat_id": chat, "text": text}).encode()
    for attempt in range(3):
        try:
            with urllib.request.urlopen(f"{base}/bot{token}/sendMessage", data, timeout=30) as answer:
                if json.load(answer).get("ok"):
                    return
        except (OSError, ValueError):
            pass  # not printed: the error may hold the address with the token
        time.sleep(5 * attempt)
    raise RuntimeError("Telegram did not take the message")


def main(args):
    dry = "--dry-run" in args
    jobs = [a for a in args if a != "--dry-run"]
    if len(jobs) != 1 or jobs[0] not in JOBS:
        sys.exit(__doc__)
    job = jobs[0]
    if dry:
        found = collect(job)
        print("\n".join(p["text"] + ("  [پس از دو بار]" if p["twice"] else "") for p in found.values()) or "OK")
        return
    os.makedirs(os.path.dirname(STATE), exist_ok=True)
    with open(STATE + ".lock", "w") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        try:
            with open(STATE) as f:
                everything = json.load(f)
        except (OSError, ValueError):
            everything = {}
        tell, ended, state = decide(collect(job), everything.get(job, {}), time.time())
        text = message(tell, ended)
        stamp = time.strftime("%F %T")
        if text:
            send(text)  # when it fails the state stays as it was, so the next run tells it
            print(f"{stamp} {job}: told {len(tell)}, ended {len(ended)}")
        elif job == "packages":
            print(f"{stamp} {job}: OK")
        everything[job] = state
        with open(STATE + ".new", "w") as f:
            json.dump(everything, f, ensure_ascii=False, indent=1)
        os.replace(STATE + ".new", STATE)


if __name__ == "__main__":
    main(sys.argv[1:])

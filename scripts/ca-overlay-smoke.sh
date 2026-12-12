#!/usr/bin/env bash
# Church Admin / Emerson overlay smoke suite (local Docker).
# Run after updating church-admin-premium (or emerson-chapel overlays that touch CA).
#
# Usage (from repo root):
#   ./scripts/ca-overlay-smoke.sh
#   BASE_URL=http://localhost:8080 AUTH_USER_ID=46 ./scripts/ca-overlay-smoke.sh
#
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

export PATH="/usr/bin:/bin:/usr/sbin:/sbin:${HOME}/.docker/bin:${PATH:-}"

BASE_URL="${BASE_URL:-http://localhost:8080}"
AUTH_USER_ID="${AUTH_USER_ID:-46}"

echo "=== CA / Emerson overlay smoke ==="
echo "Base: $BASE_URL"
docker compose run --rm -T wpcli plugin get church-admin-premium --field=version 2>/dev/null | tr -d '\r' | awk '{print "church-admin-premium", $0}'
docker compose run --rm -T wpcli plugin list --status=active --fields=name,version 2>/dev/null | tr -d '\r' | grep -E 'church-admin-premium|emerson-chapel' || true

docker compose run --rm -T wpcli eval "
\$uid = (int) ${AUTH_USER_ID}; \$exp = time() + HOUR_IN_SECONDS;
echo LOGGED_IN_COOKIE . \"\\n\" . wp_generate_auth_cookie(\$uid, \$exp, \"logged_in\") . \"\\n\";
" 2>/dev/null | tr -d '\r' > /tmp/emerson-ca-smoke-auth.txt

COOKIE="$(sed -n '1p' /tmp/emerson-ca-smoke-auth.txt)=$(sed -n '2p' /tmp/emerson-ca-smoke-auth.txt)"

curl -sL "${BASE_URL}/calendar/" -o /tmp/emerson-cal-out.html
curl -sL -b "$COOKIE" "${BASE_URL}/calendar/" -o /tmp/emerson-cal-in.html
curl -sL -b "$COOKIE" "${BASE_URL}/members/" -o /tmp/emerson-mem-in.html
curl -sL -b "$COOKIE" "${BASE_URL}/register/" -o /tmp/emerson-reg-in.html
curl -sL -b "$COOKIE" "${BASE_URL}/schedule/" -o /tmp/emerson-sched-in.html

# Prefer a near-term Board Meeting (or any dated event) for iCal.
ICAL_DAY="$(
  docker compose run --rm -T wpcli eval '
global $wpdb;
$p = $wpdb->prefix;
$row = $wpdb->get_row("SELECT DATE(start_date) d FROM {$p}church_admin_calendar_date WHERE start_date >= CURDATE() AND title LIKE \"%Board%\" ORDER BY start_date ASC LIMIT 1");
if (!$row) {
  $row = $wpdb->get_row("SELECT DATE(start_date) d FROM {$p}church_admin_calendar_date WHERE start_date >= CURDATE() ORDER BY start_date ASC LIMIT 1");
}
echo $row ? $row->d : "";
' 2>/dev/null | tr -d '\r' | tail -1
)"

BASE_URL="$BASE_URL" ICAL_DAY="$ICAL_DAY" python3 <<'PY'
import datetime
import html as H
import os
import re
import subprocess
import sys
from pathlib import Path

base = os.environ.get("BASE_URL", "http://localhost:8080").rstrip("/")
ical_day = os.environ.get("ICAL_DAY", "").strip()
fails = 0


def ok(label: str, cond: bool) -> bool:
    global fails
    print(("PASS" if cond else "FAIL"), "-", label)
    if not cond:
        fails += 1
    return cond


def check_url(u: str, label: str) -> None:
    u = H.unescape(u)
    if u.startswith("/"):
        u = base + u
    elif u.startswith("?"):
        u = base + "/" + u
    out = subprocess.check_output(["curl", "-sI", u], text=True)
    headers = {
        l.split(":", 1)[0].lower(): l.split(":", 1)[1].strip()
        for l in out.splitlines()[1:]
        if ":" in l
    }
    ctype = headers.get("content-type", "")
    cdisp = headers.get("content-disposition", "")
    good = ("application/pdf" in ctype) or ("text/calendar" in ctype) or ("attachment" in cdisp.lower())
    ok(label, good)
    print(" ", out.splitlines()[0], "|", ctype, "|", (cdisp[:80] if cdisp else ""))


print("===== CALENDAR (logged out) =====")
html = Path("/tmp/emerson-cal-out.html").read_text(errors="replace")
ok("month grid / ca calendar", bool(re.search(r"church-admin-calendar|ca-calendar", html, re.I)))
ok("ca-today present", "ca-today" in html)
# Intentional: Planning Calendar edit link is public again (Google still gates the sheet).
# Do NOT require it to be hidden when logged out.
ok("Edit Planning Calendar present (public)", "Edit Planning Calendar" in html)
ok("This calendar PDF present", "This calendar PDF" in html)
ok("Yearly Planner dropdown", "Yearly Planner" in html or "yearplanner" in html)

print("\n===== CALENDAR (logged in) =====")
html = Path("/tmp/emerson-cal-in.html").read_text(errors="replace")
ok("logged in", bool(re.search(r"wp-admin-bar|Log out|logout", html, re.I)))
ok("Edit Planning Calendar present", "Edit Planning Calendar" in html)
ok("planning href /edit", bool(re.search(r"docs\.google\.com/spreadsheets/d/[^\"']+/edit", html)))
ok("Today button", "ca-today-button" in html or ">Today<" in html)
m = re.search(r'emerson-planning-calendar.*?href="([^"]+)"', html, re.S)
print("  planning:", m.group(1) if m else None)

print("\n===== PDF =====")
html = Path("/tmp/emerson-cal-out.html").read_text(errors="replace")
m = re.search(r'href="([^"]+)"[^>]*>\s*This calendar PDF', html)
ok("PDF href found", bool(m))
if m:
    check_url(m.group(1), "This calendar PDF")
for year in (datetime.date.today().year, datetime.date.today().year + 1):
    m = re.search(rf'value="({re.escape(base)}/\?[^"]*year={year}[^"]*)"', html)
    if not m:
        m = re.search(rf'value="(\?[^"]*year={year}[^"]*)"', html)
    if m:
        check_url(m.group(1), f"Year planner {year}")
    else:
        ok(f"Year planner {year}", False)

print("\n===== iCal via day-render =====")
nonce_m = re.search(r'var nonce\s*=\s*["\']([^"\']+)["\']', html)
nonce = nonce_m.group(1) if nonce_m else ""
print("  nonce:", nonce, "| day:", ical_day or "(none)")
if not ical_day:
    ok("upcoming event day for iCal", False)
else:
    raw = subprocess.check_output(
        [
            "curl",
            "-sS",
            "-X",
            "POST",
            f"{base}/wp-admin/admin-ajax.php",
            "--data-urlencode",
            "action=church_admin",
            "--data-urlencode",
            "method=calendar-day-render",
            "--data-urlencode",
            f"date={ical_day}",
            "--data-urlencode",
            f"nonce={nonce}",
        ],
        text=True,
    )
    ok(
        f"day-render {ical_day} has event",
        bool(re.search(r"Board Meeting|iCal|Sunday|Men|Womyn", raw, re.I)),
    )
    m = re.search(
        r"church_admin_download=ical(?:&#038;|&amp;|&)date_id=(\d+)(?:&#038;|&amp;|&)_task_nonce=([a-f0-9]+)",
        raw,
    )
    if not m:
        m = re.search(
            r"church_admin_download=ical[^\"\\]*date_id=(\d+)[^\"\\]*_task_nonce=([a-f0-9]+)",
            raw,
        )
    if m:
        u = f"{base}/?church_admin_download=ical&date_id={m.group(1)}&_task_nonce={m.group(2)}"
        check_url(u, f"iCal download ({ical_day})")
    else:
        print("  day-render snippet:", raw[:300].replace("\n", " "))
        ok(f"iCal href in day-render {ical_day}", False)

print("\n===== AJAX month-render =====")
today = datetime.date.today().isoformat()
raw = subprocess.check_output(
    [
        "curl",
        "-sS",
        "-X",
        "POST",
        f"{base}/wp-admin/admin-ajax.php",
        "--data-urlencode",
        "action=church_admin",
        "--data-urlencode",
        "method=calendar-render",
        "--data-urlencode",
        f"date={today}",
        "--data-urlencode",
        f"nonce={nonce}",
    ],
    text=True,
)
ok("month AJAX ca-today", "ca-today" in raw)
ok("month AJAX payload", "dates" in raw or "ca-events" in raw or "church-admin-calendar" in raw)

print("\n===== MEMBERS =====")
html = Path("/tmp/emerson-mem-in.html").read_text(errors="replace")
ok("directory", "church-admin-new-directory" in html)
ok("search", "ca-search-field" in html or "Search" in html)
ok("serving", bool(re.search(r"My serving|serving schedule|can_serve|Dates I can serve", html, re.I)))

print("\n===== REGISTER =====")
html = Path("/tmp/emerson-reg-in.html").read_text(errors="replace")
ok("Edit information", "Edit information" in html)
ok("no Edit address", "Edit address" not in html)
ok(
    "date fields",
    bool(re.search(r"date_of_birth|wedding_anniversary|datepicker|ca-dashicons-calendar", html, re.I)),
)
ok("people form", bool(re.search(r"ca-table|first_name|Person photo|household", html, re.I)))

print("\n===== SCHEDULE =====")
html = Path("/tmp/emerson-sched-in.html").read_text(errors="replace")
ok(
    "schedule calendar",
    bool(re.search(r"church-admin-calendar|ca-calendar|ca-list|emerson-schedule", html, re.I)),
)
ok(
    "service requests hooks",
    bool(
        re.search(
            r"Service Requests|Marked Available|emerson-service-requests|can serve|You can serve",
            html,
            re.I,
        )
    ),
)

print("\n===== HOME / OTHER =====")
home = subprocess.check_output(["curl", "-sL", f"{base}/"], text=True, errors="replace")
ok("home 200 body", len(home) > 1000 and "critical error" not in home.lower())
ok("home sermon or calendar hooks", bool(re.search(r"emerson|church-admin|sermon|youtube", home, re.I)))
code = subprocess.check_output(
    ["curl", "-sL", "-o", "/tmp/emerson-newcomer.html", "-w", "%{http_code}", f"{base}/contact-newcomer-information/"],
    text=True,
)
ok("newcomer page HTTP 200", code.strip() == "200")

print("\n===== SUMMARY =====")
print("FAILS:", fails)
sys.exit(1 if fails else 0)
PY

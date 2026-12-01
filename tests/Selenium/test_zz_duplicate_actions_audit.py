"""
Audit: no page shows the same action twice (Dec 2026, production bug: the
quiz page showed "Back to course" three times).

For every page below, per role, at desktop (1366 px) and mobile (390 px)
widths, it screenshots the page and collects the VISIBLE links and buttons
in the page content (the sidebar and top bar are left out). A duplicate is
the same label leading to the same place: the same href, or the same form
action and button value. Per-row actions in tables ("Edit" on each row) lead
to different places and are not duplicates.

Screenshots and duplicates-report.json go to <artifacts>/duplicate-audit/.
Runs last (test_zz_*) because it adds a certificate and a GCash transaction
to the disposable database.
"""
import json
import re
import sqlite3
import time
from datetime import datetime

from selenium.webdriver.common.by import By

from conftest import ARTIFACTS, _state, fixture, login, url

OUT = ARTIFACTS / "duplicate-audit"

COLLECT = r"""
const shown = el => { const r = el.getBoundingClientRect(); const s = getComputedStyle(el);
  return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none' && !el.closest('[hidden]'); };
const skip = el => el.closest('[data-flux-sidebar], aside, [data-flux-header], header, dialog:not([open]), template, nav[aria-label="Breadcrumb"]');
const label = el => (el.innerText || el.value || el.getAttribute('aria-label') || '').replace(/[←→›‹»«]/g, '')
  .replace(/\s+/g, ' ').trim().toLowerCase();
const out = [];
document.querySelectorAll('a[href], button, input[type=submit]').forEach((el, index) => {
  if (skip(el) || !shown(el)) return;
  const text = label(el); if (!text) return;
  let target;
  if (el.tagName === 'A') { target = 'href:' + new URL(el.getAttribute('href'), location.href).href.replace(/#.*$/, ''); }
  // Script buttons (open a menu, preview a row...) act on their own row: never a duplicate.
  else { const f = el.form; if (!f || (el.type || '').toLowerCase() === 'button') target = 'button#' + index;
         else target = 'form:' + (f.getAttribute('action') || location.href) + '|' + (el.name || '') + '=' + (el.value || ''); }
  out.push({text, target});
});
return out;
"""


def _duplicates(items):
    seen = {}
    for item in items:
        seen.setdefault((item["text"], item["target"]), 0)
        seen[(item["text"], item["target"])] += 1
    dupes = [{"label": text, "target": target, "count": n} for (text, target), n in seen.items() if n > 1]
    # Same visible "back to course" text twice is a duplicate even if one is the
    # breadcrumb-like header and the other the nav (same destination anyway).
    back = [i for i in items if i["text"].startswith("back to course")]
    if len(back) > 1 and not any(d["label"].startswith("back to course") for d in dupes):
        dupes.append({"label": "back to course", "target": "several", "count": len(back)})
    return dupes


def _seed():
    """A certificate (stu_cert_ok, course F) and a pending GCash transaction (stu_grant)."""
    db = sqlite3.connect(str(_state["runtime"] / "selenium.sqlite"))
    now = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    users = fixture("users")
    cur = db.cursor()
    cur.execute("INSERT INTO certificates (student_id, course_id, certificate_number, issued_date, status, created_at, updated_at)"
                " VALUES (?, ?, 'PATH-2026-09001', '2026-11-30', 'issued', ?, ?)",
                (users["stu_cert_ok"]["id"], fixture("courses", "f"), now, now))
    certificate = cur.lastrowid
    cur.execute("INSERT INTO transactions (student_id, course_id, transaction_no, amount, payment_method, status, created_at, updated_at)"
                " VALUES (?, ?, 'TXN-AUDIT-0001', 499, 'GCash QR', 'pending', ?, ?)",
                (users["stu_grant"]["id"], fixture("courses", "a"), now, now))
    transaction = cur.lastrowid
    # stu_outsider waits for a payment on course P: its preview lesson shows "View Transaction".
    cur.execute("INSERT INTO transactions (student_id, course_id, transaction_no, amount, payment_method, status, created_at, updated_at)"
                " VALUES (?, ?, 'TXN-AUDIT-0002', 499, 'GCash QR', 'pending', ?, ?)",
                (users["stu_outsider"]["id"], fixture("courses", "p"), now, now))
    # stu_cert_ok finished lesson 1 of course F, so the activity (lesson 2) opens.
    lesson = cur.execute("SELECT id FROM lessons WHERE course_id = ? AND lesson_order = 1", (fixture("courses", "f"),)).fetchone()[0]
    cur.execute("INSERT INTO lesson_progress (student_id, lesson_id, status, started_at, completed_at, created_at, updated_at)"
                " VALUES (?, ?, 'completed', ?, ?, ?, ?)", (users["stu_cert_ok"]["id"], lesson, now, now, now, now))
    db.commit()
    db.close()
    return certificate, transaction


def _pages(certificate, transaction):
    F = fixture
    stu = F("users")
    return {
        "stu_take": [
            ("learn course", f"/learn/{F('courses', 'a')}"),
            ("lesson 1", f"/lesson/{F('lessons', 'a1')}"),
            ("lesson 2", f"/lesson/{F('lessons', 'a2')}"),
            ("quiz lesson (take quiz)", f"/quiz/{F('quizzes', 'a')}/take"),
            ("assignments", "/student/assignments"),
            ("settings profile", "/settings/profile"),
            ("settings password", "/settings/security"),
        ],
        "stu_cert_ok": [
            ("course F lesson list", f"/learn/{F('courses', 'f')}"),
            ("activity lesson (last)", f"/student/assignments/{F('activities', 'f')}"),
            ("my certificates", "/my-certificates"),
            ("certificate", f"/certificate/{certificate}"),
        ],
        "stu_grant": [
            ("final quiz, no attempts left", f"/quiz/{F('quizzes', 'grant')}/take"),
            ("transactions", "/transactions"),
            ("GCash transaction", f"/transactions/{transaction}"),
            ("marketplace course", f"/marketplace/{F('courses', 'a')}"),
        ],
        "stu_outsider": [
            ("standalone assignment", f"/student/assignments/{F('assignments', 'a')}"),
            ("preview lesson, payment pending", f"/courses/{F('courses', 'p')}/preview/{F('lessons', 'p1')}"),
        ],
        "teacher": [
            ("quiz builder", f"/teacher/lessons/{F('lessons', 'b1')}/quiz"),
            ("course students", f"/teacher-courses/{F('courses', 'a')}/students"),
            ("view progress", f"/teacher/course/{F('courses', 'a')}/student/{stu['stu_take']['id']}/progress"),
            ("course lessons", f"/teacher/courses/{F('courses', 'a')}/lessons"),
            ("my courses", "/teacher/my-courses"),
            ("settings password", "/settings/security"),
        ],
        "teacher2": [
            ("view progress (grant)", f"/teacher/course/{F('courses', 'grant')}/student/{stu['stu_grant']['id']}/progress"),
        ],
        "dean": [
            ("quizzes", "/quizzes"),
            ("admin quiz create", "/quizzes/create"),
            ("admin quiz edit", f"/quizzes/{F('quizzes', 'a')}/edit"),
            ("courses", "/courses"),
            ("assignments", "/assignments"),
            ("student progress", "/student-progress"),
        ],
        "edp": [
            ("audit log", "/super-admin/audit-log"),
            ("transactions (admin)", "/super-admin/transactions"),
            ("users", "/users"),
            ("add user", "/users/create"),
            ("admin quiz create", "/quizzes/create"),
            ("certificates", "/certificates"),
            ("course reviews", "/course-reviews"),
            ("student applications", "/super-admin/student-applications"),
        ],
        None: [
            ("verify certificate (public)", "/verify-certificate?number=PATH-2026-09001"),
            ("verify unknown (public)", "/verify-certificate?number=PATH-1999-00000"),
        ],
    }


def test_no_page_shows_the_same_action_twice(driver, wait):
    OUT.mkdir(parents=True, exist_ok=True)
    certificate, transaction = _seed()
    report, problems = [], []

    for role, pages in _pages(certificate, transaction).items():
        driver.set_window_size(1366, 900)
        if role:
            login(driver, wait, role)
        else:
            driver.delete_all_cookies()
        for name, path in pages:
            for width, height in ((1366, 900), (390, 844)):
                driver.set_window_size(width, height)
                driver.get(url(path))
                wait.until(lambda d: d.execute_script("return document.readyState") == "complete")
                time.sleep(0.3)
                if "/user/confirm-password" in driver.current_url:
                    # Password settings ask to confirm the password first.
                    driver.find_element(By.NAME, "password").send_keys(_state["password"])
                    driver.find_element(By.NAME, "password").find_element(By.XPATH, "ancestor::form").submit()
                    wait.until(lambda d: "/user/confirm-password" not in d.current_url)
                    driver.get(url(path))
                    wait.until(lambda d: d.execute_script("return document.readyState") == "complete")
                    time.sleep(0.3)
                final = driver.current_url.replace(_state["base"], "")
                status = "ok" if final == path else "redirected to " + final
                items = driver.execute_script(COLLECT)
                dupes = _duplicates(items)
                slug = re.sub(r"[^a-z0-9]+", "-", f"{role or 'public'}-{name}-{width}".lower()).strip("-")
                driver.set_window_size(width, max(height, min(6000, driver.execute_script("return document.body.scrollHeight"))))
                driver.save_screenshot(str(OUT / f"{slug}.png"))
                # The app scrolls inside its main panel: also capture the bottom of the page
                # (lesson navigation, submit bars) at the real window size.
                driver.set_window_size(width, height)
                driver.execute_script(
                    "window.scrollTo(0, document.body.scrollHeight);"
                    "document.querySelectorAll('*').forEach(e => { if (e.scrollHeight > e.clientHeight + 4"
                    " && /(auto|scroll)/.test(getComputedStyle(e).overflowY)) e.scrollTop = e.scrollHeight; });")
                time.sleep(0.3)
                driver.save_screenshot(str(OUT / f"{slug}-bottom.png"))
                entry = {"role": role or "public", "page": name, "path": path, "width": width, "status": status,
                         "title": driver.title, "duplicates": dupes, "screenshot": f"{slug}.png"}
                report.append(entry)
                if dupes or status != "ok":
                    problems.append(entry)

    (OUT / "duplicates-report.json").write_text(json.dumps(report, indent=2), encoding="utf-8")
    assert not problems, json.dumps(problems, indent=2)

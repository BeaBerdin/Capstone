# Panel Revisions – Progress (as of 2026-12-01)

All commits are local on branch `Berdin`. Nothing is pushed or deployed;
production (learnpathwise.site) still runs `a914b87`.

## Commits
| Commit | Covers |
|---|---|
| `0402b27` | GCash QR payment alongside PayMongo: official QR (unchanged image), receipt upload, unique reference numbers, Super Admin approval + notification. |
| `84fcbb2` | Quiz Builder settings in both builders: questions per page (All/1/5/10), max attempts (Unlimited/1–10), grading (Highest/Average/Lowest). Old quizzes keep hidden "latest" grading. Migration `2026_12_01_100000`. |
| `8678268` | Retake policy: Average/Lowest close once passed; Highest stays open. Settings changes on published quizzes go to the Super Admin Audit Log. Migration `2026_12_01_110000`. |
| `2f42c9b` | Timed attempts stored in the database: autosave, timeout = submit saved answers (default) or score zero, attempt slot reserved at start, expired attempts finalized on page load + scheduled command. Migration `2026_12_01_120000`. MySQL concurrency check in `tests/Concurrency/`. |

Full suite after the last commit: 1,479 passed. `npm run build` OK.

## Local DB backups (`~/PathWise_DB_Backups/`)
- `pathwise_local_before_quiz_settings_20261201_100457.sql` (before migration 100000)
- `pathwise_local_before_audit_quiz_id_20261201_104947.sql` (before migration 110000)
- `pathwise_local_before_quiz_attempts_20261201_112442.sql` (before migration 120000)

All three migrations have been run on the local database only.

## What's left
- Browser check of the quiz settings, retake policy and timer on pathwise.test
  (checklist in the timer handoff: builders, autosave/refresh, tabs,
  auto-submit, score zero, never-returns, attempt limit, untimed quiz).
- Deploy when approved: take a DB backup first, run the 3 migrations, and
  upload the new build to both `public_html/build` and `pathwise_app/public/build`.
- Optional: add an hPanel cron job for `php artisan schedule:run` (every
  minute). No scheduler runs on production today; page-load finalization
  works without it.
- Remaining oral-defense corrections: not started.
- Unrelated uncommitted files (`docs/DEPLOYMENT_HOSTINGER.md`,
  `Student/dashboard.blade.php`, screenshots, etc.) are left untouched.

## 2026-12-01: everything done today (supersedes the "Deploy when approved" notes above)

**Production (https://learnpathwise.site) now runs `4c321a9`** on branch Berdin. Branch Berdin is pushed to
origin (with this file).

### Commits (in order)

| Commit | What | Deployed |
|---|---|---|
| 0402b27 | GCash QR payment next to PayMongo (`GCASH_QR_ENABLED`, official QR image byte-identical) | yes (in 1eec32e) |
| 84fcbb2 | Quiz Builder settings: questions per page, attempts, grading method | yes |
| 8678268 | Retake policy on the server; published quiz settings changes in the Audit Log | yes |
| 2f42c9b | Timed quiz attempts in the database (autosave, timeout handling) | yes |
| b1c1224 | Questions per page only 1 / 5 / 10 (legacy "All" kept until edited; new quizzes default 5) | yes |
| 3c87797 | Live password rules + show/hide on every password field | yes |
| a40aa2a | PathWise modals replace every alert / confirm / prompt (31 places) | yes |
| a768dd0 | Sequential lessons, enforced on the server (completed lessons stay open) | yes |
| 69059e7 | Certificate QR (page + PDF) + public verification page (VERIFIED / NOT VALID) | yes |
| 1eec32e | Teacher "Grant 1 extra attempt" per student per quiz (new table, Audit Log) | yes |
| bbe5f2f | Hotfix: Admin quiz form failed with "Published" checked (checkbox sent "on") | yes |
| 8cbc6e9 | Hotfix: one "Back to course" per lesson / quiz / activity page + duplicate-button audit | yes |
| 08bf1e7 | Lesson nav buttons in the PathWise palette (no green), Submit Quiz on the right, preview "View Transaction" purple | yes |
| 91ccda9 | Remaining student buttons in the palette: Retake Final Quiz purple, No Attempts Left grey (not clickable), View Transaction / Continue payment / View Certificate purple, Check payment status / Review Course white outlined; Delete my review stays red | yes |
| 41b6e30 | Teachers (and Admin / Super Admin managing the course) reset quiz attempts on the Quiz Results page: one student, or all who have not passed. Results never deleted (marked Reset, stop counting toward limit and grade); grants cleared; open timed attempt finalized first; certificates / completed courses unchanged; Audit Log. Migration `2026_12_01_140000` (additive) | yes |
| 4c321a9 | Course page quiz lesson row: "No Attempts Left" grey, not clickable; student dashboard marks reset attempts "Reset" | yes |

Deploy package (8cbc6e9 → 4c321a9): `Herd/deploy-2026-12-01-reset/DEPLOY_PLAN.md` (24 files, 1 migration, new build
`app-B2oUpfNR.css` for both build folders). `Herd/hotfix-2026-12-01-palette/` was superseded by it.
Tests: Pest 1,545; Selenium panel 10, integration 15, appendix 87, duplicate audit; MySQL concurrency check incl.
the new reset race (12 and 3×24 workers); migration up/down/up verified on MySQL.

### Deploys (all by Claude over SSH, with approval; files hash-verified after each)

| When (server time) | From → to | Package | Migrations | DB backup before (server; copy in the package folder on the server and in `~/PathWise_DB_Backups` locally) |
|---|---|---|---|---|
| ~16:00 | a914b87 → 1eec32e | `Herd/deploy-2026-12-01/` (87 files + build) | 4: `2026_12_01_100000`, `110000`, `120000`, `130000` (batch 29) | `storage/app/private/PathWise/2026-12-01-16-00-49.zip` (763 KB, 40 tables) |
| ~16:44 | 1eec32e → bbe5f2f | `Herd/hotfix-2026-12-01-quiz-published/` (2 files) | none | `2026-12-01-16-43-34.zip` (42 tables) |
| ~17:50 | bbe5f2f → 8cbc6e9 | `Herd/hotfix-2026-12-01-back-to-course/` (6 files; audit screenshots in `audit/`) | none | `2026-12-01-17-50-08.zip` (42 tables) |
| ~20:21 | 8cbc6e9 → 4c321a9 | `Herd/deploy-2026-12-01-reset/` (24 files + build) | 1: `2026_12_01_140000` (batch 30) | `2026-12-01-20-20-54.zip` (769 KB, 42 tables) |

Rollback copies on the server: `~/deploy-2026-12-01/rollback-a914b87-*` (code, both builds, .env),
`~/hotfix-2026-12-01/rollback-1eec32e.tar`, `~/hotfix-2026-12-01b/rollback-bbe5f2f.tar`,
`~/deploy-2026-12-01c/rollback-8cbc6e9.tar` + `manifest-8cbc6e9.json` (also `migrate:rollback --step=1`, delete the 4 new files).
Live build in both folders: `app-B2oUpfNR.css`, `app-DvC-2JeT.js` (older CSS files stay on disk). `APP_URL=https://learnpathwise.site`.

### Live checks done by Claude (read-only)

- Pre-deploy: server files, migrations and both build manifests matched a914b87 exactly.
- After 1eec32e: pages load; no new log errors; certificate QR in a live PDF decodes to
  `https://learnpathwise.site/verify-certificate?number=PATH-2026-00006`; issued → VERIFIED, revoked
  (PATH-2026-00001) → NOT VALID; no emails on the page; 47 existing quizzes kept legacy settings; no
  student lost a completed lesson (27 enrollments checked); GCash enabled.
- Note: Hostinger's CDN re-compresses images; the served GCash QR is not byte-identical but decodes to the
  identical payment data (the file on the server is byte-identical).
- After bbe5f2f: the Create Quiz checkbox renders `value="1"`.
- After 8cbc6e9: quiz lesson, final quiz, middle and last lesson each show "Back to course" exactly once
  (rendered on the server in a rolled-back transaction; no data changed).
- After 4c321a9 (R-1..R-5): pages 200 with the new CSS, no new log lines; migration ran, no resets yet, all reset
  markers NULL; reset routes registered; each teacher's Quiz Results page (rendered in a rolled-back transaction)
  shows the expected reset buttons, quiz bars and counts; every student's grade, attempts used and limit identical
  before and after the deploy (12 student × quiz pairs), results / completed courses / certificates unchanged.

### Tests at 4c321a9

Pest 1,545 passed. Selenium: appendix 87, integration 15, panel 10, duplicate-action audit. MySQL concurrency
check (incl. reset race) passed. Run the Selenium files separately (they share fixture state in one session).

### Still to do (by the user, on production, with demo accounts)

- Live checks from `deploy-2026-12-01/DEPLOY_PLAN.md` that change data: L-2/L-3 (GCash purchase + approve),
  L-4 to L-8 (quiz settings, timer, attempts, audit), L-9 to L-16 (passwords, modals, quiz review),
  L-17 to L-22 (sequential lessons, certificate scan), L-25 to L-31 (grant extra attempt).
- H-3 to H-5 (admin quiz form create/edit) and B-3 to B-5 (Back to course, desktop + phone).
- P-1 to P-5 (button colours) and R-6 to R-12 (reset attempts) from `deploy-2026-12-01-reset/DEPLOY_PLAN.md`.
- Delete the demo/test data afterwards.

### Open / optional


- Admin / Super Admin "Grant extra attempt" button (server allows it; no admin page has the button). Skipped on request.
- Optional hPanel cron for `php artisan schedule:run` (not needed; timed attempts finalize on page load).
- Optional: turn off CDN image optimization if the GCash QR must be served byte-identical.
- Remaining oral-defense corrections: not started.
- Unrelated uncommitted files (`docs/DEPLOYMENT_HOSTINGER.md`, `Student/dashboard.blade.php`, screenshots,
  `deploy.zip`, etc.) are left untouched.

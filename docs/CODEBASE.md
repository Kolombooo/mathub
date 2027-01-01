# MatHub codebase guide (for Claude Code agents)

Orientation doc: what exists, where it lives, how requests flow, and which rules you must not break. Read this before editing. Facts here were taken from the code; when code and doc disagree, trust the code and fix the doc.

## Index

1. [What MatHub is](#1-what-mathub-is)
2. [Tech stack and commands](#2-tech-stack-and-commands)
3. [Repository map](#3-repository-map)
4. [Request lifecycle and routing](#4-request-lifecycle-and-routing)
5. [Data on disk](#5-data-on-disk)
6. [Backend classes (`src/`)](#6-backend-classes-src)
7. [Teacher JSON API (`/newadmin/api`)](#7-teacher-json-api-newadminapi)
8. [Student-facing site and assignment runtime](#8-student-facing-site-and-assignment-runtime)
9. [Assignments domain model](#9-assignments-domain-model)
10. [Student progress records (SPR) and encryption](#10-student-progress-records-spr-and-encryption)
11. [MCP server and OAuth (Claude grading helper)](#11-mcp-server-and-oauth-claude-grading-helper)
12. [Frontend SPA (`frontend/`)](#12-frontend-spa-frontend)
13. [i18n](#13-i18n)
14. [Security model and invariants](#14-security-model-and-invariants)
15. [Common tasks (recipes)](#15-common-tasks-recipes)
16. [Testing](#16-testing)
17. [Other docs](#17-other-docs)

---

## 1. What MatHub is

A self-hosted site for **one teacher**. Two audiences:

- **Teacher** works in the dashboard `/newadmin` (React SPA + JSON API): classes → topics → materials (Markdown), student progress records, an exam *paper* library, exams, marking, Claude connections.
- **Students** have no accounts. They browse published classes/topics/materials on server-rendered pages, or type an **exam code** on the home page, then their name, then sit the exam in one page.

There is **no database**. Everything is JSON/Markdown files under `content/` and `data/` (back up by copying both). PHP is plain, hand-routed, no framework.

## 2. Tech stack and commands

| Layer | Tech |
|---|---|
| Backend | PHP 8.2+, no framework. Composer deps: `league/commonmark` (Markdown), `dompdf/dompdf` (PDF export), `maennchen/zipstream-php` (ZIP streaming). Extensions: `mbstring`, `dom`, `zlib`, `sodium` (SPR). Classes are loaded by Composer **classmap** autoload of `src/`. |
| Teacher UI | React 18 + TypeScript + Ant Design 5 + react-router 6, built with Vite into `public/assets/newadmin/` (git-ignored). |
| Student UI | Server-rendered PHP views (`src/views/`) + hand-written vanilla JS/CSS in `public/assets/`. Vendored: Fabric.js (draw questions), CodeMirror 6 bundle (code exams). |
| Deploy | `Dockerfile` (node build stage + `php:8.2-apache`), `docker-compose.yml` (volumes `mathub_content`, `mathub_data`; external network `proxy_network`), Apache vhost in `docker/`. |

```bash
composer install                                   # PHP deps
composer dump-autoload                             # REQUIRED after adding/moving any class file in src/ (classmap)
php -S localhost:8000 -t public public/router.php  # dev server (router.php serves static files, else index.php)
cd frontend && npm ci && npm run build             # build SPA -> public/assets/newadmin/ (also runs tsc)
cd frontend && npm run typecheck                   # tsc only
cd frontend && npx vite build --watch              # rebuild on save (vite dev proxies /newadmin/api and /media to :8000)
php tests/mcp_isolation.php                        # MCP isolation, see §16
php tests/security.php                             # rate limiter, client IP, backup exclusions
php tools/mcp-token.php create|list|revoke <...>   # manage MCP access tokens from CLI
```

Default login on first run: `teacher` / `changeme` (SPA forces a password change). Env vars: `MATHUB_CONTENT_DIR`, `MATHUB_DATA_DIR` (override storage roots), `MATHUB_LANG` (default UI language, default Czech), `MATHUB_PUBLIC_URL` (public https base URL for OAuth/MCP behind a proxy), `MATHUB_LIVE_INPUT=0` (disable live `input()` in code exams), `MATHUB_PYODIDE_URL` (self-host Pyodide, must end in `/`), `MATHUB_TRUSTED_PROXIES` (comma-separated IPs/CIDRs of reverse proxies whose `X-Forwarded-For` is believed; `none` = nobody; default: private/loopback addresses).

## 3. Repository map

```
public/                 Web root (only this is served)
  index.php             Front controller: sessionless branches, then session + routing
  router.php            Dev-server router (php -S)
  .htaccess             Rewrites to index.php; passes Authorization header; upload limits; caching
  assets/               style.css (student site), theme.js, exam.js, exam_guard.js, exam_code.js,
                        exam_essay.js, vendor/ (fabric, codeeditor), newadmin/ (built SPA, ignored)
src/                    PHP classes (classmap autoloaded)
  Config.php            Storage roots (content/, data/, users.json) honoring env overrides
  Auth.php              Single teacher account in data/users.json; session login
  Csrf.php              Session CSRF token
  I18n.php              lang/*.json lookup (student pages + server messages)
  View.php              Tiny template renderer + helpers (e, tr, asset, fileSize)
  Markdown.php          CommonMark -> HTML, heading ids/TOC
  Storage.php           Classes/topics/materials/uploads on disk (+ StorageException)
  Assignments.php             Papers ("exam content"), exams, submissions, scoring, guard events, drafts, essay sanitizer
  Spr.php               Encrypted student records + roster matching
  Audit.php             Append-only audit log (data/audit.jsonl) of teacher changes
  Backup.php            Streamed ZIP backup of content/ + data/
  Migration.php         Encrypted whole-site export/import with conflict report (Settings → Migration)
  SubmissionExport.php  ZIP of PDFs / source files
  Mcp/                  MCP server, gateway, OAuth, tokens, drafts (see §11)
  routes/               newadmin.php (teacher API+SPA shell), assignments_public.php, mcp.php, oauth.php
  views/                layout, home, class, topic, material, exam, 404
  runner/code_runner.html  Sandboxed iframe that runs student code in the browser
frontend/               Teacher SPA source (see §12)
lang/                   en.json, cs.json (server-side/student strings)
content/                Classes/topics/materials (runtime data, git-ignored except .htaccess)
data/                   users, exams, papers, SPR keys, MCP state (runtime data, mostly git-ignored)
docker/ Dockerfile docker-compose.yml   Deployment
tests/mcp_isolation.php Isolation test
tools/                  mcp-token.php (CLI), codeeditor/ (how to rebuild the CodeMirror bundle)
docs/                   This guide + connect-claude.md
README.md PRODUCT.md DESIGN.md .impeccable/   Feature docs, product context, design system
```

## 4. Request lifecycle and routing

`public/index.php` is the single entry point. Order matters:

1. **`/mcp`** (exact path) → `src/routes/mcp.php`, **no session started**. Exits.
2. **`/oauth/*` and `/.well-known/oauth-*`** → `src/routes/oauth.php`, also sessionless. Exits.
3. `session_start()`, `View::init`, `Auth::ensureUserExists()` (creates default teacher), `Assignments::migrate()` (idempotent migrations, marker files in `data/`).
4. Helpers defined: `redirect`, `jsonResponse`, `requireCsrf` (form `csrf_token`), `notFound`. Path is split into `$segments`/`$decoded` (URL-decoded).
5. `require src/routes/newadmin.php` — returns immediately unless `$decoded[0] === 'newadmin'`.
6. Public routes: `GET /` (home with class list + exam-code form), `src/routes/assignments_public.php` (all `/exams/...`), `GET /class/{class}`, `/class/{class}/{topic}`, `/class/{class}/{topic}/{material}`, `GET /media/{class}/{topic}/{file}` (serves uploads via `Storage::mediaPath`).
7. `GET /admin...` → redirect to `/newadmin` (old panel removed). Anything else → 404 view.

Routing style everywhere: `if ($method === 'X' && count($decoded) === N && $decoded[0] === '...')`. No router library; add routes by adding such blocks.

## 5. Data on disk

Paths come from `Config` (env-overridable). Never hardcode `content/`/`data/`.

```
content/<class-slug>/meta.json                  {title, lang, ...}      (old per-class exam code here is unused)
content/<class-slug>/<topic-slug>/meta.json     {title, lang, material order}
content/<class-slug>/<topic-slug>/<material>.md Markdown; title/slug managed by Storage
content/<class-slug>/<topic-slug>/files/        uploaded images/PDFs (served via /media/...)
content/<class-slug>/spr.enc                    ENCRYPTED student list + records (libsodium)

data/users.json                    {username, password_hash}
data/spr_keys.json                 wrapped master key (password-wrapped + recovery-code-wrapped)
data/exam_contents/<id>.json       "Papers": the reusable question sets (variants A, B, ...)
data/exams/<exam-id>/exam.json     An assignment (any type; folder keeps its old name): title, published, lang, contentId, codes per variant, settings, roster
data/exams/<exam-id>/submissions/<sid>.json   One attempt (random 20-hex sid)
data/exams/<exam-id>/files/        Files uploaded with submissions (e.g. drawings)
data/exams/<exam-id>/drafts/<sid>.json        Code autosave drafts
data/mcp/tokens.json, oauth.json   MCP bearer tokens / OAuth state (hashed)
data/mcp/drafts/<exam>/<sid>.json  Marks staged by Claude (suggestions only)
data/migrations/                   staging-<id>/ (decrypted import awaiting a decision, pruned after 1 h) and undo-<time>/ (what an import replaced, pruned after 30 days); never in backups/exports
data/.exam_architecture_v2, .exam_global_v3, .exam_migrate.lock   migration markers/lock
```

Rules: slugs come from `Storage::slugify` + uniqueness helpers; writes are atomic (`writeJson`, temp+rename); submissions are changed only under a file lock via `Assignments::mutateSubmission`. Reserved exam ids: `enter`, `code-runner` (they collide with routes).

## 6. Backend classes (`src/`)

- **`Storage`** — class/topic/material/upload CRUD (`listClasses`, `createClass`, `renameClass`, `deleteClass`, `get/setClassLang`, `listTopics`, `reorderTopics`, `createTopic`, `renameTopic`, `deleteTopic`, `listMaterials`, `getMaterialContent`, `saveMaterial`, `deleteMaterial`, `reorderMaterials`, `saveUpload`, `listUploads`, `deleteUpload`, `mediaPath`). Throws `StorageException` (user-facing message) on validation errors. `mediaPath` is the guard for path traversal on `/media`.
- **`Assignments`** (largest file, ~1750 lines) — sections: paths/ids; **contents/papers** (`listContents`, `getContent`, `createContent`, `saveContent`, `duplicateContent`, `deleteContent`, variants: `addVariant`/`deleteVariant`/`exportVariant`/`importVariant`, `contentMaxScore`); **assignments** (`createAssignment`, `getAssignment`, `listAssignments`, `saveAssignment`, `setPublished`, `deleteAssignment`, codes: `assignCodes`/`generateCode`/`findByCode`, `attachContent`, roster: `rosterOf`/`setRoster`/`assignmentsForClass`, `submissionStats`); `migrate()`; **question normalization** (`normalizeQuestions`, `publicAssignment` strips correct answers); **submissions** (`createSubmission`, `getSubmission`, `mutateSubmission` (locked RMW), `saveSubmission`, `listSubmissions`, `deleteSubmission`, `submit`, `totalScore`); **guard events** (`addBeaconEvent`, `addHeartbeat`, `flagSummary`, `describeEvent`, `cleanEvents`); files (`submissionFile`); **drafts** (`readDraft`, `saveDraft`, `closeDraft`); **essay** (`cleanEssayHtml` allow-list sanitizer, `essayText`, `essayStats`); **`autoScore`** (automatic grading per question type).
- **`Accounts`** — optional student accounts (`data/accounts.json`: `enabled`, `gatedClasses`, `accounts[{id,email,passwordHash,oauth[],link{class,studentId}}]`, login throttle). Off by default; toggled in Settings → Accounts. Email + Argon2id/bcrypt hash, no email verification; `oauth` is reserved for the later OAuth sign-in. The teacher links an account to a class student (ids only). `gates($assignment)` = accounts on and the roster class is login-only: then `/assignments/enter`, the assignment page and `/start` need a logged-in account on the roster, and the student comes from the account, not the form. Members open their assignments from the home page without a code; `assignmentsFor` lists them with the marked score/percent. **Default password**: `defaultPassword` (Settings → Accounts, `PUT accounts/default-password`); a student who logs in/registers with it gets `$_SESSION['account_must_change']` and `public/index.php` redirects everything to `/account/password` until `Accounts::changePassword` succeeds (any logged-in student can also change their password there, via the nav link). Public routes `/account/login|register|logout|password` (`src/routes/accounts_public.php`, 404 while off); teacher API `GET accounts`, `PUT accounts/settings`, `PUT accounts/classes/{c}`, `PUT accounts/{id}/link`, `DELETE accounts/{id}`; SPA page `Accounts.tsx` (polled every 5 s) + `AccountsSettings.tsx`.
- **`Spr`** — see §10.
- **`Auth`** — teacher accounts in `data/users.json` (`{users:[{username,name,password_hash,role}]}`; the legacy single-account file is upgraded on read). Username is fixed, name editable; `teacher` is the **superuser** (`isSuperuser`) and the only one who manages accounts (`create`, `delete`, `setPassword`, `listUsers`; API `teachers`, own name via `PUT account/profile`). `attempt`, `verifyCredentials` (no session side effects; used by OAuth consent), `changePassword`, `resetPassword` (superuser recovery), `usesDefaultPassword`, `currentUser`, `username`, `name`, `nameOf`, `isLoggedIn`, `logout`. **Signing**: marking (`PUT …/submissions/{sid}` `action: mark`, bulk Claude-draft accept) stores `markedBy` (username) + `markedByName` on the submission; unmark/unlock clear it. Shown in Marking, the results table and the CSV (`Marked by`).
- **`Migration`** — moves a whole site to another instance. `export($key)` streams ONE encrypted file (`MHMIG1` + Argon2id salt + libsodium secretstream of a simple entry stream; no ZIP) with everything in `content/` and `data/` **including MCP tokens/OAuth state and the wrapped record keys**, minus sessions, throttle files, locks and `data/migrations/`. Import is two steps: `analyze($file,$key)` decrypts into `data/migrations/staging-<id>/` (path-traversal checked) and compares item by item (class, paper, assignment with submissions and Claude drafts, `accounts` = users + `spr_keys.json` + the `spr.enc` of migrated classes, student accounts, preferences, connections, audit, language files, other) → `new` / `identical` (ignored) / `conflict`; `apply($id,$choices)` imports new items and, per conflict, keeps `current` (default) or takes `migrated`. Replaced files are moved to `data/migrations/undo-<time>/`. Student records only open with their own keys, so they follow the `accounts` choice (warnings when they cannot). Imported assignments whose codes clash get new codes. Teacher API (superuser only, password re-asked for export and apply, throttled): `POST migration/export` (form POST, `key`, `password`), `POST migration/analyze` (multipart `file`, `key`), `GET|DELETE migration/import/{id}`, `POST migration/import/{id}` (`choices`, `password`; logs out when accounts were replaced). SPA `MigrationSettings.tsx`. `.htaccess` raises upload limits for `migration/analyze`.
- **`Audit`** — append-only log `data/audit.jsonl` (one JSON line per change: `ts,user,kind,verb,action,target,label,detail`). `kind` = setting|class|student|assignment|paper|account, `verb` = create|update|delete. `na_out()` in `newadmin.php` calls `Audit::after` for every successful non-GET API call (`Audit::before` captures the title first, so deletes keep a label); `Audit::describe` is the one place mapping routes to entries, so a new mutating endpoint must be added there. Stores ids/titles/changed field names only, never passwords, student names or record text (the SPR is encrypted, this file is not). Repeated identical updates within 5 min are collapsed. Read with `GET audit?kind=&user=&q=&limit=&offset=` (superuser only); SPA Settings → Audit log (`AuditSettings.tsx`).
- **`I18n`** — `ui($englishText, $params)` for server messages (key = English text), `t($lang,$key)`, `group($lang,$prefix)` (exam page strings), `available()`, `defaultLang()`.
- **`View`** — `init`, `render($template,$vars,$layout)`, `e`, `tr`, `jsq`, `asset($path)` (adds `?v=mtime` cache-buster), `fileSize`.
- **`Markdown`** — `toHtml`, `extractHeadings` (TOC).
- **`SubmissionExport`** — `stream($examId,$sids)`: ZIP built on the fly; PDF (dompdf) per student for written/essay, one folder with source files per student for code exams.

## 7. Teacher JSON API (`/newadmin/api`)

Defined in `src/routes/newadmin.php` (~1150 lines). `GET /newadmin/...` (non-api) serves the SPA shell HTML (loads `app.js`/`app.css` from `public/assets/newadmin/`, shows a "build the frontend" notice if missing).

Conventions:
- Every non-GET request requires the CSRF token (`X-CSRF-Token` header or `csrf_token` field) → else 400 `{csrf:true}`. JSON bodies via `na_body()`.
- Auth: everything except `session`, `login`, `recover` requires login (401 `{authRequired:true}`; the SPA then shows the login screen). Student-record endpoints additionally need `Spr::isUnlocked()` else 423 `{locked:true}` (`na_locked()`).
- Helpers: `na_out`, `na_err`, `na_str`, `na_slug` (rejects `/`, `\`, NUL, dot-names, >200 chars), `na_class`, `na_topic`. All data access goes through `Storage`/`Assignments`/`Spr`/`Auth` — **the route file must never touch `content/` or `data/` directly**.
- Errors: `StorageException` → `{error: message}` (+ optional `field`).

Endpoints (prefix `/newadmin/api/`):

| Area | Endpoints |
|---|---|
| Session/auth | `GET session`; `POST login`, `recover`, `logout`; `POST account/password`; `GET recovery-code/current`; `POST recovery-code/acknowledge`, `recovery-code/regenerate` |
| Language files | `GET languages`; `GET/PUT/DELETE languages/{code}` (raw `lang/<code>.json` text; edits are saved as `data/lang/<code>.json`, which overrides the shipped file; DELETE restores it) |
| Preferences | `GET/PUT preferences` (merge of whitelisted keys, see `Preferences`) |
| Claude/MCP | `GET mcp` (url + connections); `POST mcp/tokens`; `DELETE mcp/connections/{id}` |
| Overview | `GET nav` (class list + toMark badge); `GET today` (also `backup` reminder state); `GET storage` (`Storage::usage`: sizes of content/ and data/ by category + 10 largest uploads, plus `backup`); `POST storage/backup` (`Backup::stream`: ZIP of content/ + data/, minus MCP tokens/OAuth state, locks, temp files; stamps `data/backup.json`); `PUT storage/backup-reminder` (`{days}`, 0 = off, default 30; `Backup::reminder()` is `due` when the last backup, or the first visit if there never was one, is older); `GET search?q=` (titles of classes, topics, materials, papers, assignments and, while unlocked, students; accent/case-insensitive; returns SPA paths) |
| Classes | `GET/POST classes`; `GET/PUT/DELETE classes/{c}` |
| Topics | `…/classes/{c}/topics` (GET/POST), `POST …/topics/order`, `…/topics/{t}` (GET/PUT/DELETE) |
| Materials | `…/topics/{t}/materials` (GET/POST), `POST …/materials/order`, `…/materials/{m}` (GET/PUT/DELETE) |
| Uploads | `…/topics/{t}/uploads` (GET/POST), `DELETE …/uploads/{file}` |
| Students (SPR, needs unlock) | `…/classes/{c}/students` (GET, POST bulk add by names), `…/students/{id}` (GET/PUT rename/DELETE), `…/students/{id}/records` (POST), `…/records/{rid}` (PUT/DELETE) |
| Papers | `GET/POST papers`; `GET/PUT/DELETE papers/{id}` (`?variant=`); `POST papers/{id}/duplicate`; `POST papers/{id}/variants`; `DELETE papers/{id}/variants/{key}`; `GET papers/{id}/variants/{key}/export`; `POST …/import` |
| Assignments | `GET/POST assignments`; `GET assignments/options`; `GET/PUT/DELETE assignments/{id}`; `POST assignments/{id}/publish`; `POST assignments/{id}/paper` (attach or create paper); `GET assignments/{id}/results` (rows + `notSubmitted` (roster students with no handed-in attempt) + `questionStats` from `Assignments::questionStats`: per variant/question average, blank/unmarked counts, option counts, common wrong answers); `POST assignments/{id}/results/export` (form POST, CSV download: `scope` marked|finished|all, `delimiter`, `perQuestion`, `percent`, `grade`, `late`, `comment`; UTF-8 BOM, formula-defused cells); `POST assignments/{id}/claude-drafts/accept` (bulk: `Assignments::markFromDraft` applies each staged draft over the auto-scores and marks it; drafts leaving a question unscored are skipped) |
| Submissions | `POST assignments/{id}/submissions/export` (ZIP), `force-submit`, `bulk-unlock`, `auto-assign`, `bulk-delete`; `GET/PUT/DELETE assignments/{id}/submissions/{sid}` (PUT = save scores/comment, `action: mark` marks it and returns `next`); `GET …/{sid}/files/{name}`; `DELETE …/{sid}/claude-draft`; `POST …/{sid}/assign`; `bulk-unmark` (keeps marks, status back to `submitted`, = "Save and reopen"); `bulk-unlock`/`…/{sid}/unlock` take `outdate: true` for **Additional work** (marks are kept, `outdated`+`previousScores` set; cleared when the submission is marked again) |

Bulk **Change status** menu on the results tab: Force submit, Additional work (unlock with extra time, old marks kept but shown as outdated in results and marking), Remove marked status.

Marking flow: a submission has `status` `working` → `submitted` → `marked`. Marking queue = `submitted` submissions ordered by `submittedAt`; the GET response includes `questions`, `queue`, `queuePosition`, `claudeDraft` (from `McpDrafts`), `liveDraft`.

## 8. Student-facing site and assignment runtime

Server-rendered pages: `views/home.php` (class list + code form), `class.php`, `topic.php`, `material.php` (Markdown → HTML + TOC), `assignment.php`, `404.php`, wrapped by `layout.php` (theme toggle, `public/assets/style.css`, `theme.js`). Language per class/topic (`Storage::getClassLang/getTopicLang`).

Assignment routes (`src/routes/assignments_public.php`):

| Route | Purpose |
|---|---|
| `POST /assignments/enter` | Code → `Assignments::findByCode`; if the exam is published, stores variant in `$_SESSION['assignments_unlocked'][examId]` and redirects to `/assignments/{id}`; wrong code sleeps 0.5 s |
| `POST /assignments/enter` with a `#` prefix | **Free editor**: `#CODE` (published *code* assignment) → `/assignments/free/{id}` (its tasks), lone `#` → `/assignments/free` (blank Python/JS editor). View `free.php`, client `exam_free.js` reusing `exam_code.js` (`api.free`). No attempt, submission, time limit, guard or server save; code lives in localStorage. `free`/`csrf` are reserved ids |
| `GET /assignments/{id}` | Exam page (needs unlock; sends COOP/COEP headers for code exams when live input is on) |
| `GET /assignments/code-runner` | Serves `src/runner/code_runner.html` with cross-origin isolation headers |
| `POST /assignments/{id}/start` | Create or resume (`resume=<sid>`) an attempt; returns exam **without correct answers** + server time + drafts |
| `POST /assignments/{id}/event/{sid}` | Heartbeat (every 10 s) and `page_closed` beacon |
| `POST /assignments/{id}/save/{sid}` | Code autosave (per-student file, no shared lock, releases session lock) |
| `POST /assignments/{id}/submit/{sid}` | Single multipart submit (answers JSON in `payload` + files). Response never contains a score |

The random `sid` is the only credential for an attempt.

Client scripts: `exam.js` (state, localStorage draft, rendering of question types, single submit, `MathubExamGuard` registry), `exam_guard.js` (visibility, fullscreen, page close), `exam_code.js` (full-page IDE for code assignments: task sidebar with submit at the bottom, CodeMirror editor over a console with the run buttons, draggable border remembered in localStorage; runner iframe/worker, live console), `exam_essay.js` (rich editor, paste restriction, word/letter count). Code runs only in the browser (sandboxed iframe + Web Worker; Python via Pyodide from CDN, JS native). The server never executes student code.

## 9. Assignments domain model

- **Paper** (a.k.a. "exam content", `data/exam_contents/<id>.json`): `title`, `kind` (`written` | `code` | `essay`, fixed at creation), `variants: [{key:'A', questions:[...]}, ...]` (legacy files with only `questions` are normalized to variant A; `content['questions']` mirrors variant A). One paper can serve many exams; a paper used by an exam can't be deleted; a paper with submissions is locked.
- **Question types** (`Assignments::TYPES`): `radio`, `checkbox`, `select`, `short_text`, `number`, `long_text`, `match` (connect A to B, shuffled per student, partial credit), `draw` (Fabric.js canvas, stored as image file), `code` (python/javascript, `starter`, `description` Markdown, `chat` flag reserved/unimplemented), `essay` (HTML answer). Kind restricts types (`typesForKind`). Optional correct answers (`accepted[]`, `tolerance` for numbers). `long_text`, `draw`, `code`, `essay` and answerless questions are scored by hand; others by `Assignments::autoScore`.
- **Assignment** (`data/exams/<id>/exam.json`; the on-disk names are unchanged so existing data stays intact): global (not tied to a class/topic), own `lang`, `published`, `contentId`, a **code per variant** (unique; regenerate any time), `settings` (`monitor`, `fullscreen`, `timeLimitMin`; defaults in `Assignments::DEFAULT_SETTINGS`), optional **roster** snapshot (students pick their name from the list and the submission is tied to an SPR student id).
- **Assignment types** (`type` in `exam.json`; a missing `type` means `exam`, so old files need no migration; read it with `Assignments::typeOf`):
  - `exam`: exactly the original behaviour: time limit, guard (monitor/fullscreen), one submit, no revisiting.
  - `classwork`: no time limit, no guard. Open while published; unpublishing closes it. Every answer is autosaved on the server.
  - `homework`: like classwork plus `dueAt` (unix seconds). Handing in after `dueAt` is allowed but flagged (`late`, `overtimeSec`, a `late_submit` event with `due: true`).
  - **Schedule** (all types, off by default): `schedule: {enabled, opensAt, closesAt}` on the assignment (`scheduleOf`, `scheduleState` = open|before|after, `saveSchedule`). `Assignments::isOpen` = published AND inside the schedule; every student-facing gate (`enter`, free editor, page, `start`, `Accounts::assignmentsFor`) uses it instead of `published`. Already-running attempts can still autosave/submit. Right code but outside the window: the home page shows a plain info notice (`assignments_code_info`).
  - **Grading** (per assignment): `grading: {gradesEnabled (default off), grades [{label,min%}] (default Czech 1-5), showPercent (default on), latePenaltyPct (0 = off)}` (`gradingOf`, `saveGrading`, `gradeFor`). Percent/grade appear in marking, results and the CSV export; the late penalty is only a hint in marking, it never changes saved marks. Both settings travel in the assignment `PUT` as `schedule` and `grading`.
  - `Assignments::settingsOf` forces `monitor=false, fullscreen=false, timeLimitMin=0` for non-exam types, so the student runtime and the server both ignore those settings.
  - **Revisiting** (classwork/homework): the student enters the code and the same name again; `Assignments::findSubmissionFor` finds the attempt (roster: by student id; free choice: by normalised name). A working attempt resumes with its autosaved answers (`answersForStudent`); a submitted one comes back `readOnly` (no scores, no correct answers; drawings via `GET /assignments/{id}/file/{sid}/{qid}.png`, non-exam only). Autosave goes through `saveDraft`, which for non-exam types stores every question (`{value, at}`; code keeps `{code, at}`; a drawing stores its PNG as the answer file plus the Fabric JSON in the draft).
  - **Unlock** (all types): `Assignments::unlockSubmission` turns a `submitted`/`marked` submission back into `working` (answers kept, `unlockedAt` set, late flags cleared, an `unlocked` server event, draft rebuilt). Timed exams give the student `minutes` from now (`reopenUntil`). An unlocked exam attempt is found again by name; an ordinary exam still starts a fresh attempt.
  - **Extra time** (exams with a limit, only while published/working): `extraMinutes` on the assignment (everyone) and on a submission (one student); `Assignments::deadlineAt` = start + limit + both extras (or `reopenUntil`). `/start` returns `deadlineAt` + `serverTime`; the browser asks `POST /assignments/{id}/time/{sid}` once a minute and when its timer reaches zero, and only auto-submits if the deadline did not move. Server-side `late_submit` uses the same deadline (60 s grace). Teacher API: `POST assignments/{id}/extra-time`, `POST assignments/{id}/submissions/{sid}/extra-time`, `POST …/{sid}/unlock`.
- **Task**: one item of a code paper (a `code` question), shown in the student's sidebar. It used to be called "assignment"; the MCP tools `list_assignments`/`get_assignment` (and their `examId` field) keep their names and mean what is now an Assignment.
- **Submission** (`submissions/<sid>.json`): `id, firstName, lastName, studentId, studentClass, variant, status, startedAt, submittedAt, answers, scores, comment, qComments (optional per-task teacher comments, `{questionId: text}`), chats (reserved), events[]`.
- **Anti-cheating events**: client may report `left_page`, `fullscreen_exit`, `paste_blocked`; server-only types (`SERVER_TYPES`: `page_closed`, `heartbeat_lost`, `guard_missing`, `late_submit`) are discarded if sent by the client. Heartbeat gap > 45 s → `heartbeat_lost`; time limit has a 60 s grace then `late_submit`.
- **Essay HTML** is rebuilt from an allow-list by `Assignments::cleanEssayHtml` (few tags/styles, only `data:image/...`); never store raw essay HTML. Max 8 MB.
- **Migrations**: `Assignments::migrate()` runs on each request, guarded by markers (`.exam_architecture_v2` per-class → content-based; `.exam_global_v3` per-class dirs → global exams). Non-destructive.

## 10. Student progress records (SPR) and encryption

`Spr` stores per-class student lists and Markdown records in `content/<class>/spr.enc`, encrypted with libsodium secretbox. Envelope scheme: random master key, stored only wrapped by (a) an Argon2id key from the teacher password and (b) a one-time recovery code (`data/spr_keys.json`). The unwrapped master key lives in the PHP session from login until logout (`Spr::unlockOnLogin`, `isUnlocked`). Password change re-wraps; `recover($code,$newPassword)` resets (superuser only). Each teacher account has its own password-wrapped copy of the master key (`spr_keys.json` → `users`), created by the superuser's unlocked session (`grantUser`, `revokeUser`), so teachers see student records too. Without the password or recovery code data is unrecoverable — never add code that logs, copies or exports keys/plaintext outside the session. The one sanctioned exception is `Migration`, which carries the already-wrapped `spr_keys.json` and the encrypted `spr.enc` files inside a passphrase-encrypted file; the unwrapped master key is never touched.

Also here: name matching for roster/auto-assign (`nameSimilarity`, `suggestStudents`), `syncAssignments`/`syncAssignmentsIfPending` (files roster-exam submissions as records; the students GET endpoint triggers this only when something is pending), `assignSubmission`.

## 11. MCP server and OAuth (Claude grading helper)

Purpose: let Claude read assignments and **anonymous** submissions, grade in chat, and **stage draft marks**; the teacher reviews and records marks in the marking screen. Setup guide for users: `docs/connect-claude.md`.

- Entry: `POST /mcp` → `src/routes/mcp.php` (sessionless; 405 for non-POST; Origin/Host check; bearer verified by `McpToken::verify` or `McpOAuth::verifyAccess`; else 401 with `WWW-Authenticate` pointing to protected-resource metadata; 2 MB body cap; supports JSON-RPC batches).
- `McpServer` — JSON-RPC 2.0 handler; tools: `list_assignments`, `get_assignment`, `list_submissions` (status filter, default `submitted`), `find_submission`, `get_submission`, `get_submission_image`, `stage_marks` (only `stage_marks` writes, and only drafts). `find_submission` takes an id or a name; the name is resolved by `Assignments::findSubmissionRefs`, which returns ids only, so MCP code never touches a name and none is returned.
- `McpGateway` — the **only** data door; reads via `Assignments` and builds responses from an allow-list of fields (no names, student ids, classes, rosters, events, chats).
- `McpDrafts` — `data/mcp/drafts/<exam>/<sid>.json`; surfaced in `GET …/submissions/{sid}` as `claudeDraft`; discarded via `DELETE …/claude-draft`. Frontend `Marking.tsx` shows a banner and "Load into marks".
- `McpPolicies` — **MCP Policies**, the teacher's switches for what Claude may do (`data/mcp/policies.json`, only non-default values stored). One registry `DEFINITIONS` (id → type, default, group, English label/description); `get`/`enabled` for MCP code, `describe` + `update` for the teacher API (`GET mcp` returns `policies`, `PUT mcp/policies {policies:{id:value}}`, audited). The Settings → MCP server page renders whatever the registry holds. **Add a policy**: one entry in `DEFINITIONS`, read it where it applies, Czech text in `cs.ts`, a test. Policies are only read on the MCP side, never changed by a tool. Types: `bool`, `int` (with `min`/`max`). Current policies (default): `stageOnMarked` (off), `requireRationale` (off), `allowBonusPoints` (off), `maxDraftsPerDay` (0 = unlimited, per connection, via `Throttle`), `maxDraftCharacters` (0 = unlimited; refuses, never truncates), `hideWorking` (off), `allowNameSearch` (on), `allowDrawings` (on), `showCorrectAnswers` (on; off also empties `autoScores`), `logActivity` (off). `McpActivity` writes `data/mcp/activity.jsonl` when `logActivity` is on (time, connection id, tool, exam/submission ids, ok + a fixed note; never names, queries, answers or comments; read with `GET mcp/activity`). Per-task comments: `get_submission` returns `teacherComment`, `teacherTaskComments` and `stagedMarks.taskComments`; `stage_marks` takes `taskComments` (`{questionId: text}`) stored as the draft's `qComments`; loading a draft in Marking or bulk accept (`Assignments::markFromDraft`) copies them into the submission's `qComments`. Detail of `stageOnMarked`: `stage_marks` accepts an already-`marked` submission only when on **and** the call has `teacherConfirmed: true` (the agent asks in chat first); the draft is flagged `onMarked`, shown in Marking with its own wording, and is not part of bulk accept.
- `McpToken` — bearer tokens (`mhk_…`), SHA-256 hashed in `data/mcp/tokens.json`; created from Settings → Claude or `tools/mcp-token.php`.
- `McpOAuth` + `src/routes/oauth.php` — OAuth 2.1: discovery (`/.well-known/oauth-protected-resource`, `/.well-known/oauth-authorization-server`), dynamic client registration `/oauth/register`, consent `/oauth/authorize` (teacher username+password via `Auth::verifyCredentials`, brute-force throttling, signed params), `/oauth/token`. PKCE S256 only; access tokens 1 h, refresh 30 days with rotation; state in `data/mcp/oauth.json` (hashed). `McpOAuth::baseUrl()` uses `MATHUB_PUBLIC_URL` when set.

## 12. Frontend SPA (`frontend/`)

Entry `src/main.tsx` → `App.tsx`. Built output: `public/assets/newadmin/app.js|app.css` (single entry, fixed names; see `vite.config.ts`). Base path `/newadmin`.

- **`api.ts`** — `api.get/post/put/del` over `fetch('/newadmin/api/'+path)`, CSRF header on non-GET (`setCsrf`), `ApiError {status, field, locked}`, 401 + `authRequired` calls the unauthorized handler. Shared types: `Session`, `AssignmentSummary`, `PaperSummary`, `RosterOption`, `Question`. `enc` = `encodeURIComponent` — always wrap slugs/ids in paths.
- **`app-context.tsx`** — `AppProvider`/`useApp()`: session, nav (class list + `toMark` badge), `refreshNav()`.
- **`prefs.ts`** — UI preferences (language, theme, shortcuts, default tabs, marking switch) are **server-side only**: `Preferences` class → `data/preferences.json`, sent in `GET session` as `preferences` and saved with `PUT preferences` (whitelisted keys). The SPA keeps them in the `prefs.ts` store (`updatePrefs`/`usePrefsStore`); do not use localStorage/cookies for settings.
- **`hooks.ts`** — `useLoad(path, {pollMs})` (GET with reload/polling/keep-previous-data), `useAction()` (run a mutation, toast errors, returns `{ok,data}|{ok:false,error}`), `useIsMobile`.
- **`i18n.tsx` + `cs.ts`** — English text is the key; `t('English text', params)`; Czech map in `cs.ts` (see §13). `theme.tsx` — light/dark/system. `util.ts` — formatters (`fmtDuration`, `fmtScore`, `fmtBytes`, `copyText`, `fileKind`). `highlight.ts` — Python highlighting for code answers. `styles.css` — global styles.
- **Components**: `Shell` (layout, nav menu, mobile drawer, language/theme/logout), `PageHeader`/`Page`, `DataTable` (shared table), `Markdown` (marked + DOMPurify).

Routes (`App.tsx`; unauthenticated users see `Login`/`Recover`; default password → `SetPassword`; pending recovery code → `RecoveryCode`):

| Path | Page file |
|---|---|
| `/newadmin` | `pages/Today.tsx` |
| `/newadmin/classes` | `Classes.tsx` |
| `/newadmin/classes/:classSlug` | `Class.tsx` (topics, students list, class/topic settings modals) |
| `…/classes/:classSlug/students/:studentId` | `Student.tsx` (records) |
| `…/topics/:topicSlug` | `Topic.tsx` (materials, uploads, reorder) |
| `…/topics/:topicSlug/materials/new` and `/:materialSlug` | `MaterialEditor.tsx` (WYSIWYG Markdown) |
| `/newadmin/papers`, `/papers/:paperId` | `Papers.tsx`, `PaperBuilder.tsx` (question editor, variants) |
| `/newadmin/assignments`, `/assignments/:assignmentId` | `Assignments.tsx`, `Assignment.tsx` (settings, codes, results, submissions table, export, assign) |
| `/newadmin/assignments/:assignmentId/marking/:sid` | `Marking.tsx` (outside `Shell`; marking queue, Claude draft banner) |
| `/newadmin/storage` | `Storage.tsx` (disk usage, distribution bars, largest uploads) |
| `/newadmin/settings` | `auth.tsx` → `Settings`: left menu, group **Account** (Security, MCP server, Personalization, Shortcuts) and group **System** (Accounts, Language, Teachers, Audit log and Migration; the last three are superuser only); `?tab=security|mcp|personalization|shortcuts|accounts|language|teachers|audit|migration`; `/account` redirects here |

**Global search**: `components/GlobalSearch.tsx` (mounted once in `App`, so it works on the marking screen) results are ordered published assignments, students, assignment drafts, then the rest; opens on Ctrl/⌘+F, which deliberately replaces the browser's find bar (action id `search`). **Marking** has a "By question" switch (server preference `markingByQuestion`, question in `?q=`): one question for every queued student, finishing a student (status marked) once every question has a score.

**Keyboard shortcuts** live in `frontend/src/hotkeys.tsx`. Every shortcut is an *action id* (`new`, `save`, `back`, `filter`, `nav.1`, `tab.1`…, list in `ACTIONS`) with a default key; users rebind them and hide hints in Settings → Shortcuts. `<Keys map={{ new: fn }} />` registers actions while mounted (plain keys ignored while typing or with a dialog open; falsy handler = off); `<Hint action="new">` appends dark key caps inside the wrapped button/tab/link; `<DialogKeys/>` (mounted in `App`) makes Enter press a dialog's main button (never a destructive one) (Esc cancels via Ant Design), and CSS shows ↵/Esc caps on dialog buttons. Shell: `1`–`0` sidebar links; `PageHeader`: `Q`–`P` tabs, `Backspace` to the parent crumb; `DataTable`: `F` opens filters. Digits match by physical key (Czech layout).

Adding an API field: change `src/routes/newadmin.php`, then the page/`api.ts` type; rebuild the frontend to see it (`public/assets/newadmin/` is not committed).

## 13. i18n

Two independent systems:

1. **Server/student side**: `lang/en.json`, `lang/cs.json`. Keys are either dotted ids (`breadcrumb.classes`, `exam.*` groups sent to the exam page via `I18n::group`) or plain English text used with `I18n::ui()` / `View::tr()`. Missing keys fall back to English, then to the key. Add new languages by adding `lang/<code>.json` with `_name`.
2. **SPA**: `frontend/src/cs.ts` maps English text → Czech; `t()` falls back to the English key. When you add UI text, add the Czech entry too.

Default UI language comes from `MATHUB_LANG` (default Czech); classes/topics/exams carry their own `lang`.

## 14. Security model and invariants

- **CSRF**: all teacher mutations (`X-CSRF-Token`) and all student POSTs (`csrf_token`) verify the session token.
- **Path safety**: slugs from URLs/bodies pass `na_slug`; `Storage::mediaPath` and `Assignments::submissionFile`/`validId`/`validSid` guard file access. `content/` and `data/` have deny-all `.htaccess`; only `public/` is the web root.
- **Student answers never reveal scores or correct answers** to the student (`Assignments::publicExam` strips answers; submit response has no score).
- **MCP isolation** (enforced by `tests/mcp_isolation.php`): the MCP/OAuth code must not reference `Spr`, `Storage`, `Auth` (except `verifyCredentials`), sessions, rosters, student identity fields, or submission mutators. Keep `/mcp` and `/oauth` sessionless and dispatch them **before** `session_start()` in `public/index.php`. Only `stage_marks` may write, and only into `data/mcp/drafts/`.
- **SPR**: encrypted at rest, key only in the session; endpoints return 423 when locked.
- **Essay HTML** only via `cleanEssayHtml`; **student code** never runs on the server.
- **Concurrency**: submissions mutated via `Assignments::mutateSubmission` (lock + atomic write); code autosave is per-student file, no shared lock.
- Code exam pages need cross-origin isolation (COOP/COEP) for live `input()`, so images in assignment text must be uploaded to the site, not hot-linked.
- **Rate limits** (`Throttle`, files in `data/throttle/`; address from `ClientIp`, never raw `REMOTE_ADDR`, because behind the proxy that is one address for everybody). Students share one address in a classroom, so limits on student actions are ceilings for abuse, not for a class: wrong exam codes 150 per 10 min per address (only failures count) plus 0.5 s delay; starting attempts 300 per 10 min per address, 10 per browser session per assignment, 3000 per assignment; registrations 100/h per address; student login failures per email+address (8) and per email overall (40); teacher login failures 20 per address and 100 per username per 15 min; recovery code 10 per 15 min; OAuth consent 8 failures per 15 min per address; OAuth registration 20/h per address; MCP name search 60/h per token.
- **Teacher password**: the first-run password `changeme` still works, but the student-records key and recovery code are only created at the first password change (`Spr::unlockOnLogin` refuses to mint them for the default password), so a stranger who logs in first cannot hold a recovery code.
- **Uploads** (`Storage::saveUpload`): content must match the extension (image decode, `%PDF-`, `<svg` without script). `/media` serves by extension with `nosniff`, `Content-Security-Policy: sandbox` (not for PDFs, Chrome's viewer breaks in a sandbox) and downloads unknown types.
- **Sessions and headers**: cookie is `HttpOnly`, `SameSite=Lax`, `Secure` on https; every response has `nosniff`, `Referrer-Policy`, `frame-ancestors 'self'` (+ HSTS on https). Backups leave out `data/sessions/` (they hold the unlocked records key), `data/throttle/` and MCP secrets.
- **Handed-in work** of classwork/homework is only reopened by the browser session that started it (or a logged-in member); finding it again by name works only while it is unfinished.
- **Student accounts**: `registrationOpen` (Settings → Accounts) switches off self-registration; login keeps working for accounts the teacher created.

## 15. Common tasks (recipes)

- **Add a teacher API endpoint**: add a branch in the right `$api[0]` block in `src/routes/newadmin.php` (mutations get CSRF automatically; use `na_str`, `na_slug`, `na_out/na_err`), put the logic in `Storage`/`Assignments`/`Spr`, then call it from the page via `api.*`. Wrap path params with `enc()`.
- **Add a question type**: add to `Assignments::TYPES` (+ `typesForKind`), handle in `normalizeQuestions`, `cleanAnswer`, `autoScore`, `publicAssignment` (strip answers), `SubmissionExport::html`, student renderer in `public/assets/exam.js`, editor in `PaperBuilder.tsx`, display in `Marking.tsx`, MCP `McpGateway::question`, and translations.
- **Add a new PHP class**: create under `src/`, run `composer dump-autoload` (classmap!), and in Docker the build does this.
- **Add a student page**: new route block in `public/index.php` or `src/routes/assignments_public.php`, a view in `src/views/`, strings in `lang/*.json`.
- **New exam setting**: `Assignments::DEFAULT_SETTINGS`, `saveAssignment`, `Exam.tsx` form, and the client guard/`exam.js` if it affects the runtime.
- **New language**: `lang/<code>.json` (with `_name`); it appears in `I18n::available()`; the SPA's Czech/English toggle is separate (`i18n.tsx`).
- **New MCP policy**: see `McpPolicies` in §11.
- **New MCP tool**: `McpServer::tools()` + `call()`, data through `McpGateway` allow-lists only, then re-run `php tests/mcp_isolation.php` (extend it).
- **Design work**: follow `DESIGN.md` (tokens, typography) and `PRODUCT.md`; student CSS is `public/assets/style.css`, SPA styling is Ant Design theme in `theme.tsx` + `styles.css`.

## 16. Testing

There is no PHPUnit/JS test suite or CI config. Available checks:

- `php tests/mcp_isolation.php` — static scan that MCP code avoids banned references, plus runtime checks on a throwaway data dir (needs `composer install`). Exits non-zero on failure.
- `php tests/migration.php` — export → import round trip: wrong key/tampering rejected, new/identical/conflict, choices, code clashes, undo copy.
- `php tests/security.php` — rate limiter, proxy-aware client address, upload type map, backup exclusions.
- `cd frontend && npm run typecheck` (also part of `npm run build`).
- Manual: `php -S localhost:8000 -t public public/router.php` plus the built SPA.

## 17. Other docs

- `README.md` — feature-level documentation (exams, essay/code exams, anti-cheating, export, SPR, MCP).
- `docs/connect-claude.md` — end-user steps to connect Claude (claude.ai connector or token) and grade submissions.
- `PRODUCT.md`, `DESIGN.md`, `.impeccable/` — product context and design system.
- `tools/codeeditor/README.md` — rebuilding the vendored CodeMirror bundle.

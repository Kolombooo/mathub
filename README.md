# MatHub

A self-hosted material hub for a single teacher to publish class materials
(Markdown pages with images and PDFs) organized as **Classes → Topics →
Materials**.

## Requirements

- PHP 8.2+ (with the `mbstring`, `dom` and `zlib` extensions)
- Composer (for the `league/commonmark` dependency)

## Setup

```bash
composer install
```

Point your webserver's document root at the `public/` directory. `src/`,
`content/` and `data/` must stay outside the public webroot (or be denied by
the included `.htaccess` files if the whole project sits under one vhost).

### Quick local run

```bash
php -S localhost:8000 -t public public/router.php
```

Then open http://localhost:8000.

## Teacher dashboard (`/newadmin`)

Visit `/newadmin`. A default account is created automatically on first run:

- username: `teacher`
- password: `changeme`

If you are still on the default password, the dashboard makes you choose your own on first login.

`/newadmin` is a teacher dashboard built with React and Ant Design: Today, classes and topics, materials, student records, papers, exams, a marking queue, Czech/English and light/dark/phone layouts. From it you can:

- Create/rename/delete classes and topics, and reorder them
- Write materials with a WYSIWYG Markdown editor (drag-and-drop image upload, and a button to attach PDFs/other files as links), and reorder materials within a topic
- Manage uploaded files per topic
- Build papers and exams, and mark submissions

It reads and writes files in `content/` and `data/` through the `Storage`, `Exams`, `Spr` and `Auth` classes. The JSON API lives in `src/routes/newadmin.php`. Every request is authenticated and mutating requests need the session's CSRF token. The former server-rendered `/admin` panel was removed; `GET /admin...` redirects to `/newadmin`, and the old code is in git history.

The front-end source is in `frontend/` and has to be built once; the Docker image does this for you.

```sh
cd frontend
npm ci
npm run build   # writes public/assets/newadmin/app.js and app.css (git-ignored)
```

For front-end work run `npx vite build --watch` to rebuild on save, and `npm run typecheck` to type-check. Translations live in `frontend/src/cs.ts` (the English text is the key).

## Student progress records

Per class (Class page → *Student progress records*), visible only to the
logged-in teacher:

- Add students by pasting names, one per line (names already in the class are
  skipped); rename or delete students (deleting removes their records).
- Per student, add Markdown records (not tied to a topic). Editing a record
  overwrites its timestamp with the edit time. Older records that carry a topic
  are shown together with the rest.

Everything (names, records) is encrypted with libsodium in
`content/<class>/spr.enc`. A random master key encrypts the data and is stored
only wrapped by a key derived from the teacher password (Argon2id) and by a
one-time **recovery code**, shown after the first login after this feature is
installed (`data/spr_keys.json`). The unlocked key lives in the server-side
session until logout; sessions started before the feature must log in again.
Changing the password just re-wraps the key. If the password is forgotten, use
*Forgot password?* on the login page with the recovery code. Without the
password or the recovery code the data cannot be decrypted. Requires the PHP
`sodium` extension.

## Assignments

There are two object types:

- **Paper** – a titled series of questions, kept in the teacher's library
  (*Papers* in the teacher dashboard). Build it once, reuse it for any type of assignment.
- **Assignment** – global: not tied to any class, topic or lesson. It has its own
  **code**, its own language and uses exactly one paper (one paper can serve
  several assignments). Teachers manage them under *Assignments* in the teacher dashboard.

An assignment has one of three types:

- **Exam** – timed and monitored, submitted once (everything described below).
  The teacher can add extra minutes while it runs (*Results → Extra time*): for everyone,
  or for individual students who are still working. Students' timers check for it
  once a minute and again when they reach zero, so nobody is interrupted.
- **Classwork** – no time limit and no monitoring. Students can fill it out and come back
  to it (any device: enter the code and the same name) until the teacher unpublishes it or forces the submission.
- **Homework** – like classwork, with a due date instead of a time limit. Handing in late is
  allowed but flagged. After submitting, a student can still look at their answers, never at points.

Submitting locks the work. For any type the teacher can unlock a submission (*Results → … → Let them work on it again*);
it then shows as being worked on again.

Students have no accounts: they type the exam code on the home page, then their name and surname, and start.

Teachers:

- Build exam content with these question types: radio, checkbox, select, short
  text, number, long text, connect A to B (shuffled per student), draw
  (Fabric.js, vendored in `public/assets/vendor`: pen, eraser, text boxes, colours, widths)
- Optional correct answers (several accepted); matching gives partial credit.
  Long text, draw and questions without a correct answer are scored
  by hand
- Per exam: title, language, code (unique, regenerate any time), content,
  published flag and the anti-cheating options. Once an exam has submissions its
  content is locked; a content used by an exam cannot be deleted
- See who is still working and who submitted (with time taken), open a
  submission, edit scores, comment and mark it as *Marked*. Students never see
  scores.

The exam is one page: loaded once, answers kept in the browser (plus a
localStorage draft for refresh recovery) and sent in a single request at the
end. Exam data lives in `data/exams/<exam>/` (`exam.json`, `submissions/`,
`files/`) and exam content in `data/exam_contents/<id>.json` (not in `content/`,
so they are not mistaken for topics).

### Essay exams

An *Essay* content is a single prompt (with points). The student gets one
long-form page: a paper-like editor with a toolbar (heading styles, six fonts,
sizes, bold/italic/underline/strikethrough, super/subscript, lists, alignment,
undo/redo, clear formatting) and a status bar at the bottom with a live **word
count** and **letter count** (letters only, not digits or spaces). The essay is
scored by hand.

- **Pasting is restricted.** Text can only be pasted if it was copied from the
  exam page itself (the site remembers what was copied; anything else on the
  clipboard is refused, and so are text drops from other windows). **Pictures
  can be pasted or dropped** (shrunk to 1400 px and stored inline) unless they
  arrive together with text. Each refused paste is shown to the student and, when
  monitoring is on, logged to the teacher as *paste_blocked*. Like the other
  guards this is browser-side: it cannot stop a student from typing text in.
- The answer is HTML. The server rebuilds it from an allow-list
  (`Assignments::cleanEssayHtml`: a handful of tags, a few style properties, only
  `data:image/...` pictures) before storing it, so nothing a browser sends can
  inject script into the teacher's view.

### Code exams

An exam content has a **type**, chosen when it is created: *Written* (the
question types above), *Essay* or *Code*.

A *Code* content is a list of **assignments**. Each has a title, a description
in Markdown, a language (Python or JavaScript), optional starting code and
points. Students see a sidebar with the assignments; the selected one has two
tabs, **Zadání** (the description) and **Kód** (a single-file editor with syntax
highlighting, auto-indent and bracket closing, plus Run, an input box and an
output panel). Submitted code is shown to the teacher and scored by hand (no
automatic tests).

- **Running code happens in the student's browser**, in a sandboxed iframe
  (`src/runner/code_runner.html`) with one Web Worker per run; the server never
  executes student code. Infinite loops are killed (JS 10 s, Python 30 s) and the
  output is capped. Memory cannot be limited from a browser.
- **Live console**: output and input share one console. When a program calls
  `input()` / `prompt()` it really waits: a field appears after its prompt, Enter
  sends the line, Ctrl+D ends the input, Stop kills the program, and the time limit
  does not run while it waits for the student. This needs the page to be
  cross-origin isolated, so code exam pages are sent with `Cross-Origin-Opener-Policy:
  same-origin` and `Cross-Origin-Embedder-Policy: require-corp` (the
  sandboxed runner page, `src/runner/code_runner.html`, is served by PHP at
  `/exams/code-runner` with the matching headers). If a browser cannot start the runner in this mode, the
  page switches itself to the input-box fallback (cookie `mathub_nolive`) and reloads;
  set `MATHUB_LIVE_INPUT=0` to turn live input off for everyone.
  Consequence: images in assignment text must be uploaded to the site, not linked
  from other domains. Without isolation the console falls back to a pre-filled input
  box.
- **JavaScript**: `import` of CDN URLs works; bare names (`import _ from 'lodash'`)
  are loaded from esm.sh. `prompt()` reads from the console.
- **Python** runs on [Pyodide](https://pyodide.org) (WebAssembly), loaded from the
  jsDelivr CDN on first use (~10 MB, then cached). Libraries shipped with Pyodide
  (numpy, pandas, matplotlib, scipy, sympy, …) load automatically on `import`;
  other pure-Python packages are installed from PyPI with micropip. `input()` reads
  from the console; matplotlib figures are shown under the output. Students therefore
  need internet access to `cdn.jsdelivr.net`, `pypi.org` / `files.pythonhosted.org`
  and `esm.sh`. To self-host Pyodide set `MATHUB_PYODIDE_URL` to its base URL
  (ending in `/`).
- **C#** is not supported yet.
- **Autosave**: code is saved to the server a few seconds after a change
  (`data/exams/<exam>/drafts/<submission>.json`, one file per student, no
  shared locks) and to the browser. A student who reloads or reopens the exam gets
  the newest copy back; the teacher sees the draft of a student who is still
  working. The final submit is unchanged.
- **Chatbot (prepared, not implemented)**: every assignment stores a `chat` flag
  (disabled switch in the builder), the Code tab has an empty hidden
  `[data-chat-slot]`, submissions reserve `chats` for transcripts, and a future
  module can plug in through `MathubExamCode.chat = { mount(question, container, api) }`.

The editor is a vendored CodeMirror 6 build (`public/assets/vendor/codeeditor.min.js`,
rebuild instructions in `tools/codeeditor/README.md`).

**Upgrading from per-class exams:** on first request a second non-destructive
migration (marker `data/.exam_global_v3`) moves `data/exams/<class>/<exam>/` to
`data/exams/<exam>/` (an id used in two classes gets a `-2` suffix), keeps every
submission, file and draft, gives each exam its class's language as its own and
drops its topic/material. Browser-side drafts are keyed by the exam id only
now, so avoid upgrading while students are mid-exam.

**Upgrading from the per-class-code layout:** on first request the app runs a
non-destructive migration (marker file `data/.exam_architecture_v2`). Each
existing exam gets an exam content made from its questions (question ids
unchanged, so submissions and scores stay valid) and a fresh code; the
original `questions` stay in its `exam.json`, and submissions/files are never
touched.
The old class code in `content/<class>/meta.json` is left in place but no
longer used.

Anti-cheating (per exam, two checkboxes in the exam editor; students are told
when monitoring is on). Implemented in `public/assets/exam_guard.js` on top of
the `MathubExamGuard` registry in `exam.js`:

- leaving the page (Page Visibility API + window blur: tab switch, new window,
  alt-tab) is logged with the time and how long the student was away
- the exam starts in fullscreen; leaving it logs the time and duration and
  blocks the exam behind an overlay until the student returns. Fullscreen is
  released on submit
- closing or reloading the page is reported immediately to the server
  (`sendBeacon`, server time); reopening logs how long the browser was gone

- optional time limit (minutes, in the exam editor): a countdown from the
  server's clock, automatic submit at zero; the server checks independently and
  keeps-but-flags submissions more than a minute late (`late_submit`)
- server-side evidence: the open page pings the server every 10 s. Silence over
  45 s is logged as `heartbeat_lost` (server clock), and a submission whose
  monitoring script never reported in is flagged `guard_missing`. Client events
  cannot use these server-only types
- submissions are updated under a file lock (`Assignments::mutateSubmission`) with
  atomic writes, so concurrent beacons, heartbeats, submit and marking cannot
  overwrite each other

Flagged events are shown in red on the submissions list and the submission
page. Developer-tools detection is intentionally not implemented (there is no
reliable browser API for it).

### Exporting submissions

On an exam's *Results* tab, tick finished submissions (or *select all*) and
press *Export selected*. The ZIP is built on the fly and streamed to the
browser; nothing is stored on the server. Written exams and essays become one
PDF per student (answers, scores, correct answers, teacher comment); code
exams become one folder per student with a `.py`/`.js` file per assignment.
Attempts still being written can be exported too; only autosaved code exists for them, so written and essay PDFs of such attempts show no answers. The page's 20 s auto-refresh
pauses while a selection is active.

## Data layout

Everything is stored as plain files under `content/`:

```
content/
  <class-slug>/
    meta.json
    <topic-slug>/
      meta.json          (title + material order)
      <material-slug>.md
      files/             (uploaded images & PDFs)
```

This makes the whole site backup-able by copying the `content/` and `data/`
directories.

## Claude grading helper (MCP server, `/mcp`)

MatHub can be connected to Claude as a remote MCP server so Claude can read assignments and submissions, grade them in chat, and **stage** the marks as drafts.

```bash
composer dump-autoload              # once after updating, picks up src/Mcp/
php tools/mcp-token.php create Claude   # prints a bearer token once
```

Add `https://your-host/mcp` as an HTTP MCP server with the header `Authorization: Bearer <token>` (for example `claude mcp add --transport http mathub https://your-host/mcp --header "Authorization: Bearer <token>"`). Revoke with `php tools/mcp-token.php revoke <id>`.

- **OAuth (claude.ai web connector):** add `https://your-host/mcp` as a custom connector in Claude. It discovers `/.well-known/oauth-protected-resource`, registers itself (`/oauth/register`) and sends you to `/oauth/authorize`, where you enter your teacher username and password and press Approve. That page uses no session: approving never logs anyone in or unlocks the student records. PKCE (S256) is required; access tokens last 1 hour, refresh tokens 30 days and rotate. Behind a proxy set `MATHUB_PUBLIC_URL=https://your-host`, and serve MatHub over HTTPS. List and revoke approvals with `php tools/mcp-token.php list` / `revoke <id>`.
- **Step-by-step connection guide:** [docs/connect-claude.md](docs/connect-claude.md).
- **Tools:** `list_assignments`, `get_assignment`, `list_submissions`, `find_submission` (by submission id or by a student's name across all assignments; the name is only a search key and is never returned), `get_submission`, `get_submission_image`, `stage_marks`.
- **Staged drafts:** `stage_marks` only writes `data/mcp/drafts/`. In the marking screen the teacher sees a "Claude suggested marks" banner, loads the suggestion into the form, and saves it with the normal flow. Claude cannot record a mark.
- **No student records:** the endpoint runs without a PHP session, never uses `Spr`, class folders or logins, and returns submissions by random id only (no names, student ids, classes, rosters or event logs). Free text a student types in an answer is passed on as written. `php tests/mcp_isolation.php` verifies all of this.

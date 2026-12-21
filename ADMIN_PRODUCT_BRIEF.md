# MatHub Admin Panel: Product Documentation for the Redesign

Audience: the designer (human or model) redesigning the admin panel from scratch, UI and UX only.
Scope: everything behind `/admin`. The student-facing site (home, class/topic/material browsing, exam taking) **does not change**.
This document describes *what the product does and why*. It deliberately does not prescribe layout, navigation or screens. Where it mentions today's behavior, that is a reference for functionality, not a constraint on the new design.

---

## 1. Product in one paragraph

MatHub is a self-hosted site for **one teacher**. They publish class materials (Markdown pages with images and PDFs) organized as **Classes → Topics → Materials**, and they run **online exams**. Students have no accounts. They read materials on the public site, and sit exams by typing an exam code, then their name. The admin panel is the teacher's whole workspace: it creates and organizes materials, builds reusable exam content, configures and monitors exams, marks submissions, and keeps private, encrypted per-student progress records.

## 2. The user

**One person: the teacher.** They administer everything alone, with no training or support.
- They are a teacher, not a technical person. They use the panel in short bursts between lessons, and in intense bursts during an exam (watching students) and after one (marking a stack of submissions).
- They may work on a laptop in class (supervising a live exam) or at home (marking, writing materials). Phone or tablet use is plausible but secondary.
- Czech and English are equal. The teacher may work in either, and content exists in both languages (see §9).
- There is no second admin, no roles and no student or parent view inside the admin.

**Design principles inherited from the product** (from PRODUCT.md):
1. Simplicity for the sole teacher: every feature must be operable by one person without training.
2. Students never need an account.
3. The teacher owns their data as plain files; nothing locks content in.
4. Exams are trustworthy but honest: monitoring is disclosed to students, and evidence is shown only to the teacher.
5. Czech and English are equal citizens.

**Known pain points (confirmed by the teacher):**
- **Building exams is the roughest part of the workflow.**
- **Admin navigation (the overall structure) is unsatisfying.**
- Specifics are not captured. Resolve them through the redesign process. Expect that the relationship between *exam content*, *exams*, *variants* and *submissions* is the most confusing part (see §4).

---

## 3. Domain model (the vocabulary the UI must make clear)

```
Class ─┬─< Topic ──< Material (Markdown page, with images/PDF/file links)
       │       └──< Topic files (uploaded images/PDFs/other)
       └─< Student (private roster, encrypted) ──< Progress record (one per student per topic)
       (Topics and Students are PEERS inside a class; see below)

Exam content (library item; kind = Written | Essay | Code)
  └──< Variant (A, B, C… up to 26)  ──< Question / Assignment

Exam (global, not tied to any class)
  ├── uses exactly ONE exam content (one content can serve many exams)
  ├── has one exam CODE per variant
  ├── optional roster (a class's students) or free-choice names
  └──< Submission (one per student attempt)
```

Key facts to keep straight:
- **A class holds two peer collections: topics and students.** They sit at the same level. Students are not a sub-feature of topics or a hidden side area. Inside a class the teacher chooses whether they are browsing **topics** (and their materials) or **students** (and their records). The UI should make that choice explicit and easy to switch, and neither side should feel secondary. A student's records still link to a topic (one record belongs to one student and one topic), so there are cross-links between the two sides.
- **Exams are global.** Not tied to a class, topic or lesson. A student only needs the code.
- **Exam content is separate from the exam.** The same content can be reused by many exams. Editing content changes it for every exam using it. A content that an exam uses cannot be deleted.
- **Variants** are alternative versions of the same content (A/B/…, e.g. to reduce copying). Each variant has its **own exam code**. A student's variant is determined by the code they type. In a multi-variant exam, submissions show which variant the student got, and each variant has its own maximum score.
- **Submissions** belong to an exam. A submission can optionally be linked to a class **student** (the private roster) and to a **topic record**, so results land in that student's progress records.
- **Students never see scores, comments or monitoring evidence.** Those are teacher-only, always.

---

## 4. Functional areas

For each: what the teacher must be able to see and do, plus the rules and edge cases the UI has to honor.

### 4.1 Access and account

- **Log in** with username and password. A default account (`teacher` / `changeme`) exists on first run, and the teacher is urged to change the password at once. The UI should make that first-run state obvious and safe.
- **Log out.**
- **Change password** (current + new, minimum 8 characters).
- **Recover access** when the password is forgotten, using the **recovery code**, then set a new password. The student records stay readable.
- **Recovery code**:
  - Shown **once** (after the first login following the feature's introduction, and whenever regenerated). It is not stored readably.
  - The teacher must be nudged to write it down and confirm ("I have saved it").
  - They can **regenerate** it; the old one then stops working.
  - Without the password or the recovery code, the student records are permanently unreadable. The UI should convey the stakes without being alarmist.
- **Records-locked session**: student records are unlocked by the password at login. A session started before the feature existed is "locked" and the teacher must log out and back in to use them. Several screens must handle a locked state gracefully (see §4.5, and the roster pickers in §4.3).

### 4.2 Classes, topics, materials (the "content" side)

**Class workspace.** Opening a class gives the teacher a choice of what to browse: **Topics** (→ materials, files) or **Students** (→ roster, records, exam results; see §4.6). These are peers. The class-level settings (name, page language) and the link to the public class page belong to the class as a whole, not to either side. Class and topic lists are tables with filtering (§4.8).

**Classes**
- List classes, each with counts (topics, materials).
- Create, rename, delete a class. Deleting removes everything inside it, so it needs a clear destructive confirmation.
- Set the **class page language** (Czech or English), which controls how the public class page appears.
- Jump to the public class page ("view as student").
- Entry point to the class's **student progress records** (§4.5).

**Topics**
- Within a class: create, rename, **reorder**, delete (deletes its materials and files).
- Set the topic's **content language**.
- Manage the topic's **files** (see below).

**Materials**
- Within a topic: create, open to edit, **reorder**, delete, and **preview as a student** (opens the public page).
- **Editor**: a WYSIWYG Markdown editor with a title field.
  - Drag-and-drop or paste image upload.
  - An "Attach file" action that uploads a PDF/other file and inserts it as a link.
  - Save and cancel. Keyboard save shortcut. A warning on leaving with unsaved changes.
  - **Fallback**: if the visual editor can't load (school networks, offline), the page degrades to a plain Markdown textarea with a notice. Saving still works. The new design must keep this resilience.
- Materials have no draft or published state. If it exists, students see it.

**Topic files**
- Upload any file to a topic. List files with their size. **Copy the file's URL** and open or delete it. Files uploaded through the editor appear here too.

**Reordering** (topics within a class, materials within a topic) is a first-class need. The teacher cares that the student-facing order is right.

### 4.3 Exam content library (the "what's on the exam" side)

A library of reusable, titled content, each of one **kind**, chosen at creation:

| Kind | What the student gets | Scoring |
|---|---|---|
| **Written** | A series of questions of mixed types | Auto where a correct answer is set; otherwise by hand |
| **Essay** | One long-form writing page (rich-text editor, word/letter count) | By hand |
| **Code** | A list of programming assignments with an in-browser editor and Run | By hand (no automatic tests) |

**Library list** (a table with filtering, §4.8): title, kind, number of variants, number of questions, total points, and how many exams use it. Create new content (title + kind). Open, duplicate and delete it. Delete is blocked while an exam uses it.

**Building content** (this is the area the teacher finds hardest). The builder must support:

*Written questions*, each with question text, points, and a type-specific body:
- **Radio** (one choice), **Checkbox** (multiple), **Select** (dropdown): a list of options, with optional correct option(s). Tick several correct options to accept any of them.
- **Short text**: optional list of accepted answers. Case and extra spaces are ignored.
- **Number**: optional accepted answers, with a **tolerance** (±).
- **Long text**: scored by hand.
- **Connect A to B** (matching): pairs of left and right items. The student sees both columns shuffled differently per student. Partial credit per correct pair.
- **Draw**: the student draws on a canvas (pen, eraser, text, colors, widths). Scored by hand.
- Questions with no correct answer set are scored by hand.
- Add, reorder, remove questions. Confirm destructive removal. An outline or overview of the questions helps navigation in long content.

*Essay*: exactly one prompt (what to write about) and its points.

*Code assignments*: a title, a **description in Markdown** (shown on the student's "task" tab), a **language** (Python or JavaScript), optional **starting code** (edited in a syntax-highlighting editor like the student's), and points. There is also a reserved, **disabled "chatbot assistant (coming soon)" switch** per assignment. It is a placeholder, so the redesign may show it as "coming soon" or omit it.

*Variants*:
- Add a variant (start empty, or duplicate an existing one). Switch between variants. Delete a variant.
- Each variant is a full, independent set of questions.

*Other actions on content*:
- Export a variant as **JSON**; **import** JSON into a variant (replace or append) to move content between installations or bulk-edit it.
- **Duplicate** content under a new name.
- Save the whole set of questions at once.

**Important safety rules** the UI must communicate:
- Content used by exams is shared. Changes apply to **all** exams using it. Show "Used by: …" with links.
- Once students have submitted, **removing or retyping a question** makes their existing answers unmatched. Adding questions or fixing wording is safe. Warn clearly.
- Once an exam has submissions, **the exam's content selection is locked** (it can't be swapped).
- Authoring happens in two contexts today: from the library, and from inside an exam ("Questions" tab). The new design must make both routes coherent. The mental model "this exam's questions" versus "a shared library item that several exams use" is the biggest confusion risk. An exam with no content must offer both *write new questions* and *reuse content from the library*.

### 4.4 Exams (the "run it" side)

**Exam list** (global; a table with filtering, §4.8): title, published/draft state, code(s), whether it has content, and a results summary (number **to mark**, number **still working**, total submissions). Create a new exam, open one, delete one.

**Creating/configuring an exam** (setup):
- **Title**.
- **Exam language** (Czech/English): the language of the student exam page.
- **Content**: choose from the library, or leave it for later. Link to edit that content. Locked once submissions exist.
- **Exam code(s)**: one per variant, 4–40 characters, must be unique. The teacher can type their own or **generate new random codes** at any time. Students type this on the public home page.
- **Published** flag: students can open the exam with its code only when it's published. Drafts can't be opened. Needs a clear state (draft / published), plus empty states that explain why nobody can enter (no content yet, still a draft).
- **Roster / who takes it**: *Free choice* (students type any name and surname) or *Class members* (pick a class, a topic whose records the results go to, and which students may be selected from; "select all" is available). Class members depend on the encrypted records:
  - If records are locked → explain and point to log out/in.
  - If no class has students → explain.
  - Chosen names are stored unencrypted with the exam so students can pick them (a privacy note the teacher should be told).
- **Anti-cheating / conditions** (students are told when monitoring is on):
  - *Monitor*: log leaving the page (tab switch, new window), closing or reloading, leaving fullscreen.
  - *Fullscreen*: start in fullscreen and require it until submission.
  - *Time limit* in minutes (0 = none). The server enforces it, the student sees a countdown, and it auto-submits at zero. Submissions more than a minute late are kept but flagged.
- **Delete exam**: removes the exam and all its submissions. The content stays in the library. Strong confirmation.

**Teacher-facing exam life cycle** (useful for designing states and next-step prompts):
`No content → Draft (has content) → Published → Students working → Submitted (to mark) → Marked`

### 4.5 Results: monitoring, marking, exporting

**Results list for one exam**
- Summary: how many **to mark**, **working**, **marked**, and the average score of marked ones. Show max score (per variant if several).
- Filter by status (All / To mark / Still working / Marked) as a quick shortcut, on top of the general column filtering in §4.8 (name, variant, status, score range, time, flags, assigned student, and so on).
- Ordering is a work queue: oldest unmarked first, then people still writing, then marked.
- Per row: student name, variant (if several), status, score / max, timing (started and elapsed while working; submitted time and duration afterwards), and **flags** (count and total time away).
- A primary **"Mark next"** action jumps to the oldest unmarked submission.
- **Live**: the list auto-refreshes (every 20 s) so the teacher can watch an exam in progress. Auto-refresh must **pause** while the teacher is selecting rows for export.
- **Remove** an unfinished ("working") attempt. Delete a submission permanently (confirm).
- **Export**: select finished submissions (or all) and download a **ZIP**, built on the fly:
  - Written/Essay → one **PDF per student** (answers, scores, correct answers, teacher comment).
  - Code → a **folder per student** with a `.py`/`.js` file per assignment.
  - Unfinished attempts can be exported too, but only autosaved code exists for them. Written/essay PDFs of such attempts show no answers.

**Reviewing and marking one submission**
- Header: student name, status, variant, started/submitted times, time taken, and a "submitted N after the time limit" warning when late.
- **Working** submissions: show a notice that answers appear only after submit. Code exams show the student's **live autosaved draft** (with timestamp). The activity log shows what has happened so far.
- **Submitted/marked**: show each question with the student's answer rendered appropriately per type:
  - choice types (selected option text), match (each pair marked correct/incorrect), draw (image preview that opens full size), essay (formatted text with word and letter counts), code (syntax-styled), text/number.
  - the **correct answer** where one is defined (choice, short text, number).
  - the **auto score** hint ("auto: 2" or "manual") alongside the teacher's score.
- Per-question **score input** (decimals allowed, max shown), with quick **Full marks** / **Zero**. Running **total**, a "scored X/Y" progress, and a teacher-only **comment**.
- Actions: **Save**, **Save & mark → next**, and for marked submissions **Save** or **Save & reopen** (return to "to mark").
- Status vocabulary: *Still working*, *To mark*, *Marked*.
- **Flags and activity log**: a chronological, human-readable log of monitoring events. Flagged events are shown in red/warning style. Flag types include: left the page (with duration and how), exited fullscreen, closed or reloaded the page, reopened after being gone, lost contact (server-measured), monitoring script never reported in (blocked or tampered with), submitted late, and tried to paste text not copied from the exam page (essay). The summary count and total time away should be visible without opening the log. **This is evidence, not proof**: wording and visual weight should help the teacher judge, not accuse.
- **Assign to a class student** (works for any exam, not just roster-based ones):
  - Shows the current assignment (or "not assigned"). Assigned submissions feed the student's progress records.
  - Choose class, student and the topic the record goes to. **Re-assign** or **detach**.
  - **Suggests the closest-named students** (with a similarity %), and the best match is preselected but still needs confirming.
  - Depends on unlocked records (locked and empty states as above).

### 4.6 Students and progress records (private, encrypted)

Students are a **peer collection to topics inside a class** (see §3 and §4.2): the teacher picks "Students" instead of "Topics" when browsing a class. Only the teacher sees any of this.
- **Roster**: shown as a table (§4.8). Add students by pasting names, one per line (names already in the class are skipped). Rename or delete a student (deleting removes all their records, so confirm). Useful columns to offer where the data exists: name, number of records (total and per topic), most recent record, number of linked exam submissions, latest exam result.
- **Per student, per topic**: add, edit and delete **Markdown records**. Each has a timestamp. **Editing a record overwrites its timestamp** with the edit time. Records are shown **one student and one topic at a time** (by design, for privacy and focus). Show the number of records per topic.
- Everything is encrypted. The class's records are readable only while the session is unlocked.
- **States to design**: locked session (needs re-login), recovery code display, and no topics (a student's records need a class topic first).
- Links in both directions: exam submissions assigned to a student appear in their records for the chosen topic.

### 4.7 Cross-cutting

- **Feedback**: actions produce success or error messages (class created, renamed, deleted, password changed, validation errors such as a duplicate exam code). Needs a consistent feedback pattern.
- **Destructive actions**: delete class, topic, material, file, exam, content, variant, student, record, submission, and removing an unfinished attempt. All currently use a confirmation. Deletions of containers (class/topic) cascade and are irreversible.
- **Language**: the admin UI itself is bilingual (Czech and English). All new copy must exist in both. Allow for Czech text being longer.
- **Theme**: follows the system light/dark preference, with a manual switch (system / light / dark). Both must work.
- **Open public pages**: "view as student" links from a class and a material.
- **Resilience**: some features rely on external CDNs that school networks may block (the visual Markdown editor). The panel must remain usable when they fail.
- **Keyboard and accessibility**: forms must be keyboard-operable, state must not rely on color alone (badges carry text), and focus should be managed on dialogs and menus.

### 4.8 Tables and filtering (applies everywhere)

Whenever the panel shows a table or list of records (classes, topics, materials, files, students, student records, exam content, exams, submissions, and any other), the teacher must be able to **filter by any column**, and the filtering must be **highly customizable**. This is a product-wide requirement, not a per-screen feature, so design it once as a consistent system.

What "very customizable" means:
- **Every column is filterable**, with a filter type that fits its data:
  - text (contains, starts with, equals, does not contain),
  - number and score (equals, greater/less than, between),
  - date and time (before, after, between, relative ranges such as "today" or "last 7 days"),
  - status or enumerated values (pick one or several: *To mark / Working / Marked*, *Published / Draft*, kind, language, variant),
  - yes/no (has flags, is assigned, is published),
  - counts (for example "has more than 0 submissions to mark").
- **Several filters at once**, combined (all of them must match), with the ability to **add, edit, disable and remove** each one individually and **clear all** in one step. Offer "any of" for multi-value filters. Make the active filters visible at a glance, and show how many rows match out of how many exist.
- **Quick filters** (status chips such as *To mark*) are welcome as shortcuts on top of the full system. They must not replace it.
- **Sorting** by any column, and **choosing which columns are visible** (and their order), are expected companions, since filtering is only useful on columns you can see.
- **Saving and reusing** a set of filters (a named view, such as "Unmarked flagged submissions") is desirable, as is remembering the teacher's last filters, sort and columns per table.
- **Search**: a free-text search across the table's text columns, next to the column filters.
- **Predictable behavior**: an empty result needs its own state ("nothing matches these filters" with a one-step way to clear them), distinct from "nothing exists yet". Filters must survive the live refresh of the results list, and selection for export must apply to the visible, filtered rows with a clear count (and an explicit way to select all matching rows).
- Tables must remain usable with Czech text, on narrow screens, and for keyboard and screen-reader users.

---

## 5. Key workflows to design for

1. **Publish a lesson**: pick class → pick or create topic → write a material (text, images, a PDF) → save → check how students see it → reorder.
2. **First-time setup**: change the default password → save the recovery code → create a class → add students.
3. **Prepare an exam**: build or reuse content → create the exam → set its code, language, time limit, monitoring and roster → publish → give the code to students.
4. **Run an exam live**: open the live results view → see who has started, who is still working, who has flagged events → (code exams) peek at autosaved drafts → remove a stuck attempt.
5. **Mark**: from a "to mark" queue, move through submissions quickly, score each question, comment, mark, go to the next. This is the highest-volume repeated task, so speed matters.
6. **Close the loop**: assign submissions to class students so results land in their records → export ZIP/PDFs.
7. **Reuse**: duplicate content or add a variant → attach to a new exam with a new code.
8. **Student records**: open a class, switch from Topics to Students, find the student (search or filter), and add a note on a topic. The reverse also happens: start from a topic and see which students have records on it.
9. **Find things in bulk**: filter any table, for example "all submissions with flags and a score under 50%", "students with no records on this topic", or "exams that are published and have submissions to mark".

---

## 6. States and empty states the design must cover

- No classes / topics / materials / files yet.
- No exam content yet. An exam with no content selected. A content that is used (can't delete). A locked content (submissions exist).
- Exam draft vs published. A published exam with nobody started yet.
- Submission states: working, to mark, marked. Late submission. Flagged versus clean.
- A table whose filters match nothing, versus a table with no data at all.
- Student records: locked session, no classes with students, class with no topics, no records yet.
- Visual editor unavailable (plain Markdown fallback).
- First run with the default password still active.
- Validation and error cases: duplicate or invalid exam code (4–40 chars), password too short, duplicate student names, failed upload.

---

## 7. Content rules the UI should not violate

- **Students never see scores.** There is no "release grades" feature. Don't add the implication of one.
- Monitoring is disclosed to students. Evidence is teacher-only.
- Questions with no correct answer are scored by hand. The UI should make "manual" vs "auto" visible.
- Code runs in the *student's* browser, never on the server. There are no automatic tests for code. Teachers read and score it.
- Essay and code scores are always manual.
- Exam names and codes are global (not per class).
- Student records are *not* shown across students or topics at once.

---

## 8. What this redesign covers and doesn't

- **In scope**: every `/admin` screen: login/recovery/account, classes/topics/materials/files, student records, exam content library and builder, exams list and setup, results list, marking view, and the navigation/structure that ties them together.
- **Out of scope**: the public student site (home, class and topic and material pages, the exam-taking experience, the code runner). Data formats, storage and server behavior. Whatever the admin does must remain compatible with the current data and actions listed above.
- **Not yet built, so don't design as live**: a chatbot assistant for code assignments (placeholder only), C# support, automatic code tests.

---

## 9. Constraints that affect UX

- Single-user and file-based: there are no multi-user, sharing, comments or notifications features, and no undo or trash. Deletes are final, so lean on clear confirmation and prevention.
- Czech/English in every string, and the exam language, class language and topic language are separate settings that the teacher may need help distinguishing from the *admin UI* language.
- Visual identity is **not** a binding brand constraint. The current look is blue tokens, Hanken Grotesk, and a calm, plain, utilitarian tone (see `DESIGN.md`). It can be replaced. The tone goal is "a calm, plain teacher's workspace".
- Some actions are plain form submits with page reloads today. The redesign may use richer interactions (inline editing, autosave, optimistic updates), provided the actions and rules above are preserved.
- The Markdown editor for materials and the code editor for starter code are existing components that the design must accommodate. Their internals are not in scope.

---

## 10. For reference only: how it's organized today

A flat sidebar with three entries (**Classes**, **Exams**, **Exam content library**), plus Account and Log out. Classes open straight into topics and materials, and the student-records area is a secondary button on the class page. The redesign makes topics and students peers. Tables today have only simple status chips on the results list and no real filtering. An exam has three tabs (**Setup / Questions / Results**), and results lead to a per-submission marking page. Pain points: the navigation feels arbitrary. The content-versus-exam split is confusing, and exam building is cumbersome. These are the starting points for improvement, not structures to keep.

---

## 11. Technical changes (ignore for UI design)

Not for the designer. These are notes for whoever implements the new design, listing backend or data work the requirements above will probably need. Nothing here should limit the UI design.

1. **Table filtering, sorting and column visibility** (§4.8): the lists are server-rendered today with no query parameters except the results status chip. A generic, reusable mechanism is needed: either server-side (query parameters or a JSON endpoint that applies filter, sort and search) or client-side over a full data set. Storage is plain files without a database, so large tables (submissions) will likely be filtered in memory per request or in the browser.
2. **Encrypted student data and filtering**: student names and records exist only in encrypted form (`spr.enc`) and are readable only in an unlocked session. Any filtering or sorting on student columns (name, record counts, last record) has to run after decryption, server-side during an unlocked session or client-side. Never in a way that writes plaintext to disk or logs. Locked sessions need a defined response.
3. **Students as peers of topics** (§4.2, §4.6): the student routes and views (`/admin/classes/<class>/spr/...`) are nested under the class but hidden behind a button. They need to move to a first-class position, with a class-level view that switches between Topics and Students. Back-links and breadcrumbs change accordingly. Redirects from the old URLs are advisable.
4. **New or derived columns**: several useful columns do not exist yet and would have to be computed or stored: per-student record counts and last-record time, per-student linked exam submissions and latest result, topic and material created/modified dates (only file modification times exist today, and the order lives in `meta.json`), per-exam last activity, and per-submission "assigned to" name (requires decrypting the roster).
5. **Saved views and table preferences** (§4.8): remembering filters, sort order and visible columns per table needs somewhere to persist (browser local storage, or a small settings file under `data/` if it should follow the teacher across devices).
6. **Live refresh vs. filters and selection**: the 20-second page reload on the results list will discard filter and selection state. It needs to become a data-only refresh (polling a JSON endpoint) that preserves the table state.
7. **Bulk selection across filtered rows**: export currently posts the ticked submission ids. "Select all matching" across a filtered set needs either the full id list or the filter definition sent to the export endpoint.
8. **Interaction model** (only if the redesign moves beyond page reloads): inline editing, autosave and optimistic updates need JSON endpoints in place of today's form posts with redirects. Keep CSRF protection on all of them.
9. **Redirects and routing**: if the information architecture changes (flatter navigation, exam setup/questions/results regrouped, content authoring unified), keep the old `/admin/...` URLs redirecting. Exam and content routes already redirect for older layouts.
10. **Translations**: every new label, filter operator, empty state and message must be added to both `lang/cs.json` and `lang/en.json`.

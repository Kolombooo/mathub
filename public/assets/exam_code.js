/*
 * Code exams (student side). Loaded by exam.php for exams whose content kind is
 * "code"; exam.js hands the whole exam layout over to MathubExamCode.render().
 *
 * Layout: a sidebar lists the assignments; the main pane shows the selected one
 * with two tabs, "Zadání" (Markdown written by the teacher, rendered by the
 * server) and "Kód" (a CodeMirror editor, Run/Stop, stdin and an output panel).
 *
 * Console: output and input share one live console. When the page is cross-origin
 * isolated (the server sends COOP/COEP for code exams) a running program that calls
 * input() / prompt() really waits: a field appears after its prompt and Enter sends the line
 * (Ctrl+D = end of input). Without isolation the old pre-filled "input" box is used.
 *
 * Running code: entirely in the student's browser, inside a sandboxed iframe
 * (code_runner.html) that hosts Web Workers: JavaScript natively, Python via
 * Pyodide (WebAssembly, loaded from a CDN on first use).
 *
 * Saving: every change goes to state.answers (-> localStorage draft, via
 * exam.js) and, a few seconds later, to the server (autosave). The server writes
 * one small file per student, so many students typing at once do not contend.
 * The final answers are still sent with the normal single submit.
 *
 * Chatbot (NOT implemented): each assignment has a `chat` flag (set by the
 * teacher, stored with the content) and the Code tab contains an empty, hidden
 * <aside data-chat-slot>. A future module sets `MathubExamCode.chat =
 * { mount(question, container, api) }`; it is called once per assignment pane.
 * Transcripts belong in submission.chats[questionId] (reserved server-side).
 */
(function () {
    'use strict';

    var M = window.MathubExamCode = { chat: null };

    // Autosave pacing: first change schedules a save after SAVE_DELAY (+ jitter, so 50
    // students do not hit the server in lockstep); more typing in between rides along.
    var SAVE_DELAY = 6000;
    var SAVE_JITTER = 2500;
    var RETRY_BASE = 3000;
    var RETRY_MAX = 30000;

    M.render = function (api) {
        var el = api.el, t = api.t, state = api.state, app = api.app;
        var questions = state.exam.questions;
        var pyBase = app.dataset.pyodideBase || '';

        document.body.classList.add('page-exam-code');
        // Real exams/assignments get the full-page IDE (no site header or footer); the free editor stays inside the page.
        if (!api.free) { document.body.classList.add('page-exam-ide'); }
        state.codeAt = state.codeAt || {};

        // ------------------------------------------------------------------
        // Runner (sandboxed iframe), created on first use
        // ------------------------------------------------------------------
        var frame = null, frameReady = false, messageHooked = false, queue = [], seq = 0, listeners = {};

        function ensureFrame() {
            if (frame) { return; }
            frameReady = false;
            frame = el('iframe', { sandbox: 'allow-scripts', allow: 'cross-origin-isolated', title: 'runner', 'aria-hidden': 'true', tabindex: '-1', class: 'code-runner-frame' });
            frame.src = app.dataset.runnerUrl;
            document.body.appendChild(frame);
            // If the runner page never reports in (blocked by the browser, missing headers, ...)
            // say so instead of showing "Loading…" forever; the next Run tries again.
            var thisFrame = frame;
            setTimeout(function () {
                if (frame !== thisFrame || frameReady) { return; }
                // Some browsers refuse the isolated setup. Switch this browser to the non-isolated mode
                // (input box instead of live input) once and reload; work is restored from the draft.
                if (window.crossOriginIsolated && !/(^|; )mathub_nolive=/.test(document.cookie)) {
                    document.cookie = 'mathub_nolive=1; path=/assignments; max-age=31536000; SameSite=Lax';
                    location.reload();
                    return;
                }
                var waiting = queue.filter(function (m) { return m.t === 'run'; });
                queue = [];
                thisFrame.remove();
                frame = null;
                waiting.forEach(function (m) {
                    var l = listeners[m.id];
                    if (l) { l({ t: 'out', id: m.id, s: 'stderr', text: t('code_runner_blocked') + '\n' }); l({ t: 'done', id: m.id, ok: false, reason: 'crash' }); }
                });
            }, 8000);
            if (!messageHooked) { messageHooked = true; window.addEventListener('message', onRunnerMessage); }
        }
        function onRunnerMessage(e) {
            if (!frame || e.source !== frame.contentWindow) { return; }
            var m = e.data || {};
            if (m.t === 'ready') { frameReady = true; queue.splice(0).forEach(sendToFrame); return; }
            var l = listeners[m.id];
            if (l) { l(m); }
        }
        function sendToFrame(m) { frame.contentWindow.postMessage(m, '*'); }
        function post(m) { ensureFrame(); if (frameReady) { sendToFrame(m); } else { queue.push(m); } }

        // Start fetching Pyodide in the background once the exam is on screen, so the first Run is quick.
        if (questions.some(function (q) { return q.language === 'python'; })) {
            setTimeout(function () { if (!state.done) { post({ t: 'preload', language: 'python', base: pyBase }); } }, 1500);
        }

        var running = null; // { qid, id }

        // ------------------------------------------------------------------
        // Server autosave
        // ------------------------------------------------------------------
        var dirty = {}, inflight = false, saveTimer = null, fails = 0;
        var statusBox = el('div', { class: 'code-save', role: 'status', 'aria-live': 'polite' });

        function setStatus(kind, at) {
            var text = '';
            if (kind === 'saved') {
                var d = new Date((at || Math.floor(Date.now() / 1000)) * 1000);
                text = t('code_saved') + ' ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
            } else if (kind === 'saving') { text = t('code_saving'); }
            else if (kind === 'pending') { text = t('code_unsaved'); }
            else if (kind === 'error') { text = t('code_save_failed'); }
            statusBox.textContent = text;
            statusBox.classList.toggle('code-save-error', kind === 'error');
        }
        function hasDirty() { return Object.keys(dirty).length > 0; }

        function schedule(delay) {
            if (saveTimer) { return; }
            saveTimer = setTimeout(function () { saveTimer = null; flush(false); }, delay);
        }

        function flush(unloading) {
            if (inflight || state.done || state.readOnly || !state.sid || !hasDirty()) { return; }
            var ids = Object.keys(dirty), payload = {};
            ids.forEach(function (id) { payload[id] = typeof state.answers[id] === 'string' ? state.answers[id] : ''; });
            var fd = new FormData();
            fd.append('csrf_token', app.dataset.csrf);
            fd.append('payload', JSON.stringify(payload));
            inflight = true;
            setStatus('saving');
            var done = function (data) {
                inflight = false;
                if (data && data.ok) {
                    fails = 0;
                    ids.forEach(function (id) { if (state.answers[id] === payload[id] || (state.answers[id] === undefined && payload[id] === '')) { delete dirty[id]; } });
                    if (hasDirty()) { setStatus('pending'); schedule(SAVE_DELAY / 2); } else { setStatus('saved', data.at); }
                } else {
                    fails++;
                    setStatus('error');
                    // 429 "retry" (too fast) or a network/server problem: back off with jitter.
                    schedule(Math.min(RETRY_MAX, RETRY_BASE * Math.pow(2, Math.min(fails, 4))) + Math.random() * 1500);
                }
            };
            try {
                window.MathubCsrf.post(app.dataset.saveUrl + encodeURIComponent(state.sid), fd, { keepalive: !!unloading })
                    .then(done, function () { done(null); });
            } catch (e) { done(null); }
        }

        function markDirty(qid) {
            dirty[qid] = true;
            state.codeAt[qid] = Date.now();
            if (api.free) { return; }
            setStatus('pending');
            schedule(SAVE_DELAY + Math.random() * SAVE_JITTER);
        }

        document.addEventListener('visibilitychange', function () { if (document.hidden) { flush(true); } });
        window.addEventListener('pagehide', function () { flush(true); });

        // ------------------------------------------------------------------
        // Layout
        // ------------------------------------------------------------------
        var root = el('div', { class: 'code-exam' });
        var side = el('aside', { class: 'code-side', 'aria-label': t('code_assignments') });
        var list = el('ul', { class: 'code-list' });
        var main = el('div', { class: 'code-main' });
        var sideHead = el('div', { class: 'code-side-head' }, [el('h2', { class: 'code-side-title', text: t('code_assignments') })]);
        // The site header (with its theme switch) is hidden in the IDE, so the sidebar carries a copy.
        var siteToggle = !api.free && document.querySelector('.site-header [data-theme-toggle]');
        if (siteToggle) {
            var toggle = siteToggle.cloneNode(true);
            toggle.className = 'theme-toggle theme-toggle-compact code-theme-toggle';
            sideHead.appendChild(toggle);
        }
        side.appendChild(sideHead);
        side.appendChild(list);
        // Free editor (api.free): nothing is saved or submitted, and a blank editor has no task list at all.
        if (!api.free) { side.appendChild(el('div', { class: 'code-side-foot' }, [statusBox, api.errorBox, api.submitButton])); }
        if (!(api.free && questions.length === 1 && questions[0].blank)) { root.appendChild(side); } else { root.classList.add('code-exam-blank'); }
        root.appendChild(main);

        var items = {}, panes = {}, currentId = null;

        // Share of the right-hand area given to the code (the rest is the console). Draggable, remembered.
        var SPLIT_KEY = 'mathub-code-split', SPLIT_DEFAULT = 66.7, SPLIT_MIN = 15, SPLIT_MAX = 85;
        var split = SPLIT_DEFAULT;
        try { var savedSplit = parseFloat(localStorage.getItem(SPLIT_KEY)); if (savedSplit >= SPLIT_MIN && savedSplit <= SPLIT_MAX) { split = savedSplit; } } catch (e) { /* ignore */ }
        function setSplit(v, persist) {
            split = Math.max(SPLIT_MIN, Math.min(SPLIT_MAX, v));
            root.style.setProperty('--code-split', split + '%');
            Object.keys(panes).forEach(function (id) { if (panes[id].divider) { panes[id].divider.setAttribute('aria-valuenow', String(Math.round(split))); } });
            if (persist) { try { localStorage.setItem(SPLIT_KEY, String(split)); } catch (e) { /* ignore */ } }
        }
        setSplit(split, false);

        function codeOf(q) { return typeof state.answers[q.id] === 'string' ? state.answers[q.id] : (q.starter || ''); }
        function isEdited(q) {
            var a = state.answers[q.id];
            return typeof a === 'string' && a.trim() !== '' && a !== (q.starter || '');
        }
        function refreshItem(q) {
            items[q.id].classList.toggle('is-edited', isEdited(q));
            items[q.id].querySelector('.code-item-mark').textContent = isEdited(q) ? '●' : '';
        }

        questions.forEach(function (q, i) {
            var btn = el('button', { type: 'button', class: 'code-item', 'data-qid': q.id }, [
                el('span', { class: 'code-item-num', text: String(i + 1) }),
                el('span', { class: 'code-item-title', text: q.text || (t('code_assignment') + ' ' + (i + 1)) }),
                el('span', { class: 'code-item-mark', 'aria-label': t('code_edited') })
            ]);
            btn.addEventListener('click', function () { select(q.id); });
            items[q.id] = btn;
            list.appendChild(el('li', {}, [btn]));
        });

        function select(qid) {
            currentId = qid;
            questions.forEach(function (q) {
                var on = q.id === qid;
                items[q.id].classList.toggle('is-active', on);
                if (on) { items[q.id].setAttribute('aria-current', 'true'); } else { items[q.id].removeAttribute('aria-current'); }
                if (panes[q.id]) { panes[q.id].root.hidden = !on; }
            });
            var q = questions.filter(function (x) { return x.id === qid; })[0];
            if (!panes[qid]) { panes[qid] = buildPane(q, questions.indexOf(q)); main.appendChild(panes[qid].root); }
            panes[qid].root.hidden = false;
            if (panes[qid].onShow) { panes[qid].onShow(); }
            try { sessionStorage.setItem('mathub-code-' + state.sid, qid); } catch (e) { /* ignore */ }
        }

        // ------------------------------------------------------------------
        // One assignment: tabs Popis / Kód
        // ------------------------------------------------------------------
        function buildPane(q, index) {
            var paneRoot = el('section', { class: 'code-pane', 'data-question-id': q.id, 'data-question-type': 'code' });
            var langName = q.language === 'python' ? 'Python' : 'JavaScript';
            if (!q.blank) {
                paneRoot.appendChild(el('header', { class: 'code-head' }, [
                    el('h2', { text: (index + 1) + '. ' + (q.text || t('code_assignment')) }),
                    el('span', { class: 'badge badge-blue', text: langName }),
                    api.free ? null : el('span', { class: 'q-points', text: api.fmtPoints(q.points) })
                ]));
            }

            var tabs = el('div', { class: 'code-tabs', role: 'tablist' });
            if (q.blank) { tabs.hidden = true; }
            var tabTask = el('button', { type: 'button', role: 'tab', class: 'code-tab', id: 'tab-task-' + q.id, 'aria-controls': 'panel-task-' + q.id, text: t('code_tab_task') });
            var tabCode = el('button', { type: 'button', role: 'tab', class: 'code-tab', id: 'tab-code-' + q.id, 'aria-controls': 'panel-code-' + q.id, text: t('code_tab_code') });
            tabs.appendChild(tabTask);
            tabs.appendChild(tabCode);

            // --- Zadání: server-rendered Markdown
            var task = el('div', { class: 'code-panel material code-task', role: 'tabpanel', id: 'panel-task-' + q.id, 'aria-labelledby': tabTask.id });
            task.innerHTML = q.descriptionHtml || '';
            if (!task.textContent.trim()) { task.appendChild(el('p', { class: 'muted', text: t('code_no_description') })); }
            task.querySelectorAll('a').forEach(function (a) { a.target = '_blank'; a.rel = 'noopener noreferrer'; });

            // --- Kód: the editor (top part of the right-hand area)
            var code = el('div', { class: 'code-panel code-code', role: 'tabpanel', id: 'panel-code-' + q.id, 'aria-labelledby': tabCode.id });
            var holder = el('div', { class: 'code-editor' });
            code.appendChild(holder);

            // --- Console (bottom part): control buttons first, then input box and output
            var runBtn = el('button', { type: 'button', class: 'code-run', text: '▶ ' + t('code_run') });
            var stopBtn = el('button', { type: 'button', class: 'button-secondary', text: t('code_stop'), hidden: 'hidden' });
            var resetBtn = el('button', { type: 'button', class: 'button-secondary', text: t('code_reset') });
            var clearBtn = el('button', { type: 'button', class: 'button-secondary', text: t('code_clear') });
            var runInfo = el('span', { class: 'code-run-info', role: 'status', 'aria-live': 'polite' });
            var consoleBox = el('section', { class: 'code-console', 'aria-label': t('code_console') });
            consoleBox.appendChild(el('div', { class: 'code-toolbar' }, [runBtn, stopBtn, resetBtn, el('span', { class: 'toolbar-spacer' }), runInfo, clearBtn]));

            var stdin = el('textarea', { class: 'mono code-stdin', rows: '3', placeholder: t('code_stdin_ph'), 'aria-label': t('code_stdin') });
            var stdinBox = el('details', { class: 'code-stdin-box' }, [el('summary', { text: t('code_stdin') }), stdin]);
            stdinBox.hidden = window.crossOriginIsolated === true; // live console instead (see 'mode')
            consoleBox.appendChild(stdinBox);

            var output = el('pre', { class: 'code-output', 'aria-label': t('code_output'), tabindex: '0' });
            // Live console: while the program waits for input() / prompt(), this field appears right
            // after the text the program printed (usually its prompt), like a terminal.
            var liveInput = el('input', { type: 'text', class: 'code-console-input', autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', 'aria-label': t('code_console_input'), hidden: 'hidden' });
            output.addEventListener('click', function () { if (!liveInput.hidden) { liveInput.focus(); } });
            consoleBox.appendChild(output);

            // Reserved for the guarded chatbot (not implemented).
            var chatSlot = el('aside', { class: 'code-chat', 'data-chat-slot': q.id, hidden: 'hidden' });
            consoleBox.appendChild(chatSlot);

            // --- Draggable border between code and console
            var divider = el('div', { class: 'code-divider', role: 'separator', 'aria-orientation': 'horizontal', 'aria-label': t('code_resize'), 'aria-valuemin': String(SPLIT_MIN), 'aria-valuemax': String(SPLIT_MAX), 'aria-valuenow': String(Math.round(split)), tabindex: '0', title: t('code_resize') });
            var splitBox = el('div', { class: 'code-split' });
            var top = el('div', { class: 'code-top' }, [tabs, task, code]);
            splitBox.appendChild(top);
            splitBox.appendChild(divider);
            splitBox.appendChild(consoleBox);
            paneRoot.appendChild(splitBox);

            divider.addEventListener('pointerdown', function (e) {
                if (e.button !== undefined && e.button !== 0) { return; }
                e.preventDefault();
                divider.setPointerCapture(e.pointerId);
                root.classList.add('is-resizing');
                var rect = splitBox.getBoundingClientRect();
                var move = function (ev) { setSplit((ev.clientY - rect.top) / rect.height * 100, false); };
                var up = function () {
                    divider.removeEventListener('pointermove', move);
                    divider.removeEventListener('pointerup', up);
                    divider.removeEventListener('pointercancel', up);
                    root.classList.remove('is-resizing');
                    setSplit(split, true);
                    if (editor) { editor.view.requestMeasure(); }
                };
                divider.addEventListener('pointermove', move);
                divider.addEventListener('pointerup', up);
                divider.addEventListener('pointercancel', up);
            });
            divider.addEventListener('keydown', function (e) {
                var step = e.shiftKey ? 10 : 3;
                if (e.key === 'ArrowUp') { setSplit(split - step, true); }
                else if (e.key === 'ArrowDown') { setSplit(split + step, true); }
                else if (e.key === 'Home') { setSplit(SPLIT_MIN, true); }
                else if (e.key === 'End') { setSplit(SPLIT_MAX, true); }
                else { return; }
                e.preventDefault();
                if (editor) { editor.view.requestMeasure(); }
            });
            divider.addEventListener('dblclick', function () { setSplit(SPLIT_DEFAULT, true); if (editor) { editor.view.requestMeasure(); } });

            // --- tabs behaviour
            function showTab(which) {
                var isTask = which === 'task';
                tabTask.setAttribute('aria-selected', String(isTask));
                tabCode.setAttribute('aria-selected', String(!isTask));
                tabTask.tabIndex = isTask ? 0 : -1;
                tabCode.tabIndex = isTask ? -1 : 0;
                tabTask.classList.toggle('is-active', isTask);
                tabCode.classList.toggle('is-active', !isTask);
                task.hidden = !isTask;
                code.hidden = isTask;
                if (!isTask && editor) { editor.view.requestMeasure(); }
            }
            tabTask.addEventListener('click', function () { showTab('task'); });
            tabCode.addEventListener('click', function () { showTab('code'); if (editor) { editor.focus(); } });
            tabs.addEventListener('keydown', function (e) {
                if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
                    var goCode = tabTask.getAttribute('aria-selected') === 'true';
                    showTab(goCode ? 'code' : 'task');
                    (goCode ? tabCode : tabTask).focus();
                    e.preventDefault();
                }
            });

            // --- editor
            var editor = null;
            if (window.MathubCode) {
                editor = window.MathubCode.create(holder, {
                    doc: codeOf(q), language: q.language, label: t('code_editor_label'),
                    onChange: function (v) { onCode(q, v); }
                });
            } else {
                var ta = el('textarea', { class: 'mono code-fallback', rows: '16', spellcheck: 'false' });
                ta.value = codeOf(q);
                ta.addEventListener('input', function () { onCode(q, ta.value); });
                holder.appendChild(ta);
                editor = { view: { requestMeasure: function () {} }, getValue: function () { return ta.value; }, setValue: function (v) { ta.value = v; onCode(q, v); }, focus: function () { ta.focus(); } };
            }
            holder.addEventListener('keydown', function (e) {
                if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); runBtn.click(); }
            });
            if (state.readOnly) {
                // Handed-in work, shown for looking only.
                var cm = holder.querySelector('.cm-content');
                if (cm) { cm.setAttribute('contenteditable', 'false'); }
                if (typeof ta !== 'undefined' && ta) { ta.readOnly = true; }
                resetBtn.hidden = true;
            }

            // --- output helpers
            var outChars = 0, OUT_MAX = 100000;
            function addText(stream, text) {
                if (outChars > OUT_MAX) { return; }
                outChars += text.length;
                var span = el('span', { class: 'out-' + stream });
                span.textContent = text;
                output.insertBefore(span, liveInput.hidden ? null : liveInput);
                output.scrollTop = output.scrollHeight;
            }
            function clearOutput() { hideInput(); output.innerHTML = ''; outChars = 0; }

            var activeRun = null;
            function showInput() {
                liveInput.value = '';
                liveInput.hidden = false;
                output.appendChild(liveInput);
                output.scrollTop = output.scrollHeight;
                liveInput.focus();
            }
            function hideInput() {
                liveInput.hidden = true;
                if (liveInput.parentNode) { liveInput.parentNode.removeChild(liveInput); }
            }
            function submitLine(eof) {
                if (!activeRun || liveInput.hidden) { return; }
                var text = eof ? '' : liveInput.value;
                hideInput();
                if (!eof) { addText('stdin', text + '\n'); }
                post({ t: 'stdin', id: activeRun, text: text, eof: !!eof });
            }
            liveInput.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); submitLine(false); }
                else if ((e.ctrlKey || e.metaKey) && (e.key === 'd' || e.key === 'D')) { e.preventDefault(); submitLine(true); }
                e.stopPropagation(); // keep exam-wide shortcuts out of the console
            });
            clearBtn.addEventListener('click', clearOutput);

            function setRunning(on) {
                runBtn.disabled = on;
                stopBtn.hidden = !on;
                if (!on) { runInfo.textContent = ''; }
            }

            var REASONS = { timeout: 'code_timeout', stopped: 'code_stopped', output: 'code_output_limit', crash: 'code_crashed' };

            runBtn.addEventListener('click', function () {
                if (running) { runInfo.textContent = t('code_busy'); return; }
                clearOutput();
                var id = ++seq;
                running = { qid: q.id, id: id };
                activeRun = id;
                setRunning(true);
                runInfo.textContent = q.language === 'python' ? t('code_loading') : t('code_running');
                var t0 = Date.now();
                listeners[id] = function (m) {
                    if (m.t === 'out') { addText(m.s, m.text); }
                    else if (m.t === 'input') { showInput(); runInfo.textContent = t('code_waiting'); }
                    else if (m.t === 'mode') {
                        // No live input (page not cross-origin isolated): fall back to the pre-filled input box.
                        stdinBox.hidden = m.live;
                        if (!m.live && /\b(input|prompt|readline)\s*\(/.test(editor.getValue())) { stdinBox.open = true; }
                    }
                    else if (m.t === 'img') {
                        var img = el('img', { class: 'code-figure', alt: t('code_figure'), src: m.url });
                        output.appendChild(img);
                        output.scrollTop = output.scrollHeight;
                    } else if (m.t === 'status') {
                        if (m.text === 'loading') { runInfo.textContent = t('code_loading'); }
                        else if (m.text === 'packages') { runInfo.textContent = t('code_packages'); }
                        else if (m.text === 'running') { runInfo.textContent = t('code_running'); if (!liveInput.hidden) { runInfo.textContent = t('code_waiting'); } }
                        else if (m.text.indexOf('pkg:') === 0) { runInfo.textContent = m.text.slice(4).slice(0, 80); }
                    } else if (m.t === 'done') {
                        delete listeners[id];
                        running = null;
                        activeRun = null;
                        hideInput();
                        setRunning(false);
                        if (m.reason && REASONS[m.reason]) { addText('info', '\n' + t(REASONS[m.reason]) + '\n'); }
                        else if (m.ok) { addText('info', (output.textContent ? '\n' : '') + t('code_finished').replace('{s}', ((Date.now() - t0) / 1000).toFixed(1)) + '\n'); }
                    }
                };
                post({ t: 'run', id: id, language: q.language, code: editor.getValue(), stdin: stdin.value, base: pyBase });
            });
            stopBtn.addEventListener('click', function () { post({ t: 'stop' }); });

            resetBtn.addEventListener('click', function () {
                api.showDialog(t('code_reset_confirm'), t('code_reset'), t('dialog_cancel')).then(function (yes) {
                    if (yes) { editor.setValue(q.starter || ''); editor.focus(); }
                });
            });

            if (M.chat && q.chat && typeof M.chat.mount === 'function') {
                try { chatSlot.hidden = false; M.chat.mount(q, chatSlot, api); } catch (e) { chatSlot.hidden = true; }
            }

            showTab(q.blank ? 'code' : 'task');
            return { root: paneRoot, divider: divider, onShow: function () { if (editor) { editor.view.requestMeasure(); } } };
        }

        function onCode(q, value) {
            api.setAnswer(q.id, value);
            markDirty(q.id);
            refreshItem(q);
        }

        // Stop a run that outlives its page state (submitted / time up).
        window.addEventListener('mathub-exam-done', function () { if (frame) { post({ t: 'stop' }); } });

        questions.forEach(refreshItem);
        var first = questions.length ? questions[0].id : null;
        try {
            var remembered = sessionStorage.getItem('mathub-code-' + state.sid);
            if (remembered && items[remembered]) { first = remembered; }
        } catch (e) { /* ignore */ }
        if (first) { select(first); }
        // Work restored from this browser that is newer than the server's copy goes up again.
        (state.resumeDirty || []).forEach(function (qid) { dirty[qid] = true; });
        state.resumeDirty = [];
        if (hasDirty()) { setStatus('pending'); schedule(2000 + Math.random() * 1500); }

        return root;
    };
})();

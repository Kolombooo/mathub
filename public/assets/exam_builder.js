/* Teacher-side exam builder. Keeps questions in an array, renders editors,
 * and serialises everything into the hidden #questions-json field on submit.
 * The server re-validates and normalises everything (Exams::normalizeQuestions). */
(function () {
    'use strict';

    var data = JSON.parse(document.getElementById('exam-data').textContent) || [];
    var container = document.getElementById('questions');
    var form = document.getElementById('exam-form');
    var questions = data;

    var i18nNode = document.getElementById('builder-i18n');
    var I18N = i18nNode ? (JSON.parse(i18nNode.textContent) || {}) : {};
    function t(key, fallback) { return I18N['builder.' + key] || fallback; }

    var LABELS = {
        radio: t('type.radio', 'Radio'), checkbox: t('type.checkbox', 'Checkbox'), select: t('type.select', 'Select'),
        short_text: t('type.short_text', 'Short text'), number: t('type.number', 'Number'), long_text: t('type.long_text', 'Long text'),
        match: t('type.match', 'Connect A to B'), draw: t('type.draw', 'Draw'),
        code: t('type.code', 'Assignment'), essay: t('type.essay', 'Essay')
    };

    function el(tag, attrs, children) {
        var n = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            if (k === 'class') { n.className = attrs[k]; }
            else if (k === 'text') { n.textContent = attrs[k]; }
            else { n.setAttribute(k, attrs[k]); }
        });
        (children || []).forEach(function (c) { if (c) { n.appendChild(c); } });
        return n;
    }

    function btn(text, onClick, cls) {
        var b = el('button', { type: 'button', class: cls || 'button-secondary', text: text });
        b.addEventListener('click', onClick);
        return b;
    }

    var ICONS = {
        up: 'M12 8l-6 6 1.4 1.4L12 10.8l4.6 4.6L18 14z',
        down: 'M12 16l6-6-1.4-1.4L12 13.2 7.4 8.6 6 10z',
        trash: 'M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z',
        close: 'M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z'
    };
    function iconBtn(name, label, onClick, cls) {
        var b = el('button', { type: 'button', class: 'icon-action ' + (cls || ''), title: label, 'aria-label': label });
        b.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="' + ICONS[name] + '"/></svg>';
        b.addEventListener('click', onClick);
        return b;
    }

    function blank(type) {
        var q = { type: type, text: '', points: 1 };
        if (type === 'radio' || type === 'checkbox' || type === 'select') {
            q.options = [{ text: '', correct: false }, { text: '', correct: false }];
        } else if (type === 'short_text' || type === 'number') {
            q.accepted = [];
            if (type === 'number') { q.tolerance = 0; }
        } else if (type === 'match') {
            q.pairs = [{ left: '', right: '' }, { left: '', right: '' }];
        } else if (type === 'code') {
            q.points = 10;
            q.description = '';
            q.language = 'python';
            q.starter = '';
            q.chat = false;
        }
        return q;
    }

    function move(i, d) {
        var j = i + d;
        if (j < 0 || j >= questions.length) { return; }
        var tmp = questions[i]; questions[i] = questions[j]; questions[j] = tmp;
        render();
    }

    function textInput(value, placeholder, onChange, cls) {
        var i = el('input', { type: 'text', placeholder: placeholder || '', class: cls || '' });
        i.value = value || '';
        i.addEventListener('input', function () { onChange(i.value); });
        return i;
    }

    // --- type specific editors ---------------------------------------

    function optionsEditor(q) {
        var multi = q.type === 'checkbox';
        var wrap = el('div', { class: 'opts' });
        q.options.forEach(function (o, idx) {
            var cb = el('input', { type: 'checkbox' });
            cb.checked = !!o.correct;
            cb.addEventListener('change', function () { o.correct = cb.checked; });
            wrap.appendChild(el('div', { class: 'opt-row' }, [
                cb,
                textInput(o.text, t('option', 'Option') + ' ' + (idx + 1), function (v) { o.text = v; }),
                iconBtn('close', t('remove', 'Remove'), function () { q.options.splice(idx, 1); render(); })
            ]));
        });
        wrap.appendChild(btn(t('add_option', '+ Option'), function () { q.options.push({ text: '', correct: false }); render(); }));
        return wrap;
    }

    function acceptedEditor(q) {
        var wrap = el('div', { class: 'opts' });
        q.accepted.forEach(function (a, idx) {
            wrap.appendChild(el('div', { class: 'opt-row' }, [
                textInput(a, t('accepted_answer', 'Accepted answer'), function (v) { q.accepted[idx] = v; }),
                iconBtn('close', t('remove', 'Remove'), function () { q.accepted.splice(idx, 1); render(); })
            ]));
        });
        wrap.appendChild(btn(t('add_accepted', '+ Accepted answer'), function () { q.accepted.push(''); render(); }));
        if (q.type === 'number') {
            var tol = el('input', { type: 'number', step: 'any', min: '0' });
            tol.value = q.tolerance || 0;
            tol.addEventListener('input', function () { q.tolerance = parseFloat(tol.value) || 0; });
            wrap.appendChild(el('label', { class: 'inline-label' }, [document.createTextNode(t('tolerance', 'Tolerance') + ' ±'), tol]));
        }
        return wrap;
    }

    function pairsEditor(q) {
        var wrap = el('div', { class: 'opts' });
        q.pairs.forEach(function (p, idx) {
            wrap.appendChild(el('div', { class: 'opt-row' }, [
                textInput(p.left, 'A', function (v) { p.left = v; }),
                el('span', { text: '→' }),
                textInput(p.right, 'B', function (v) { p.right = v; }),
                iconBtn('close', t('remove', 'Remove'), function () { q.pairs.splice(idx, 1); render(); })
            ]));
        });
        wrap.appendChild(btn(t('add_pair', '+ Pair'), function () { q.pairs.push({ left: '', right: '' }); render(); }));
        return wrap;
    }

    // Code assignment: title, language, Markdown description, starting code (with the
    // same highlighting editor the students get), and the reserved chatbot switch.
    var editors = [];
    var codeTab = 'task';
    var selected = 0;
    var isCodeKind = !!document.querySelector('#add-type[value=code]');
    function codeEditor(q) {
        var wrap = el('div', { class: 'opts code-opts' });

        var lang = el('select', {}, [
            el('option', { value: 'python', text: 'Python' }),
            el('option', { value: 'javascript', text: 'JavaScript' })
        ]);
        lang.value = q.language || 'python';
        var holder = el('div', { class: 'code-editor code-editor-builder' });
        var editor = null;
        function mount() {
            if (editor) { editor.destroy(); editors.splice(editors.indexOf(editor), 1); }
            holder.innerHTML = '';
            if (!window.MathubCode) {
                var fallback = el('textarea', { rows: '8', class: 'mono' });
                fallback.value = q.starter || '';
                fallback.addEventListener('input', function () { q.starter = fallback.value; });
                holder.appendChild(fallback);
                return;
            }
            editor = window.MathubCode.create(holder, {
                doc: q.starter || '', language: q.language || 'python', label: t('code_starter', 'Starting code'),
                onChange: function (v) { q.starter = v; }
            });
            editors.push(editor);
        }
        lang.addEventListener('change', function () { q.language = lang.value; mount(); });

        var desc = el('textarea', { rows: '8', class: 'mono', placeholder: t('code_description_ph', 'Assignment text in Markdown…') });
        desc.value = q.description || '';
        desc.addEventListener('input', function () { q.description = desc.value; });

        var chat = el('input', { type: 'checkbox', disabled: 'disabled' });
        chat.checked = !!q.chat;

        var taskPanel = el('div', { class: 'code-panel' }, [
            el('label', {}, [document.createTextNode(t('code_description', 'Description (Markdown) – shown in the “Zadání” tab')), desc])
        ]);
        var codePanel = el('div', { class: 'code-panel' }, [
            el('label', { class: 'inline-label' }, [document.createTextNode(t('code_language', 'Language')), lang]),
            holder
        ]);
        var mounted = false;
        function showTab(name) {
            codeTab = name;
            var isCodeTab = name === 'code';
            taskPanel.hidden = isCodeTab;
            codePanel.hidden = !isCodeTab;
            tabTask.classList.toggle('is-active', !isCodeTab);
            tabCode.classList.toggle('is-active', isCodeTab);
            if (isCodeTab && !mounted) { mounted = true; mount(); }
        }
        var tabTask = el('button', { type: 'button', class: 'code-tab' }); tabTask.textContent = 'Zadání';
        var tabCode = el('button', { type: 'button', class: 'code-tab' }); tabCode.textContent = 'Kód';
        tabTask.addEventListener('click', function () { showTab('task'); });
        tabCode.addEventListener('click', function () { showTab('code'); });
        wrap.appendChild(el('div', { class: 'code-tabs' }, [tabTask, tabCode]));
        wrap.appendChild(taskPanel);
        wrap.appendChild(codePanel);
        wrap.appendChild(el('label', { class: 'inline-label' }, [chat, document.createTextNode(' ' + t('code_chat', 'Chatbot assistant (coming soon)'))]));
        showTab(codeTab);
        return wrap;
    }

    function cardFor(q, i) {
        var isCode = q.type === 'code';
        var isEssay = q.type === 'essay';
        var text = isCode
            ? el('input', { type: 'text', maxlength: '200', placeholder: t('code_title', 'Assignment title') })
            : el('textarea', { rows: isEssay ? '5' : '2', placeholder: isEssay ? t('essay_prompt', 'Essay prompt (what the student should write about)') : t('question_text', 'Question text') });
        text.value = q.text || '';
        text.addEventListener('input', function () {
            q.text = text.value;
            var ot = document.querySelector('[data-o="' + i + '"] .q-outline-text');
            if (ot) { ot.textContent = q.text.trim() || LABELS[q.type]; }
            var it = container.querySelector('[data-item="' + i + '"] .code-item-title');
            if (it) { it.textContent = q.text || (t('type.code', 'Assignment') + ' ' + (i + 1)); }
        });

        var pts = el('input', { type: 'number', step: '0.5', min: '0', class: 'pts', 'aria-label': t('points', 'Points') });
        pts.value = q.points;
        pts.addEventListener('input', function () { q.points = parseFloat(pts.value) || 0; });

        var body = null;
        if (isCode) { body = codeEditor(q); }
        else if (q.options) { body = optionsEditor(q); }
        else if (q.accepted) { body = acceptedEditor(q); }
        else if (q.pairs) { body = pairsEditor(q); }
        else if (isEssay) { body = el('div'); }
        else { body = el('p', { class: 'muted', text: t('manual', 'Scored by hand.') }); }

        var qid = 'q' + i;
        var card = el('section', { class: 'qcard', id: qid, 'data-q': String(i), 'aria-label': (i + 1) + '. ' + LABELS[q.type] }, [
            el('header', { class: 'qcard-head' }, [
                el('span', { class: 'qnum', text: String(i + 1) }),
                el('span', { class: 'qtype', text: LABELS[q.type] }),
                el('span', { class: 'spacer' }),
                el('label', { class: 'inline-label' }, [el('span', { class: 'pts-text', text: t('points', 'Points') }), pts]),
                iconBtn('up', t('move_up', 'Move up'), function () { if (i > 0) { selected = i - 1; } move(i, -1); }),
                iconBtn('down', t('move_down', 'Move down'), function () { if (i < questions.length - 1) { selected = i + 1; } move(i, 1); }),
                iconBtn('trash', t('delete', 'Delete'), function () {
                    if (confirm(t('confirm_delete', 'Delete this question?'))) { questions.splice(i, 1); render(); }
                }, 'danger')
            ]),
            el('div', { class: 'qcard-body' }, [
                isCode ? null : el('div', { class: 'qcard-label', text: isEssay ? t('essay_label', 'Prompt') : t('question_label', 'Question') }),
                text,
                (isCode || isEssay || !(q.options || q.accepted || q.pairs)) ? null : el('div', { class: 'qcard-label', text: q.options ? t('answers_label', 'Answers') : (q.pairs ? t('pairs_label', 'Pairs') : t('correct_label', 'Correct answers')) }),
                body
            ])
        ]);
        return card;
    }

    // Left rail for long exams: one line per question, click to jump.
    function renderOutline() {
        var nav = document.getElementById('q-outline');
        if (!nav) { return; }
        nav.innerHTML = '';
        if (isCodeKind || questions.length < 2) { nav.hidden = true; return; }
        nav.hidden = false;
        nav.appendChild(el('p', { class: 'q-outline-title', text: t('outline', 'Questions') + ' (' + questions.length + ')' }));
        var list = el('ol', { class: 'q-outline-list' });
        questions.forEach(function (q, i) {
            var a = el('a', { href: '#q' + i, class: 'q-outline-item' }, [
                el('span', { class: 'qnum', text: String(i + 1) }),
                el('span', { class: 'q-outline-text', text: (q.text || '').trim() || LABELS[q.type] })
            ]);
            a.addEventListener('click', function (e) {
                e.preventDefault();
                var c = document.getElementById('q' + i);
                if (c) { c.scrollIntoView({ block: 'start', behavior: 'smooth' }); var f = c.querySelector('textarea, input[type=text]'); if (f) { f.focus({ preventScroll: true }); } }
            });
            list.appendChild(el('li', { 'data-o': String(i) }, [a]));
        });
        nav.appendChild(list);
    }

    function render() {
        editors.forEach(function (e) { e.destroy(); });
        editors = [];
        container.innerHTML = '';
        if (selected >= questions.length) { selected = Math.max(0, questions.length - 1); }
        if (!isCodeKind) {
            questions.forEach(function (q, i) { container.appendChild(cardFor(q, i)); });
            renderOutline();
            syncAdd();
            return;
        }
        // Code content: exam-page layout, assignment list on the left, one editor on the right.
        container.className = 'code-exam code-exam-builder';
        var list = el('ul', { class: 'code-list' });
        questions.forEach(function (q, i) {
            var b = el('button', { type: 'button', class: 'code-item' + (i === selected ? ' is-active' : '') }, [
                el('span', { class: 'code-item-num', text: String(i + 1) }),
                el('span', { class: 'code-item-title', text: q.text || (t('type.code', 'Assignment') + ' ' + (i + 1)) })
            ]);
            b.addEventListener('click', function () { selected = i; render(); });
            var li = el('li', {}, [b]);
            li.setAttribute('data-item', String(i));
            list.appendChild(li);
        });
        var foot = el('div', { class: 'code-side-foot' });
        container.appendChild(el('aside', { class: 'code-side' }, [
            el('p', { class: 'code-side-title', text: t('type.code', 'Assignment') + ' (' + questions.length + ')' }),
            list, foot
        ]));
        foot.appendChild(addWrap);
        var main = el('div', { class: 'code-main' });
        if (questions.length) { main.appendChild(cardFor(questions[selected], selected)); }
        container.appendChild(main);
    }

    var addButton = document.getElementById('add-question');
    var addWrap = addButton.parentNode;
    // Essay content is one document: once it has its question there is nothing more to add.
    function syncAdd() { if (addButton.dataset.single) { addButton.style.display = questions.length > 0 ? 'none' : ''; } }
    addButton.addEventListener('click', function () {
        if (addButton.dataset.single && questions.length) { return; }
        questions.push(blank(document.getElementById('add-type').value));
        selected = questions.length - 1;
        render();
        var cards = container.querySelectorAll('.qcard');
        if (cards.length) { cards[cards.length - 1].scrollIntoView({ block: 'center' }); }
    });

    form.addEventListener('submit', function () {
        document.getElementById('questions-json').value = JSON.stringify(questions);
    });

    render();
})();

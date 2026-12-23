/*
 * Free editor (student side). Opened by typing "#" or "#CODE" on the home page.
 * Same editor and runner as code exams (exam_code.js), but nothing is submitted or sent to the server:
 * no name, no time limit, no guard. The code is kept in this browser (localStorage) only.
 * "#" alone: one blank editor (Python or JavaScript). "#CODE": the tasks of that assignment.
 */
(function () {
    'use strict';
    var app = document.getElementById('exam-app');
    var main = document.getElementById('exam-main');
    if (!app || !main || !window.MathubExamCode) { return; }

    var T = JSON.parse(document.getElementById('exam-i18n').textContent);
    function t(key) { return T['exam.' + key] || T['free.' + key] || key; }
    var data = JSON.parse(document.getElementById('free-data').textContent);
    var key = app.dataset.storageKey;

    function el(tag, attrs, children) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            if (k === 'class') { node.className = attrs[k]; }
            else if (k === 'text') { node.textContent = attrs[k]; }
            else { node.setAttribute(k, attrs[k]); }
        });
        (children || []).forEach(function (c) { if (c) { node.appendChild(c); } });
        return node;
    }
    function showDialog(message) { return Promise.resolve(window.confirm(message)); }

    var saved = {};
    try { saved = JSON.parse(localStorage.getItem(key) || '{}') || {}; } catch (e) { saved = {}; }

    var blank = !data;
    var language = saved.language === 'javascript' ? 'javascript' : 'python';
    var state = { sid: null, answers: saved.answers || {}, codeAt: {}, readOnly: false, done: false, resumeDirty: [], free: true, exam: null };

    function persist() {
        try { localStorage.setItem(key, JSON.stringify({ answers: state.answers, language: language })); } catch (e) { /* storage full or blocked: fine */ }
    }
    function setAnswer(qid, value) { state.answers[qid] = value; persist(); }

    function build() {
        main.innerHTML = '';
        var questions = blank
            ? [{ id: 'free', type: 'code', text: '', language: language, starter: '', descriptionHtml: '', points: 0, blank: true }]
            : data.questions;
        state.exam = { kind: 'code', questions: questions };
        if (blank) {
            var select = el('select', { 'aria-label': t('language') }, [
                el('option', { value: 'python', text: 'Python' }),
                el('option', { value: 'javascript', text: 'JavaScript' })
            ]);
            select.value = language;
            select.addEventListener('change', function () { language = select.value; persist(); build(); });
            main.appendChild(el('div', { class: 'free-language' }, [el('label', {}, [document.createTextNode(t('language') + ' '), select])]));
        }
        main.appendChild(window.MathubExamCode.render({
            state: state, app: app, el: el, t: t, setAnswer: setAnswer, fmtPoints: function () { return ''; },
            showDialog: showDialog, free: true, submitButton: null, errorBox: null
        }));
    }
    build();
})();

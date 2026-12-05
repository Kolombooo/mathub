import { EditorView, keymap, lineNumbers, highlightActiveLine, highlightActiveLineGutter, drawSelection, dropCursor, rectangularSelection, highlightSpecialChars } from '@codemirror/view';
import { EditorState, Compartment } from '@codemirror/state';
import { defaultKeymap, history, historyKeymap, indentWithTab } from '@codemirror/commands';
import { indentOnInput, bracketMatching, syntaxHighlighting, HighlightStyle, indentUnit, foldGutter, foldKeymap } from '@codemirror/language';
import { tags as t } from '@lezer/highlight';
import { closeBrackets, closeBracketsKeymap, autocompletion, completionKeymap } from '@codemirror/autocomplete';
import { searchKeymap, highlightSelectionMatches } from '@codemirror/search';
import { python } from '@codemirror/lang-python';
import { javascript } from '@codemirror/lang-javascript';

// Token colours come from CSS variables (--cm-*) so the editor follows the light/dark theme.
var highlight = HighlightStyle.define([
    { tag: [t.keyword, t.operatorKeyword, t.controlKeyword, t.definitionKeyword, t.moduleKeyword], color: 'var(--cm-keyword)' },
    { tag: [t.string, t.special(t.string), t.regexp], color: 'var(--cm-string)' },
    { tag: [t.number, t.bool, t.null, t.atom], color: 'var(--cm-number)' },
    { tag: [t.comment, t.lineComment, t.blockComment], color: 'var(--cm-comment)', fontStyle: 'italic' },
    { tag: [t.function(t.variableName), t.function(t.propertyName), t.definition(t.variableName)], color: 'var(--cm-function)' },
    { tag: [t.className, t.typeName, t.namespace], color: 'var(--cm-type)' },
    { tag: [t.propertyName, t.attributeName], color: 'var(--cm-property)' },
    { tag: [t.operator, t.punctuation, t.bracket, t.separator], color: 'var(--cm-punct)' },
    { tag: t.invalid, color: 'var(--red-text)' }
]);

function create(parent, opts) {
    var lang = opts.language === 'python' ? python() : javascript();
    var onChange = opts.onChange || function () {};
    var view = new EditorView({
        parent: parent,
        state: EditorState.create({
            doc: opts.doc || '',
            extensions: [
                lineNumbers(), highlightActiveLineGutter(), highlightSpecialChars(), history(), foldGutter(),
                drawSelection(), dropCursor(), EditorState.allowMultipleSelections.of(true),
                indentOnInput(), bracketMatching(), closeBrackets(), autocompletion(),
                rectangularSelection(), highlightActiveLine(), highlightSelectionMatches(),
                syntaxHighlighting(highlight),
                indentUnit.of(opts.language === 'python' ? '    ' : '  '),
                EditorState.tabSize.of(opts.language === 'python' ? 4 : 2),
                keymap.of([...closeBracketsKeymap, ...defaultKeymap, ...searchKeymap, ...historyKeymap, ...foldKeymap, ...completionKeymap, indentWithTab]),
                lang,
                EditorView.updateListener.of(function (u) { if (u.docChanged) { onChange(u.state.doc.toString()); } }),
                EditorView.contentAttributes.of({ 'aria-label': opts.label || 'Code editor', spellcheck: 'false', autocapitalize: 'off', autocorrect: 'off' })
            ]
        })
    });
    return {
        view: view,
        getValue: function () { return view.state.doc.toString(); },
        setValue: function (v) { view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: v } }); },
        focus: function () { view.focus(); },
        destroy: function () { view.destroy(); }
    };
}
window.MathubCode = { create: create };

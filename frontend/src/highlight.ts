// Tiny dependency-free Python highlighter. Returns HTML-escaped markup with <span class="tok-*">.
const KEYWORDS = new Set('and as assert async await break class continue def del elif else except finally for from global if import in is lambda nonlocal not or pass raise return try while with yield match case'.split(' '));
const CONSTANTS = new Set(['True', 'False', 'None']);
const BUILTINS = new Set('print len range int float str list dict set tuple input open sum min max abs sorted enumerate zip map filter bool type isinstance round reversed any all super self'.split(' '));

const esc = (s: string) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const span = (cls: string, s: string) => `<span class="tok-${cls}">${esc(s)}</span>`;

const TOKEN =
  /(#[^\n]*)|("""[\s\S]*?(?:"""|$)|'''[\s\S]*?(?:'''|$)|[rbfRBF]{0,2}"(?:\\.|[^"\\\n])*"?|[rbfRBF]{0,2}'(?:\\.|[^'\\\n])*'?)|(\b\d[\d_]*\.?\d*(?:[eE][+-]?\d+)?\b)|(@?[A-Za-z_]\w*)/g;

export function highlightPython(code: string): string {
  let out = '';
  let last = 0;
  let prevWord = '';
  for (const m of code.matchAll(TOKEN)) {
    const i = m.index ?? 0;
    out += esc(code.slice(last, i));
    last = i + m[0].length;
    if (m[1]) out += span('comment', m[1]);
    else if (m[2]) out += span('string', m[2]);
    else if (m[3]) out += span('number', m[3]);
    else {
      const w = m[4];
      if (w.startsWith('@')) out += span('decorator', w);
      else if (KEYWORDS.has(w)) out += span('keyword', w);
      else if (CONSTANTS.has(w)) out += span('constant', w);
      else if (prevWord === 'def' || prevWord === 'class') out += span('def', w);
      else if (BUILTINS.has(w)) out += span('builtin', w);
      else out += esc(w);
      prevWord = w;
      continue;
    }
    prevWord = '';
  }
  return out + esc(code.slice(last));
}

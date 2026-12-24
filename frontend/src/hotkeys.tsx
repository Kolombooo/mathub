import { Children, cloneElement, isValidElement, useEffect, useRef, useSyncExternalStore, type ReactElement, type ReactNode } from 'react';

/* ---------- Actions and their default keys ---------- */

export interface ActionDef {
  id: string;
  /** English label (translated in the settings page). */
  label: string;
  group: 'Navigation' | 'Tabs' | 'Page' | 'Dialogs';
  def: string;
  /** Fixed keys can only be hidden, not rebound. */
  fixed?: boolean;
}

const DIGITS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0'];
export const TAB_KEYS = ['q', 'w', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p'];

export const ACTIONS: ActionDef[] = [
  ...DIGITS.map((d, i) => ({ id: `nav.${i + 1}`, label: `Sidebar link ${i + 1}`, group: 'Navigation' as const, def: d })),
  ...TAB_KEYS.map((k, i) => ({ id: `tab.${i + 1}`, label: `Tab ${i + 1}`, group: 'Tabs' as const, def: k })),
  { id: 'search', label: 'Search everything', group: 'Navigation', def: 'ctrl+f' },
  { id: 'new', label: 'Create new', group: 'Page', def: 'n' },
  { id: 'save', label: 'Save', group: 'Page', def: 'ctrl+s' },
  { id: 'back', label: 'Go back', group: 'Page', def: 'backspace' },
  { id: 'filter', label: 'Open filters', group: 'Page', def: 'f' },
  { id: 'mark', label: 'Mark next submission', group: 'Page', def: 'm' },
  { id: 'variant', label: 'Add paper variant', group: 'Page', def: 'v' },
  { id: 'prev', label: 'Previous submission', group: 'Page', def: 'arrowleft' },
  { id: 'next', label: 'Next submission', group: 'Page', def: 'arrowright' },
  { id: 'markdone', label: 'Save, mark and go to next', group: 'Page', def: 'ctrl+enter' },
  { id: 'confirm', label: 'Dialog: confirm', group: 'Dialogs', def: 'enter', fixed: true },
  { id: 'cancel', label: 'Dialog: cancel', group: 'Dialogs', def: 'esc', fixed: true },
];
const BY_ID: Record<string, ActionDef> = Object.fromEntries(ACTIONS.map((a) => [a.id, a]));

/* ---------- Preferences (kept in this browser) ---------- */

export interface Prefs {
  /** Master switch for the key hints. */
  show: boolean;
  keys: Record<string, string>;
  /** Hints switched off one by one. */
  hidden: Record<string, boolean>;
}
const STORE = 'newadmin-shortcuts';
let prefs: Prefs = load();
const listeners = new Set<() => void>();

function load(): Prefs {
  try {
    const p = JSON.parse(localStorage.getItem(STORE) ?? '{}');
    return { show: p.show !== false, keys: p.keys ?? {}, hidden: p.hidden ?? {} };
  } catch {
    return { show: true, keys: {}, hidden: {} };
  }
}
function applyBody() {
  const c = document.body.classList;
  c.toggle('hide-key-hints', !prefs.show);
  c.toggle('hide-hint-confirm', !!prefs.hidden.confirm);
  c.toggle('hide-hint-cancel', !!prefs.hidden.cancel);
}
applyBody();

export function setPrefs(next: Prefs) {
  prefs = next;
  try {
    localStorage.setItem(STORE, JSON.stringify(next));
  } catch {
    /* storage unavailable */
  }
  applyBody();
  listeners.forEach((l) => l());
}
export function usePrefs(): Prefs {
  return useSyncExternalStore(
    (cb) => {
      listeners.add(cb);
      return () => listeners.delete(cb);
    },
    () => prefs,
  );
}
export const comboOf = (id: string): string => prefs.keys[id] ?? BY_ID[id]?.def ?? '';

/* ---------- Key matching and display ---------- */

const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform);
const SYMBOL: Record<string, string> = {
  backspace: '⌫',
  enter: '↵',
  esc: 'Esc',
  arrowleft: '←',
  arrowright: '→',
  arrowup: '↑',
  arrowdown: '↓',
  ctrl: isMac ? '⌘' : 'Ctrl',
  space: '␣',
};
const symbolOf = (part: string) => SYMBOL[part.toLowerCase()] ?? part.toUpperCase();

/** Dark key caps, like the ones in a macOS shortcut menu. */
export function Keycaps({ combo }: { combo: string }) {
  return (
    <span className="keycaps" aria-hidden>
      {combo.split('+').map((p, i) => (
        <kbd key={i} className="keycap">
          {symbolOf(p)}
        </kbd>
      ))}
    </span>
  );
}

/** Turns a keydown into a combo string ("ctrl+s", "n", "backspace"), or null for a bare modifier. */
export function comboFromEvent(e: KeyboardEvent): string | null {
  if (['Control', 'Shift', 'Alt', 'Meta'].includes(e.key)) return null;
  let key = e.key.toLowerCase();
  if (/^(Digit|Numpad)\d$/.test(e.code)) key = e.code.slice(-1);
  if (key === ' ') key = 'space';
  if (key === 'escape') key = 'esc';
  return `${e.ctrlKey || e.metaKey ? 'ctrl+' : ''}${key}`;
}

function matches(e: KeyboardEvent, combo: string): boolean {
  const parts = combo.toLowerCase().split('+');
  const key = parts.pop() as string;
  const ctrl = parts.includes('ctrl');
  if ((e.ctrlKey || e.metaKey) !== ctrl || e.altKey) return false;
  if (!ctrl && e.shiftKey) return false;
  // Digits go by physical key: on a Czech layout the number row types ě, š, č… without Shift.
  if (/^\d$/.test(key)) return e.code === `Digit${key}` || e.code === `Numpad${key}`;
  return e.key.toLowerCase() === key;
}

function isTyping(el: EventTarget | null): boolean {
  if (!(el instanceof HTMLElement)) return false;
  if (el.isContentEditable) return true;
  const tag = el.tagName;
  if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return true;
  return !!el.closest('[role="textbox"], [role="combobox"], .cm-editor');
}

function openModals(): HTMLElement[] {
  return Array.from(document.querySelectorAll<HTMLElement>('.ant-modal-wrap')).filter((el) => getComputedStyle(el).display !== 'none');
}
const blocked = () => openModals().length > 0 || !!document.querySelector('.ant-drawer-open');

/* ---------- Components ---------- */

export type KeyMap = Record<string, (() => void) | undefined | false>;

/**
 * Registers shortcuts (by action id) while mounted. Plain keys are ignored while typing in a field
 * or while a dialog is open; `ctrl+…` combos work inside fields. A falsy handler disables that action.
 */
export function Keys({ map }: { map: KeyMap }) {
  const ref = useRef(map);
  ref.current = map;
  useEffect(() => {
    const on = (e: KeyboardEvent) => {
      if (e.repeat || e.isComposing) return;
      for (const [id, fn] of Object.entries(ref.current)) {
        const combo = comboOf(id);
        if (!fn || !combo || !matches(e, combo)) continue;
        if (!combo.includes('ctrl+') && isTyping(e.target)) return;
        e.preventDefault();
        if (blocked()) return;
        fn();
        return;
      }
    };
    window.addEventListener('keydown', on);
    return () => window.removeEventListener('keydown', on);
  }, []);
  return null;
}

/**
 * Enter presses the main button of the top dialog, except destructive ones (Esc, which Ant Design already handles, cancels).
 * Mount once.
 */
export function DialogKeys() {
  useEffect(() => {
    const on = (e: KeyboardEvent) => {
      if (e.key !== 'Enter' || e.ctrlKey || e.metaKey || e.altKey || e.shiftKey || e.isComposing) return;
      const wraps = openModals();
      const wrap = wraps[wraps.length - 1];
      if (!wrap) return;
      const el = e.target as HTMLElement | null;
      if (el?.closest('textarea, button, a, [contenteditable="true"], [role="combobox"], .ant-picker, .ant-select-dropdown')) return;
      const btns = wrap.querySelectorAll<HTMLButtonElement>('.ant-modal-footer .ant-btn-primary, .ant-modal-confirm-btns .ant-btn-primary');
      const ok = btns[btns.length - 1];
      // Never let Enter trigger a destructive button (delete, discard…): those need a deliberate click.
      if (!ok || ok.disabled || ok.classList.contains('ant-btn-loading') || ok.classList.contains('ant-btn-dangerous')) return;
      e.preventDefault();
      ok.click();
    };
    window.addEventListener('keydown', on);
    return () => window.removeEventListener('keydown', on);
  }, []);
  return null;
}

/** Appends the key caps of `action` inside the wrapped button, tab or link. */
export function Hint({ action, children }: { action: string | null | undefined | false; children: ReactElement | ReactNode }) {
  const p = usePrefs();
  if (!action || !p.show || p.hidden[action] || !isValidElement(children)) return <>{children}</>;
  const combo = p.keys[action] ?? BY_ID[action]?.def;
  if (!combo) return <>{children}</>;
  const child = children as ReactElement<{ children?: ReactNode }>;
  return cloneElement(child, undefined, ...Children.toArray(child.props.children), <Keycaps key="keycaps" combo={combo} />);
}

/** Key caps on their own (for places where there is no button to wrap). */
export function HintCaps({ action, style }: { action: string; style?: React.CSSProperties }) {
  const p = usePrefs();
  const combo = p.keys[action] ?? BY_ID[action]?.def;
  if (!p.show || p.hidden[action] || !combo) return null;
  return (
    <span style={style}>
      <Keycaps combo={combo} />
    </span>
  );
}

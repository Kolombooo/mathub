import { Tooltip } from 'antd';
import type { TooltipProps } from 'antd';
import { useEffect, useRef, type ReactElement, type ReactNode } from 'react';

/** Keys that open tabs, in order (first tab = Q). */
export const TAB_KEYS = ['q', 'w', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p'];

const PRETTY: Record<string, string> = {
  backspace: 'Backspace',
  enter: 'Enter',
  arrowleft: '←',
  arrowright: '→',
  ctrl: 'Ctrl',
};

/** "ctrl+s" -> "Ctrl+S". */
export function prettyKey(combo: string): string {
  return combo
    .split('+')
    .map((p) => PRETTY[p.toLowerCase()] ?? p.toUpperCase())
    .join('+');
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

function modalOpen(): boolean {
  return Array.from(document.querySelectorAll<HTMLElement>('.ant-modal-wrap, .ant-drawer-open')).some((el) => getComputedStyle(el).display !== 'none');
}

export type KeyMap = Record<string, (() => void) | undefined | false>;

/**
 * Registers keyboard shortcuts while mounted. Plain keys are ignored while typing in a field
 * or while a dialog is open; `ctrl+…` combos work inside fields (and always stop the browser's own action).
 * A falsy handler disables that key.
 */
export function Keys({ map }: { map: KeyMap }) {
  const ref = useRef(map);
  ref.current = map;
  useEffect(() => {
    const on = (e: KeyboardEvent) => {
      if (e.repeat || e.isComposing) return;
      for (const [combo, fn] of Object.entries(ref.current)) {
        if (!fn || !matches(e, combo)) continue;
        const withCtrl = combo.toLowerCase().includes('ctrl+');
        if (!withCtrl && isTyping(e.target)) return;
        e.preventDefault();
        if (modalOpen()) return;
        fn();
        return;
      }
    };
    window.addEventListener('keydown', on);
    return () => window.removeEventListener('keydown', on);
  }, []);
  return null;
}

/** Shows the shortcut in a tooltip when the user hovers the wrapped button, tab or link. */
export function Hint({
  keys,
  children,
  placement,
}: {
  keys: string | null | undefined | false;
  children: ReactElement | ReactNode;
  placement?: TooltipProps['placement'];
}) {
  if (!keys) return <>{children}</>;
  return (
    <Tooltip title={<kbd className="kbd-hint">{prettyKey(keys)}</kbd>} placement={placement ?? 'bottom'} mouseEnterDelay={0.3}>
      {children as ReactElement}
    </Tooltip>
  );
}

import { useSyncExternalStore } from 'react';

/** Which tab each page type opens on when the link doesn't name one. Kept in this browser. */
export const TAB_CHOICES = {
  class: ['topics', 'students'],
  assignment: ['setup', 'paper', 'results'],
  settings: ['account', 'claude', 'accounts', 'personalization', 'shortcuts'],
} as const;
export type TabPage = keyof typeof TAB_CHOICES;

const FALLBACK: Record<TabPage, string> = { class: 'students', assignment: 'setup', settings: 'account' };
const STORE = 'newadmin-default-tabs';
let prefs: Partial<Record<TabPage, string>> = load();
const listeners = new Set<() => void>();

function load(): Partial<Record<TabPage, string>> {
  try {
    return JSON.parse(localStorage.getItem(STORE) ?? '{}') ?? {};
  } catch {
    return {};
  }
}

export function defaultTab(page: TabPage): string {
  const v = prefs[page];
  return v && (TAB_CHOICES[page] as readonly string[]).includes(v) ? v : FALLBACK[page];
}

export function setDefaultTab(page: TabPage, tab: string) {
  prefs = { ...prefs, [page]: tab };
  try {
    localStorage.setItem(STORE, JSON.stringify(prefs));
  } catch {
    /* storage unavailable */
  }
  listeners.forEach((l) => l());
}

/** The tab to show: the one in the URL if it is valid, else the teacher's default. */
export function useTab(page: TabPage, asked: string | null): string {
  useSyncExternalStore(
    (cb) => {
      listeners.add(cb);
      return () => listeners.delete(cb);
    },
    () => prefs,
  );
  return asked && (TAB_CHOICES[page] as readonly string[]).includes(asked) ? asked : defaultTab(page);
}

import { getPrefs, updatePrefs, usePrefsStore } from './prefs';

/** Which tab each page type opens on when the link doesn't name one. Kept on the server. */
export const TAB_CHOICES = {
  class: ['topics', 'students'],
  assignment: ['setup', 'paper', 'results'],
  settings: ['security', 'mcp', 'personalization', 'shortcuts', 'accounts', 'language', 'teachers', 'audit', 'migration'],
} as const;
export type TabPage = keyof typeof TAB_CHOICES;

const FALLBACK: Record<TabPage, string> = { class: 'students', assignment: 'setup', settings: 'security' };

function pick(prefs: Record<string, string> | undefined, page: TabPage): string {
  const v = prefs?.[page];
  return v && (TAB_CHOICES[page] as readonly string[]).includes(v) ? v : FALLBACK[page];
}

export const defaultTab = (page: TabPage): string => pick(getPrefs().defaultTabs, page);

export function setDefaultTab(page: TabPage, tab: string) {
  updatePrefs({ defaultTabs: { ...getPrefs().defaultTabs, [page]: tab } });
}

/** The tab to show: the one in the URL if it is valid, else the teacher's default. */
export function useTab(page: TabPage, asked: string | null): string {
  const prefs = usePrefsStore();
  return asked && (TAB_CHOICES[page] as readonly string[]).includes(asked) ? asked : pick(prefs.defaultTabs, page);
}

/** Search key: lowercase, diacritics removed ("Říha" matches "riha"). */
export const fold = (s: string): string => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

export function fmtDuration(sec: number | null | undefined): string {
  if (sec == null) return '—';
  const s = Math.max(0, Math.round(sec));
  const m = Math.floor(s / 60);
  if (m >= 1) return `${m} min`;
  return `${s} s`;
}

export function fmtClock(sec: number): string {
  const s = Math.max(0, Math.round(sec));
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

export function fmtScore(n: number | null | undefined): string {
  if (n == null) return '—';
  return String(Math.round(n * 100) / 100).replace('.', ',');
}

export function fmtBytes(b: number): string {
  if (b < 1024) return `${b} B`;
  const kb = b / 1024;
  if (kb < 1024) return `${Math.round(kb)} kB`;
  return `${(kb / 1024).toFixed(1)} MB`;
}

export function copyText(text: string): Promise<void> {
  if (navigator.clipboard?.writeText) return navigator.clipboard.writeText(text);
  const ta = document.createElement('textarea');
  ta.value = text;
  document.body.appendChild(ta);
  ta.select();
  document.execCommand('copy');
  document.body.removeChild(ta);
  return Promise.resolve();
}

export function fileKind(name: string): string {
  const ext = name.split('.').pop()?.toLowerCase() ?? '';
  if (['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'].includes(ext)) return 'Image';
  if (ext === 'pdf') return 'PDF';
  return 'File';
}

/** Percentage of max (one decimal, comma in Czech via the caller), or null when there is no maximum. */
export function pctOf(score: number, max: number | null | undefined): number | null {
  return max && max > 0 ? Math.round((score / max) * 1000) / 10 : null;
}

/** Grade label for a percentage, or null when grades are off. */
export function gradeOf(grading: { gradesEnabled: boolean; grades: { label: string; min: number }[] } | undefined, pct: number | null): string | null {
  if (!grading?.gradesEnabled || pct == null) return null;
  return [...grading.grades].sort((a, b) => b.min - a.min).find((g) => pct + 1e-9 >= g.min)?.label ?? null;
}

export const fmtPct = (p: number) => `${String(p).replace('.', ',')} %`;

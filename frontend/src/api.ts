// Thin client for the JSON API in src/routes/newadmin.php. Every mutating call carries the
// session's CSRF token; a 401 sends the user back to the login screen.

export class ApiError extends Error {
  status: number;
  field?: string;
  locked?: boolean;
  constructor(message: string, status: number, extra: { field?: string; locked?: boolean } = {}) {
    super(message);
    this.status = status;
    this.field = extra.field;
    this.locked = extra.locked;
  }
}

let csrf = '';
let onUnauthorized: () => void = () => {};

export function setCsrf(token: string) {
  csrf = token;
}
export function getCsrf() {
  return csrf;
}
export function setUnauthorizedHandler(fn: () => void) {
  onUnauthorized = fn;
}

const BASE = '/newadmin/api/';

async function request<T>(method: string, path: string, body?: unknown): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  let payload: BodyInit | undefined;
  if (body instanceof FormData) {
    payload = body;
  } else if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
    payload = JSON.stringify(body);
  }
  if (method !== 'GET') headers['X-CSRF-Token'] = csrf;
  const res = await fetch(BASE + path, { method, headers, body: payload, credentials: 'same-origin' });
  let data: any = null;
  try {
    data = await res.json();
  } catch {
    /* not JSON */
  }
  if (!res.ok) {
    if (res.status === 401 && data?.authRequired) onUnauthorized();
    throw new ApiError(data?.error || `HTTP ${res.status}`, res.status, { field: data?.field, locked: data?.locked });
  }
  return data as T;
}

export const api = {
  get: <T = any>(path: string) => request<T>('GET', path),
  post: <T = any>(path: string, body?: unknown) => request<T>('POST', path, body ?? {}),
  put: <T = any>(path: string, body?: unknown) => request<T>('PUT', path, body ?? {}),
  del: <T = any>(path: string) => request<T>('DELETE', path, {}),
};

export const enc = encodeURIComponent;

// ---- Types shared by the pages --------------------------------------------------------------

export interface Session {
  authenticated: boolean;
  username: string | null;
  csrf: string;
  lang: string;
  languages: { code: string; name: string }[];
  sprUnlocked: boolean;
  recoveryPending: boolean;
  defaultPassword: boolean;
  name?: string | null;
  superuser?: boolean;
  preferences?: import('./prefs').ServerPrefs;
}

export type AssignmentType = 'exam' | 'classwork' | 'homework';

export interface Grading {
  gradesEnabled: boolean;
  grades: { label: string; min: number }[];
  showPercent: boolean;
  latePenaltyPct: number;
}

export interface Schedule {
  enabled: boolean;
  opensAt: number | null;
  closesAt: number | null;
  state: 'open' | 'before' | 'after';
}

export interface AssignmentSummary {
  id: string;
  title: string;
  published: boolean;
  type: AssignmentType;
  dueAt: number | null;
  extraMinutes: number;
  timeLimitMin: number;
  lang: string;
  createdAt: number | null;
  paper: { id: string; title: string; kind: string } | null;
  codes: { variant: string; code: string }[];
  variantCount: number;
  toMark: number;
  working: number;
  marked: number;
  flagged: number;
  total: number;
  rosterClass: string | null;
  schedule: Schedule;
  grading: Grading;
}

export interface PaperSummary {
  id: string;
  title: string;
  kind: 'written' | 'code' | 'essay';
  variants: { key: string; questions: number; points: number }[];
  usedBy: number;
  updatedAt: number | null;
}

export interface RosterOption {
  slug: string;
  title: string;
  students: { id: string; name: string }[];
}

export interface Question {
  id?: string;
  type: string;
  text: string;
  points: number;
  options?: { id?: string; text: string; correct: boolean }[];
  accepted?: string[];
  tolerance?: number;
  pairs?: { id?: string; left: string; right: string }[];
  description?: string;
  language?: string;
  starter?: string;
  chat?: boolean;
  [key: string]: unknown;
}

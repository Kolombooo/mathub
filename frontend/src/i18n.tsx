import { createContext, useCallback, useContext, useMemo, useState, type ReactNode } from 'react';
import { cs } from './cs';

export type Lang = 'en' | 'cs';
const KEY = 'newadmin-lang';

export function initialLang(serverLang: string): Lang {
  try {
    const saved = localStorage.getItem(KEY);
    if (saved === 'en' || saved === 'cs') return saved;
  } catch {
    /* storage unavailable */
  }
  return serverLang === 'en' ? 'en' : 'cs';
}

type Params = Record<string, string | number>;
interface I18nValue {
  lang: Lang;
  setLang: (l: Lang) => void;
  t: (text: string, params?: Params) => string;
  /** Date/time formatting in the UI language. */
  fmtDate: (ts: number | null | undefined, opts?: Intl.DateTimeFormatOptions) => string;
  fmtTime: (ts: number | null | undefined) => string;
  fmtDateTime: (ts: number | null | undefined) => string;
}

const Ctx = createContext<I18nValue>(null as unknown as I18nValue);

export function I18nProvider({ serverLang, children }: { serverLang: string; children: ReactNode }) {
  const [lang, setLangState] = useState<Lang>(initialLang(serverLang));
  const setLang = useCallback((l: Lang) => {
    setLangState(l);
    try {
      localStorage.setItem(KEY, l);
    } catch {
      /* ignore */
    }
    document.documentElement.lang = l;
  }, []);
  const value = useMemo<I18nValue>(() => {
    const locale = lang === 'cs' ? 'cs-CZ' : 'en-GB';
    const t = (text: string, params?: Params) => {
      let out = (lang === 'cs' && cs[text]) || text;
      if (params) for (const [k, v] of Object.entries(params)) out = out.split(`{${k}}`).join(String(v));
      return out;
    };
    return {
      lang,
      setLang,
      t,
      fmtDate: (ts, opts) => (ts ? new Date(ts * 1000).toLocaleDateString(locale, opts ?? { day: 'numeric', month: 'short', year: 'numeric' }) : '—'),
      fmtDateTime: (ts) => (ts ? new Date(ts * 1000).toLocaleString(locale, { day: 'numeric', month: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—'),
      fmtTime: (ts) => (ts ? new Date(ts * 1000).toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' }) : '—'),
    };
  }, [lang, setLang]);
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}

export const useI18n = () => useContext(Ctx);

import { ConfigProvider, App as AntApp, theme as antTheme } from 'antd';
import csCZ from 'antd/locale/cs_CZ';
import enGB from 'antd/locale/en_GB';
import { createContext, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { useI18n } from './i18n';

export type ThemeMode = 'system' | 'light' | 'dark';
const KEY = 'newadmin-theme';

interface ThemeValue {
  mode: ThemeMode;
  setMode: (m: ThemeMode) => void;
  dark: boolean;
}
const Ctx = createContext<ThemeValue>({ mode: 'system', setMode: () => {}, dark: false });

/** Ant Design 4-style tokens: blue #1890ff, 2px radius, Roboto, 14px, #f0f2f5 canvas (as in the Figma file). */
export function ThemeProvider({ children }: { children: ReactNode }) {
  const { lang } = useI18n();
  const [mode, setModeState] = useState<ThemeMode>(() => {
    try {
      const v = localStorage.getItem(KEY);
      if (v === 'light' || v === 'dark' || v === 'system') return v;
    } catch {
      /* ignore */
    }
    return 'system';
  });
  const [systemDark, setSystemDark] = useState(() => window.matchMedia('(prefers-color-scheme: dark)').matches);
  useEffect(() => {
    const mq = window.matchMedia('(prefers-color-scheme: dark)');
    const on = (e: MediaQueryListEvent) => setSystemDark(e.matches);
    mq.addEventListener('change', on);
    return () => mq.removeEventListener('change', on);
  }, []);
  const dark = mode === 'dark' || (mode === 'system' && systemDark);
  useEffect(() => {
    document.documentElement.dataset.theme = dark ? 'dark' : 'light';
    document.body.style.background = dark ? '#000' : '#f0f2f5';
  }, [dark]);
  const setMode = (m: ThemeMode) => {
    setModeState(m);
    try {
      localStorage.setItem(KEY, m);
    } catch {
      /* ignore */
    }
  };
  const value = useMemo(() => ({ mode, setMode, dark }), [mode, dark]);
  return (
    <Ctx.Provider value={value}>
      <ConfigProvider
        locale={lang === 'cs' ? csCZ : enGB}
        theme={{
          cssVar: { key: 'ant' },
          hashed: false,
          algorithm: dark ? antTheme.darkAlgorithm : antTheme.defaultAlgorithm,
          token: {
            colorPrimary: '#1890ff',
            borderRadius: 2,
            fontFamily: "Roboto, -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Helvetica Neue', Arial, sans-serif",
            fontSize: 14,
            colorBgLayout: dark ? '#000' : '#f0f2f5',
            colorSuccess: '#52c41a',
            colorWarning: '#faad14',
            colorError: '#ff4d4f',
          },
          components: {
            Layout: { siderBg: dark ? '#141414' : '#ffffff', headerBg: dark ? '#141414' : '#ffffff' },
            Menu: { itemHeight: 40, itemMarginInline: 0, itemBorderRadius: 0, itemSelectedBg: dark ? '#111b26' : '#e6f7ff' },
            Table: { headerBg: dark ? '#1d1d1d' : '#fafafa' },
          },
        }}
      >
        <AntApp>{children}</AntApp>
      </ConfigProvider>
    </Ctx.Provider>
  );
}

export const useTheme = () => useContext(Ctx);

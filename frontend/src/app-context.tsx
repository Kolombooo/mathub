import { createContext, useCallback, useContext, useEffect, useState, type ReactNode } from 'react';
import { api, setCsrf, setUnauthorizedHandler, type Session } from './api';

interface Nav {
  classes: { slug: string; title: string }[];
  toMark: number;
  accountsEnabled?: boolean;
}
interface AppValue {
  session: Session;
  setSession: (s: Session) => void;
  nav: Nav;
  refreshNav: () => void;
}
const Ctx = createContext<AppValue>(null as unknown as AppValue);

export function AppProvider({ session, setSession, children }: { session: Session; setSession: (s: Session) => void; children: ReactNode }) {
  const [nav, setNav] = useState<Nav>({ classes: [], toMark: 0 });
  const refreshNav = useCallback(() => {
    api.get<Nav>('nav').then(setNav).catch(() => {});
  }, []);
  useEffect(() => {
    setCsrf(session.csrf);
    refreshNav();
  }, [session.csrf, refreshNav]);
  useEffect(() => {
    setUnauthorizedHandler(() => setSession({ ...session, authenticated: false }));
  }, [session, setSession]);
  return <Ctx.Provider value={{ session, setSession, nav, refreshNav }}>{children}</Ctx.Provider>;
}

export const useApp = () => useContext(Ctx);

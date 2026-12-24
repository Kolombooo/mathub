import { useState } from 'react';
import { Navigate, Route, Routes } from 'react-router-dom';
import { setCsrf, type Session } from './api';
import { loadPrefs } from './prefs';
import { AppProvider } from './app-context';
import { Shell } from './components/Shell';
import { Settings, Login, Recover, RecoveryCode, SetPassword } from './pages/auth';
import { Today } from './pages/Today';
import { ClassesPage } from './pages/Classes';
import { ClassPage } from './pages/Class';
import { TopicPage } from './pages/Topic';
import { MaterialEditor } from './pages/MaterialEditor';
import { StudentPage } from './pages/Student';
import { StoragePage } from './pages/Storage';
import { PapersPage } from './pages/Papers';
import { PaperBuilder } from './pages/PaperBuilder';
import { AssignmentsPage } from './pages/Assignments';
import { AssignmentPage } from './pages/Assignment';
import { MarkingPage } from './pages/Marking';
import { AccountsPage } from './pages/Accounts';
import { DialogKeys } from './hotkeys';
import { GlobalSearch } from './components/GlobalSearch';

export function App({ initial }: { initial: Session }) {
  const [session, setSessionState] = useState<Session>(initial);
  // Keep the API client's CSRF token in step with the session (it changes after logout/login).
  const setSession = (s: Session) => {
    setCsrf(s.csrf);
    loadPrefs(s.authenticated ? s.preferences : {});
    setSessionState(s);
  };

  if (!session.authenticated) {
    return (
      <Routes>
        <Route path="/newadmin/recover" element={<Recover onSession={setSession} />} />
        <Route path="*" element={<Login onSession={setSession} />} />
      </Routes>
    );
  }
  return (
    <AppProvider session={session} setSession={setSession}>
      <DialogKeys />
      {session.defaultPassword ? (
        <SetPassword />
      ) : session.recoveryPending ? (
        <RecoveryCode />
      ) : (
        <>
        <GlobalSearch />
        <Routes>
          <Route path="/newadmin/assignments/:assignmentId/marking/:sid" element={<MarkingPage />} />
          <Route element={<Shell />}>
            <Route path="/newadmin" element={<Today />} />
            <Route path="/newadmin/classes" element={<ClassesPage />} />
            <Route path="/newadmin/classes/:classSlug" element={<ClassPage />} />
            <Route path="/newadmin/classes/:classSlug/students/:studentId" element={<StudentPage />} />
            <Route path="/newadmin/classes/:classSlug/topics/:topicSlug" element={<TopicPage />} />
            <Route path="/newadmin/classes/:classSlug/topics/:topicSlug/materials/new" element={<MaterialEditor />} />
            <Route path="/newadmin/classes/:classSlug/topics/:topicSlug/materials/:materialSlug" element={<MaterialEditor />} />
            <Route path="/newadmin/papers" element={<PapersPage />} />
            <Route path="/newadmin/papers/:paperId" element={<PaperBuilder />} />
            <Route path="/newadmin/assignments" element={<AssignmentsPage />} />
            <Route path="/newadmin/assignments/:assignmentId" element={<AssignmentPage />} />
            <Route path="/newadmin/accounts" element={<AccountsPage />} />
            <Route path="/newadmin/storage" element={<StoragePage />} />
            <Route path="/newadmin/settings" element={<Settings />} />
            <Route path="/newadmin/account" element={<Navigate to="/newadmin/settings" replace />} />
            <Route path="*" element={<Navigate to="/newadmin" replace />} />
          </Route>
        </Routes>
        </>
      )}
    </AppProvider>
  );
}

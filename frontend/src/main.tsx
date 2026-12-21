import React from 'react';
import ReactDOM from 'react-dom/client';
import { BrowserRouter } from 'react-router-dom';
import 'antd/dist/reset.css';
import './styles.css';
import { App } from './App';
import { I18nProvider } from './i18n';
import { ThemeProvider } from './theme';
import { api, setCsrf, type Session } from './api';

const root = ReactDOM.createRoot(document.getElementById('root')!);
api
  .get<Session>('session')
  .then((s) => {
    setCsrf(s.csrf);
    root.render(
      <React.StrictMode>
        <I18nProvider serverLang={s.lang}>
          <ThemeProvider>
            <BrowserRouter>
              <App initial={s} />
            </BrowserRouter>
          </ThemeProvider>
        </I18nProvider>
      </React.StrictMode>,
    );
  })
  .catch(() => {
    root.render(<p style={{ padding: 32, fontFamily: 'system-ui' }}>MatHub could not be reached. Reload the page.</p>);
  });

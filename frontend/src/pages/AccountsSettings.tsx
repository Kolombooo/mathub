import { Card, Switch, Typography } from 'antd';
import { api, enc } from '../api';
import { useApp } from '../app-context';
import { useAction, useLoad } from '../hooks';
import { useI18n } from '../i18n';
import type { AccountsData } from './Accounts';

/** Settings → Accounts: turn student accounts on, and choose which classes can only be used when logged in. */
export function AccountsSettings() {
  const { t } = useI18n();
  const run = useAction();
  const { refreshNav } = useApp();
  const { data, reload } = useLoad<AccountsData>('accounts');

  return (
    <Card title={t('Student accounts')} style={{ maxWidth: 720 }}>
      <Typography.Paragraph type="secondary">
        {t('When enabled, students can create an account with an email and password (no email verification; sign-in with other services will come later). You assign each account to a student, and the student then sees their assignments above the code box, and their marked work.')}
      </Typography.Paragraph>
      <div style={{ display: 'flex', alignItems: 'center', gap: 12, marginBottom: 24 }}>
        <Switch
          checked={!!data?.enabled}
          loading={!data}
          onChange={async (enabled) => {
            if ((await run(() => api.put('accounts/settings', { enabled }))).ok) {
              reload();
              refreshNav();
            }
          }}
        />
        <span>{t('Allow student accounts')}</span>
      </div>
      <Typography.Title level={5}>{t('Classes that need a login')}</Typography.Title>
      <Typography.Paragraph type="secondary">
        {t('Assignments of a selected class can only be opened and handed in while logged in as a student of that class.')}
      </Typography.Paragraph>
      {data && data.classes.length === 0 && <Typography.Text type="secondary">{t('No classes yet.')}</Typography.Text>}
      {data?.classes.map((c) => (
        <div key={c.slug} style={{ display: 'flex', alignItems: 'center', gap: 12, padding: '6px 0' }}>
          <Switch
            checked={c.requireLogin}
            disabled={!data.enabled}
            onChange={async (requireLogin) => {
              if ((await run(() => api.put(`accounts/classes/${enc(c.slug)}`, { requireLogin }))).ok) reload();
            }}
          />
          <span>{c.title}</span>
        </div>
      ))}
    </Card>
  );
}

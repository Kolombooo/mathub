import { useEffect, useState } from 'react';
import { Button, Card, Input, Space, Switch, Typography, message } from 'antd';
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
  const [defaultPw, setDefaultPw] = useState('');
  useEffect(() => {
    if (data) setDefaultPw(data.defaultPassword);
  }, [data?.defaultPassword]);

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
      <div style={{ display: 'flex', alignItems: 'center', gap: 12, marginBottom: 8 }}>
        <Switch
          checked={!!data?.registrationOpen}
          loading={!data}
          disabled={!data?.enabled}
          onChange={async (registrationOpen) => {
            if ((await run(() => api.put('accounts/settings', { registrationOpen }))).ok) reload();
          }}
        />
        <span>{t('Students can create their own account')}</span>
      </div>
      <Typography.Paragraph type="secondary" style={{ marginBottom: 24 }}>
        {t('Turn this off once your students have accounts: then only accounts you created or imported can log in, and nobody can sign up.')}
      </Typography.Paragraph>
      <Typography.Title level={5}>{t('Default password')}</Typography.Title>
      <Typography.Paragraph type="secondary">
        {t('Students who sign in with this password must change it before they can continue. Leave empty for no default password.')}
      </Typography.Paragraph>
      <Space.Compact style={{ width: '100%', maxWidth: 360, marginBottom: 24 }}>
        <Input value={defaultPw} maxLength={200} onChange={(e) => setDefaultPw(e.target.value)} autoComplete="off" />
        <Button
          type="primary"
          disabled={!data || defaultPw === data.defaultPassword}
          onClick={async () => {
            if ((await run(() => api.put('accounts/default-password', { password: defaultPw }))).ok) {
              message.success(t('Default password saved.'));
              reload();
            }
          }}
        >
          {t('Save')}
        </Button>
      </Space.Compact>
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

import { Alert, Button, Input, Modal, Popconfirm, Select, Space, Tag, Typography } from 'antd';
import { useEffect, useState } from 'react';
import { api, enc } from '../api';
import { DataTable, type Col } from '../components/DataTable';
import { Page, PageHeader } from '../components/PageHeader';
import { useAction, useLoad } from '../hooks';
import { useI18n } from '../i18n';

export interface AccountRow {
  id: string;
  email: string;
  method: 'password' | 'oauth' | 'both';
  createdAt: number;
  lastLoginAt: number | null;
  link: { class: string; classTitle: string | null; studentId: string; studentName: string | null } | null;
}
export interface AccountsData {
  enabled: boolean;
  classes: { slug: string; title: string; requireLogin: boolean }[];
  accounts: AccountRow[];
  sprUnlocked: boolean;
}

/** Accounts: every student account, live (polled). The teacher assigns each one to a student of a class. */
export function AccountsPage() {
  const { t, fmtDateTime } = useI18n();
  const run = useAction();
  const { data, error, loading, reload } = useLoad<AccountsData>('accounts', { pollMs: 5000 });
  const [linking, setLinking] = useState<AccountRow | null>(null);
  const [resetting, setResetting] = useState<AccountRow | null>(null);

  const methodLabel = (m: AccountRow['method']) => (m === 'oauth' ? t('OAuth') : m === 'both' ? t('Password and OAuth') : t('Password'));
  const cols: Col<AccountRow>[] = [
    { key: 'email', title: t('Email'), kind: 'text', value: (r) => r.email, render: (r) => r.email },
    {
      key: 'student',
      title: t('Student'),
      kind: 'text',
      value: (r) => (r.link ? r.link.studentName ?? t('Linked') : ''),
      render: (r) =>
        r.link ? (
          <span>
            {r.link.studentName ?? t('Linked')}
            <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>{r.link.classTitle ?? ''}</div>
          </span>
        ) : (
          <Tag>{t('Not assigned')}</Tag>
        ),
    },
    { key: 'method', title: t('Sign-in'), kind: 'select', value: (r) => methodLabel(r.method), render: (r) => methodLabel(r.method) },
    { key: 'createdAt', title: t('Created'), kind: 'date', value: (r) => r.createdAt, render: (r) => fmtDateTime(r.createdAt) },
    { key: 'lastLoginAt', title: t('Last login'), kind: 'date', value: (r) => r.lastLoginAt, render: (r) => (r.lastLoginAt ? fmtDateTime(r.lastLoginAt) : t('never')) },
    {
      key: 'actions',
      title: '',
      kind: 'none',
      align: 'right',
      fixed: 'right',
      render: (r) => (
        <Space size={12}>
          <a onClick={() => setLinking(r)}>{r.link ? t('Change student') : t('Assign student')}</a>
          <a onClick={() => setResetting(r)}>{t('Set password')}</a>
          <Popconfirm
            title={t('Delete this account?')}
            description={t('The student can sign up again. Their submissions are kept.')}
            okText={t('Delete')}
            okButtonProps={{ danger: true }}
            cancelText={t('Cancel')}
            onConfirm={async () => {
              if ((await run(() => api.del(`accounts/${enc(r.id)}`))).ok) reload();
            }}
          >
            <a style={{ color: 'var(--ant-color-error)' }}>{t('Delete')}</a>
          </Popconfirm>
        </Space>
      ),
    },
  ];

  return (
    <>
      <PageHeader title={t('Accounts')} subtitle={t('Student accounts. Assign each account to a student so it sees that student’s assignments and marks.')} />
      <Page>
        {error && <Alert type="error" showIcon message={error.message} style={{ marginBottom: 16 }} />}
        {data && !data.enabled && <Alert type="info" showIcon style={{ marginBottom: 16 }} message={t('Accounts are switched off. Enable them in Settings → Accounts.')} />}
        {data && !data.sprUnlocked && <Alert type="warning" showIcon style={{ marginBottom: 16 }} message={t('Student records are locked, so student names are hidden and accounts cannot be assigned. Log out and log in again to unlock them.')} />}
        <DataTable<AccountRow>
          rows={data?.accounts ?? []}
          rowKey={(r) => r.id}
          columns={cols}
          loading={loading && !data}
          searchPlaceholder={t('Search accounts')}
          countLabel={(n) => t('{n} accounts', { n })}
          views={[
            { value: 'all', label: t('All accounts') },
            { value: 'unassigned', label: t('Not assigned'), apply: (r) => r.filter((a) => !a.link) },
            { value: 'assigned', label: t('Assigned'), apply: (r) => r.filter((a) => !!a.link) },
          ]}
          empty={<p>{t('No accounts yet. Students create one on the home page once accounts are enabled.')}</p>}
        />
      </Page>
      {resetting && <PasswordModal account={resetting} onClose={() => setResetting(null)} />}
      {linking && data && <LinkModal account={linking} data={data} onClose={() => setLinking(null)} onDone={() => { setLinking(null); reload(); }} />}
    </>
  );
}

function LinkModal({ account, data, onClose, onDone }: { account: AccountRow; data: AccountsData; onClose: () => void; onDone: () => void }) {
  const { t } = useI18n();
  const run = useAction();
  const [cls, setCls] = useState<string | undefined>(account.link?.class);
  const [student, setStudent] = useState<string | undefined>(account.link?.studentId);
  const [students, setStudents] = useState<{ id: string; name: string }[]>([]);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    setStudents([]);
    if (!cls) return;
    api.get<{ students: { id: string; name: string }[] }>(`classes/${enc(cls)}/students`).then((d) => setStudents(d.students)).catch(() => {});
  }, [cls]);

  const save = async (unlink: boolean) => {
    setBusy(true);
    const r = await run(() => api.put(`accounts/${enc(account.id)}/link`, unlink ? { class: null } : { class: cls, studentId: student }), unlink ? t('Account unassigned.') : t('Account assigned.'));
    setBusy(false);
    if (r.ok) onDone();
  };

  return (
    <Modal
      open
      title={t('Assign {email} to a student', { email: account.email })}
      onCancel={onClose}
      footer={
        <Space>
          {account.link && <Button danger loading={busy} onClick={() => save(true)}>{t('Unassign')}</Button>}
          <Button onClick={onClose}>{t('Cancel')}</Button>
          <Button type="primary" disabled={!cls || !student} loading={busy} onClick={() => save(false)}>{t('Assign')}</Button>
        </Space>
      }
    >
      <Space direction="vertical" style={{ width: '100%' }}>
        <Typography.Text>{t('Class')}</Typography.Text>
        <Select
          style={{ width: '100%' }}
          value={cls}
          onChange={(v) => { setCls(v); setStudent(undefined); }}
          options={data.classes.map((c) => ({ value: c.slug, label: c.title }))}
          placeholder={t('Choose a class')}
        />
        <Typography.Text>{t('Student')}</Typography.Text>
        <Select
          showSearch
          optionFilterProp="label"
          style={{ width: '100%' }}
          value={student}
          onChange={setStudent}
          disabled={!cls}
          options={students.map((s) => ({ value: s.id, label: s.name }))}
          placeholder={t('Choose a student')}
        />
      </Space>
    </Modal>
  );
}

function PasswordModal({ account, onClose }: { account: AccountRow; onClose: () => void }) {
  const { t } = useI18n();
  const run = useAction();
  const [pw, setPw] = useState('');
  const [busy, setBusy] = useState(false);
  const save = async () => {
    setBusy(true);
    const r = await run(() => api.put(`accounts/${enc(account.id)}/password`, { password: pw }), t('Password changed.'));
    setBusy(false);
    if (r.ok) onClose();
  };
  return (
    <Modal open title={t('Set a new password for {email}', { email: account.email })} okText={t('Change password')} cancelText={t('Cancel')} okButtonProps={{ disabled: pw.length < 8, loading: busy }} onOk={save} onCancel={onClose}>
      <Input.Password autoFocus autoComplete="new-password" value={pw} onChange={(e) => setPw(e.target.value)} onPressEnter={() => pw.length >= 8 && save()} placeholder={t('At least 8 characters')} maxLength={200} />
      <Typography.Paragraph type="secondary" style={{ marginTop: 8, marginBottom: 0 }}>{t('Tell the student the new password yourself.')}</Typography.Paragraph>
    </Modal>
  );
}

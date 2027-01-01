import { Alert, Button, Input, Modal, message, Popconfirm, Select, Space, Tag, Tooltip, Typography } from 'antd';
import { DeleteOutlined, KeyOutlined, UserSwitchOutlined } from '@ant-design/icons';
import { useEffect, useState } from 'react';
import { api, enc } from '../api';
import { DataTable, type Col } from '../components/DataTable';
import { Page, PageHeader } from '../components/PageHeader';
import { useAction, useLoad } from '../hooks';
import { useI18n } from '../i18n';
import { Hint, Keys } from '../hotkeys';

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
  registrationOpen: boolean;
  classes: { slug: string; title: string; requireLogin: boolean }[];
  accounts: AccountRow[];
  defaultPassword: string;
  sprUnlocked: boolean;
}

/** Accounts: every student account, live (polled). The teacher assigns each one to a student of a class. */
export function AccountsPage() {
  const { t, fmtDateTime } = useI18n();
  const run = useAction();
  const { data, error, loading, reload } = useLoad<AccountsData>('accounts', { pollMs: 5000 });
  const [linking, setLinking] = useState<AccountRow | null>(null);
  const [resetting, setResetting] = useState<AccountRow | null>(null);
  const [creating, setCreating] = useState(false);
  const [selected, setSelected] = useState<string[]>([]);
  const [auto, setAuto] = useState<{ located: number; notFound: number } | null>(null);

  const previewAuto = async () => {
    const r = await run<{ located: number; notFound: number }>(() => api.post('accounts/auto-assign', { ids: selected }));
    if (!r.ok || !r.data) return;
    if (r.data.located === 0) message.warning(t('Auto-assigned {a}, could not locate {n}.', { a: 0, n: r.data.notFound }));
    else setAuto(r.data);
  };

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
        <Space size={4}>
          <Tooltip title={r.link ? t('Change student') : t('Assign student')}>
            <Button type="text" size="small" icon={<UserSwitchOutlined />} aria-label={r.link ? t('Change student') : t('Assign student')} onClick={() => setLinking(r)} />
          </Tooltip>
          <Tooltip title={t('Set password')}>
            <Button type="text" size="small" icon={<KeyOutlined />} aria-label={t('Set password')} onClick={() => setResetting(r)} />
          </Tooltip>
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
            <Tooltip title={t('Delete')}>
              <Button type="text" size="small" danger icon={<DeleteOutlined />} aria-label={t('Delete')} />
            </Tooltip>
          </Popconfirm>
        </Space>
      ),
    },
  ];

  return (
    <>
      <Keys map={{ new: () => setCreating(true) }} />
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
          rowSelection={{ selected, onChange: setSelected }}
          extraToolbar={
            <Space>
              {selected.length > 0 && <Button onClick={previewAuto}>{t('Auto-assign')} ({selected.length})</Button>}
              <Hint action="new"><Button type="primary" onClick={() => setCreating(true)}>{t('Create accounts')}</Button></Hint>
            </Space>
          }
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
      <Modal
        open={!!auto}
        title={t('Auto-assign to students')}
        okText={t('Assign')}
        cancelText={t('Cancel')}
        onCancel={() => setAuto(null)}
        onOk={async () => {
          const r = await run<{ assigned: number; notFound: number }>(() => api.post('accounts/auto-assign', { ids: selected, confirm: true }));
          setAuto(null);
          if (r.ok && r.data) {
            const msg = t('Auto-assigned {a}, could not locate {n}.', { a: r.data.assigned, n: r.data.notFound });
            if (r.data.notFound > 0) message.warning(msg); else message.success(msg);
            setSelected([]);
            reload();
          }
        }}
      >
        {auto && <Typography.Text type="secondary">{t('Found {a} students by the name in the email address, {n} could not be located.', { a: auto.located, n: auto.notFound })}</Typography.Text>}
      </Modal>
      {creating && <CreateModal onClose={() => setCreating(false)} onDone={() => { setCreating(false); reload(); }} />}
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

function CreateModal({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const { t } = useI18n();
  const run = useAction();
  const [csv, setCsv] = useState('');
  const [busy, setBusy] = useState(false);
  const [errors, setErrors] = useState<{ line: number; email: string; error: string }[]>([]);
  const save = async () => {
    setBusy(true);
    const r = await run<{ created: number; linked: number; errors: { line: number; email: string; error: string }[] }>(() => api.post('accounts/import', { csv }));
    setBusy(false);
    if (!r.ok || !r.data) return;
    message.success(t('Created {n} accounts, assigned {a}.', { n: r.data.created, a: r.data.linked }));
    if (r.data.errors.length === 0) return onDone();
    setErrors(r.data.errors);
    setCsv('');
  };
  return (
    <Modal open title={t('Create accounts')} okText={t('Create')} cancelText={t('Cancel')} okButtonProps={{ disabled: !csv.trim(), loading: busy }} onOk={save} onCancel={errors.length ? onDone : onClose}>
      <Typography.Paragraph type="secondary">{t('One account per line: email,password,student. The student name is optional and is matched to a student of any class.')}</Typography.Paragraph>
      <Input.TextArea rows={8} value={csv} onChange={(e) => setCsv(e.target.value)} placeholder={'jan.novak@example.com,secret123,Jan Novák'} style={{ fontFamily: 'monospace' }} />
      {errors.length > 0 && (
        <Alert type="warning" showIcon style={{ marginTop: 12 }} message={t('Some lines need attention')} description={errors.map((e) => <div key={e.line}>{t('Line {n}', { n: e.line })}: {e.email} — {e.error}</div>)} />
      )}
    </Modal>
  );
}

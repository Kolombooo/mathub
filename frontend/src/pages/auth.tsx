import { Alert, Button, Card, Checkbox, Form, Input, InputNumber, Menu, Typography, Space, Modal, Popconfirm, Radio, Select, Switch, Table, Tabs, Tag } from 'antd';
import { CopyOutlined } from '@ant-design/icons';
import { useEffect, useState, type ReactNode } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { api, ApiError, setCsrf, type Session } from '../api';
import { useApp } from '../app-context';
import { useI18n, type Lang } from '../i18n';
import { useTheme, type ThemeMode } from '../theme';
import { useAction, useLoad } from '../hooks';
import { PageHeader, Page } from '../components/PageHeader';
import { copyText } from '../util';
import { AccountsSettings } from './AccountsSettings';
import { LanguageSettings } from './LanguageSettings';
import { TeachersSettings } from './TeachersSettings';
import { AuditSettings } from './AuditSettings';
import { MigrationSettings } from './MigrationSettings';
import { ACTIONS, comboFromEvent, comboOf, Hint, Keycaps, Keys, setPrefs, usePrefs } from '../hotkeys';
import { TAB_CHOICES, setDefaultTab, useTab, type TabPage } from '../defaultTabs';

function Centered({ children, width = 360 }: { children: ReactNode; width?: number }) {
  return (
    <div style={{ minHeight: '100vh', display: 'flex', flexDirection: 'column', alignItems: 'center', paddingTop: 96, paddingInline: 16 }}>
      <Typography.Title level={3} style={{ fontWeight: 500, marginBottom: 24 }}>
        MatHub
      </Typography.Title>
      <Card style={{ width: '100%', maxWidth: width }} styles={{ body: { padding: 24 } }}>
        {children}
      </Card>
    </div>
  );
}

export function Login({ onSession }: { onSession: (s: Session) => void }) {
  const { t } = useI18n();
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const navigate = useNavigate();
  return (
    <Centered>
      <Typography.Title level={5} style={{ marginTop: 0 }}>
        {t('Log in')}
      </Typography.Title>
      <Alert type="info" showIcon message={t("First time here? Use the default login from your installation guide. You'll set your own password next.")} style={{ marginBottom: 16 }} />
      {error && <Alert type="error" showIcon message={error} style={{ marginBottom: 16 }} />}
      <Form
        layout="vertical"
        initialValues={{ username: 'teacher' }}
        onFinish={async (v) => {
          setBusy(true);
          setError(null);
          try {
            const s = await api.post<Session>('login', v);
            setCsrf(s.csrf);
            onSession(s);
          } catch (e) {
            setError((e as ApiError).message);
          } finally {
            setBusy(false);
          }
        }}
      >
        <Form.Item name="username" label={t('Username')} rules={[{ required: true }]}>
          <Input autoComplete="username" />
        </Form.Item>
        <Form.Item name="password" label={t('Password')} rules={[{ required: true }]}>
          <Input.Password autoComplete="current-password" autoFocus />
        </Form.Item>
        <Button type="primary" htmlType="submit" block loading={busy}>
          {t('Log in')}
        </Button>
      </Form>
      <div style={{ textAlign: 'center', marginTop: 16 }}>
        <a onClick={() => navigate('/newadmin/recover')}>{t('Forgot password?')}</a>
      </div>
    </Centered>
  );
}

/** First run: the account still has the documented default password. */
export function SetPassword() {
  const { t } = useI18n();
  const { setSession } = useApp();
  const run = useAction();
  const [form] = Form.useForm();
  return (
    <Centered>
      <Typography.Title level={5} style={{ marginTop: 0 }}>
        {t('Set your password')}
      </Typography.Title>
      <Typography.Paragraph type="secondary">{t('You are still using the default password. Choose your own before you continue.')}</Typography.Paragraph>
      <Form
        form={form}
        layout="vertical"
        onFinish={async (v) => {
          const r = await run(() => api.post<Session>('account/password', { currentPassword: 'changeme', newPassword: v.newPassword }));
          if (r.ok) setSession(r.data);
          else if (r.error.field) form.setFields([{ name: r.error.field, errors: [r.error.message] }]);
        }}
      >
        <Form.Item name="newPassword" label={t('New password')} extra={t('At least 8 characters.')} rules={[{ required: true, min: 8, message: t('New password must be at least 8 characters.') }]}>
          <Input.Password autoComplete="new-password" autoFocus />
        </Form.Item>
        <Form.Item
          name="again"
          label={t('Repeat new password')}
          dependencies={['newPassword']}
          rules={[
            { required: true },
            ({ getFieldValue }) => ({ validator: (_, v) => (!v || getFieldValue('newPassword') === v ? Promise.resolve() : Promise.reject(new Error(t('The passwords do not match.')))) }),
          ]}
        >
          <Input.Password autoComplete="new-password" />
        </Form.Item>
        <Button type="primary" htmlType="submit" block>
          {t('Save password')}
        </Button>
      </Form>
    </Centered>
  );
}

/** One-time recovery code (shown after first login, after recovery and after regenerating it). */
export function RecoveryCode() {
  const { t } = useI18n();
  const { setSession } = useApp();
  const run = useAction();
  const [code, setCode] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  useEffect(() => {
    api.get<{ code: string | null }>('recovery-code/current').then((r) => setCode(r.code));
  }, []);
  return (
    <Centered width={460}>
      <Typography.Title level={5} style={{ marginTop: 0 }}>
        {t('Your recovery code')}
      </Typography.Title>
      <Typography.Paragraph type="secondary">
        {t('Student records are encrypted. If you forget your password, this code is the only way to get them back. It is shown once — store it somewhere safe, away from this computer.')}
      </Typography.Paragraph>
      <Typography.Paragraph
        copyable={false}
        style={{ fontFamily: 'ui-monospace, Menlo, monospace', fontSize: 18, letterSpacing: 1, padding: 16, background: 'var(--ant-color-fill-quaternary)', textAlign: 'center', wordBreak: 'break-all', userSelect: 'all' }}
      >
        {code ?? '…'}
      </Typography.Paragraph>
      <Space style={{ marginBottom: 16 }}>
        <Button icon={<CopyOutlined />} disabled={!code} onClick={() => code && copyText(code)}>
          {t('Copy')}
        </Button>
        <Button onClick={() => window.print()}>{t('Print')}</Button>
      </Space>
      <div style={{ marginBottom: 16 }}>
        <Checkbox checked={saved} onChange={(e) => setSaved(e.target.checked)}>
          {t("I've stored my recovery code")}
        </Checkbox>
      </div>
      <Button
        type="primary"
        block
        disabled={!saved}
        onClick={async () => {
          const r = await run(() => api.post<Session>('recovery-code/acknowledge'));
          if (r.ok) setSession(r.data);
        }}
      >
        {t('Continue')}
      </Button>
    </Centered>
  );
}

export function Recover({ onSession }: { onSession: (s: Session) => void }) {
  const { t } = useI18n();
  const [form] = Form.useForm();
  const [busy, setBusy] = useState(false);
  return (
    <Centered width={420}>
      <Typography.Title level={5} style={{ marginTop: 0 }}>
        {t('Recover access')}
      </Typography.Title>
      <Typography.Paragraph type="secondary">{t('Enter the recovery code you saved and choose a new password. Your student records stay readable.')}</Typography.Paragraph>
      <Form
        form={form}
        layout="vertical"
        onFinish={async (v) => {
          setBusy(true);
          try {
            const s = await api.post<Session>('recover', { code: v.code, newPassword: v.newPassword });
            setCsrf(s.csrf);
            onSession(s);
          } catch (e) {
            const err = e as ApiError;
            form.setFields([{ name: err.field ?? 'code', errors: [err.message] }]);
          } finally {
            setBusy(false);
          }
        }}
      >
        <Form.Item name="code" label={t('Recovery code')} rules={[{ required: true }]}>
          <Input autoFocus autoComplete="off" />
        </Form.Item>
        <Form.Item name="newPassword" label={t('New password')} extra={t('At least 8 characters.')} rules={[{ required: true, min: 8, message: t('New password must be at least 8 characters.') }]}>
          <Input.Password autoComplete="new-password" />
        </Form.Item>
        <Button type="primary" htmlType="submit" block loading={busy}>
          {t('Recover access')}
        </Button>
      </Form>
      <div style={{ textAlign: 'center', marginTop: 16 }}>
        <Link to="/newadmin">{t('Back to log in')}</Link>
      </div>
    </Centered>
  );
}

const SETTINGS_TABS = TAB_CHOICES.settings;

export function Settings() {
  const { t } = useI18n();
  const { session } = useApp();
  const [params, setParams] = useSearchParams();
  const asked = useTab('settings', params.get('tab'));
  const tab = (asked === 'teachers' || asked === 'audit' || asked === 'migration') && !session.superuser ? 'security' : asked;
  const go = (k: string) => setParams({ tab: k }, { replace: true });
  const pages: Record<string, { label: string; body: ReactNode }> = {
    security: { label: t('Security'), body: <AccountTab /> },
    mcp: { label: t('MCP server'), body: <ClaudeConnections /> },
    personalization: { label: t('Personalization'), body: <PersonalizationTab /> },
    shortcuts: { label: t('Shortcuts'), body: <ShortcutsTab /> },
    accounts: { label: t('Accounts'), body: <AccountsSettings /> },
    language: { label: t('Language'), body: <LanguageSettings /> },
    teachers: { label: t('Teachers'), body: <TeachersSettings /> },
    audit: { label: t('Audit log'), body: <AuditSettings /> },
    migration: { label: t('Migration'), body: <MigrationSettings /> },
  };
  const visible = (k: string) => (k !== 'teachers' && k !== 'audit' && k !== 'migration') || !!session.superuser;
  const item = (k: string) => ({ key: k, label: <Hint action={`tab.${SETTINGS_TABS.indexOf(k as never) + 1}`}><span>{pages[k].label}</span></Hint> });
  return (
    <>
      <PageHeader title={t('Settings')} subtitle={session.name ?? session.username ?? undefined} />
      <Keys map={Object.fromEntries(SETTINGS_TABS.map((k, i) => [`tab.${i + 1}`, () => go(k)]))} />
      <Page>
        <div style={{ display: 'flex', gap: 24, alignItems: 'flex-start', flexWrap: 'wrap' }}>
          <Menu
            mode="inline"
            className="settings-menu"
            selectedKeys={[tab]}
            onClick={(e) => go(e.key)}
            style={{ width: 220, flex: '0 0 auto' }}
            items={[
              { type: 'group', label: t('Account'), children: ['security', 'mcp', 'personalization', 'shortcuts'].map(item) },
              { type: 'group', label: t('System'), children: ['accounts', 'language', 'teachers', 'audit', 'migration'].filter(visible).map(item) },
            ]}
          />
          <div style={{ flex: '1 1 480px', minWidth: 0 }}>{pages[tab].body}</div>
        </div>
      </Page>
    </>
  );
}

/** Settings → Shortcuts: rebind keys and choose which key hints are shown. */
function ShortcutsTab() {
  const { t } = useI18n();
  const prefs = usePrefs();
  const [capturing, setCapturing] = useState<string | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!capturing) return;
    const on = (e: KeyboardEvent) => {
      e.preventDefault();
      e.stopPropagation();
      if (e.key === 'Escape') {
        setCapturing(null);
        setError('');
        return;
      }
      const combo = comboFromEvent(e);
      if (!combo) return;
      const clash = ACTIONS.find((a) => a.id !== capturing && comboOf(a.id) === combo);
      if (clash) {
        setError(t('{key} is already used by "{action}".', { key: combo.toUpperCase(), action: t(clash.label) }));
        return;
      }
      setPrefs({ ...prefs, keys: { ...prefs.keys, [capturing]: combo } });
      setCapturing(null);
      setError('');
    };
    window.addEventListener('keydown', on, true);
    return () => window.removeEventListener('keydown', on, true);
  }, [capturing, prefs, t]);

  const groups = ['Navigation', 'Tabs', 'Page', 'Dialogs'] as const;
  return (
    <Space direction="vertical" size={16} style={{ width: '100%' }}>
      <Card style={{ maxWidth: 640 }}>
        <Space style={{ width: '100%', justifyContent: 'space-between' }}>
          <span>
            <b>{t('Show key hints')}</b>
            <div style={{ color: 'var(--ant-color-text-tertiary)' }}>{t('Key symbols next to buttons, tabs and menu items. The shortcuts keep working when hidden.')}</div>
          </span>
          <Switch checked={prefs.show} onChange={(show) => setPrefs({ ...prefs, show })} />
        </Space>
        <Button style={{ marginTop: 12 }} onClick={() => setPrefs({ show: true, keys: {}, hidden: {} })}>{t('Reset all to defaults')}</Button>
      </Card>
      {error && <Alert type="warning" showIcon message={error} style={{ maxWidth: 640 }} />}
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(min(100%, 560px), 1fr))', gap: 16, alignItems: 'start' }}>
      {groups.map((g) => (
        <Card key={g} title={t(g)} styles={{ body: { padding: 0 } }}>
          <Table
            size="small"
            pagination={false}
            showHeader={false}
            rowKey="id"
            dataSource={ACTIONS.filter((a) => a.group === g)}
            columns={[
              { dataIndex: 'label', render: (_: string, a) => t(a.label) },
              {
                width: 150,
                render: (_: unknown, a) =>
                  capturing === a.id ? <span style={{ color: 'var(--ant-color-primary)' }}>{t('Press a key… (Esc cancels)')}</span> : <Keycaps combo={comboOf(a.id)} />,
              },
              {
                width: 190,
                render: (_: unknown, a) => (
                  <Space size={4}>
                    {!a.fixed && <Button size="small" onClick={() => { setError(''); setCapturing(a.id); }}>{t('Change')}</Button>}
                    {!a.fixed && prefs.keys[a.id] && <Button size="small" type="text" onClick={() => { const { [a.id]: _, ...rest } = prefs.keys; setPrefs({ ...prefs, keys: rest }); }}>{t('Reset')}</Button>}
                  </Space>
                ),
              },
              {
                width: 70,
                render: (_: unknown, a) => <Switch size="small" aria-label={t('Show hint')} checked={!prefs.hidden[a.id]} onChange={(on) => setPrefs({ ...prefs, hidden: { ...prefs.hidden, [a.id]: !on } })} />,
              },
            ]}
          />
        </Card>
      ))}
      </div>
    </Space>
  );
}

function PersonalizationTab() {
  const { t, lang, setLang } = useI18n();
  const { mode, setMode } = useTheme();
  return (
    <Card title={t('Personalization')} style={{ maxWidth: 480 }}>
      <Typography.Paragraph strong style={{ marginBottom: 8 }}>{t('Theme')}</Typography.Paragraph>
      <Radio.Group value={mode} onChange={(e) => setMode(e.target.value as ThemeMode)} optionType="button" buttonStyle="solid">
        <Radio.Button value="system">{t('System')}</Radio.Button>
        <Radio.Button value="light">{t('Light')}</Radio.Button>
        <Radio.Button value="dark">{t('Dark')}</Radio.Button>
      </Radio.Group>
      <Typography.Paragraph type="secondary" style={{ marginTop: 8 }}>{t('System follows your device setting.')}</Typography.Paragraph>
      <Typography.Paragraph strong style={{ marginTop: 24, marginBottom: 8 }}>{t('Language')}</Typography.Paragraph>
      <Radio.Group value={lang} onChange={(e) => setLang(e.target.value as Lang)} optionType="button" buttonStyle="solid">
        <Radio.Button value="cs">Čeština</Radio.Button>
        <Radio.Button value="en">English</Radio.Button>
      </Radio.Group>
      <Typography.Paragraph type="secondary" style={{ marginTop: 8, marginBottom: 0 }}>{t('Saved on the server, so it follows you to any browser.')}</Typography.Paragraph>
      <Typography.Paragraph strong style={{ marginTop: 24, marginBottom: 4 }}>{t('Default tab')}</Typography.Paragraph>
      <Typography.Paragraph type="secondary" style={{ marginBottom: 12 }}>{t('Which tab opens first on each page. Links that name a tab still open that tab.')}</Typography.Paragraph>
      <DefaultTabRow page="class" label={t('Class page')} />
      <DefaultTabRow page="assignment" label={t('Assignment page')} />
      <DefaultTabRow page="settings" label={t('Settings page')} />
    </Card>
  );
}

function DefaultTabRow({ page, label }: { page: TabPage; label: string }) {
  const { t } = useI18n();
  const names: Record<string, string> = {
    topics: t('Topics'), students: t('Students'), setup: t('Setup'), paper: t('Paper'), results: t('Results'),
    security: t('Security'), mcp: t('MCP server'), accounts: t('Accounts'), language: t('Language'), personalization: t('Personalization'), shortcuts: t('Shortcuts'), teachers: t('Teachers'), audit: t('Audit log'), migration: t('Migration'),
  };
  const current = useTab(page, null);
  return (
    <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 12, marginBottom: 8 }}>
      <span>{label}</span>
      <Select style={{ width: 180 }} value={current} onChange={(v) => setDefaultTab(page, v)} options={TAB_CHOICES[page].map((k) => ({ value: k, label: names[k] }))} />
    </div>
  );
}

function AccountTab() {
  const { t } = useI18n();
  const { setSession } = useApp();
  const run = useAction();
  const [form] = Form.useForm();
  const [confirmRegen, setConfirmRegen] = useState(false);
  const { session } = useApp();
  return (
    <>
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(min(100%, 420px), 1fr))', gap: 16, alignItems: 'start' }}>
        <Card title={t('Profile')} >
          <Form
            layout="vertical"
            initialValues={{ username: session.username, name: session.name }}
            onFinish={async (v) => {
              const r = await run(() => api.put<Session>('account/profile', { name: v.name }), t('Changes saved.'));
              if (r.ok) setSession(r.data);
            }}
          >
            <Form.Item name="username" label={t('Username')} extra={t('Username cannot be changed.')}>
              <Input disabled />
            </Form.Item>
            <Form.Item name="name" label={t('Name')} rules={[{ required: true, message: t('Name is required.') }]}>
              <Input />
            </Form.Item>
            <Button type="primary" htmlType="submit">{t('Save')}</Button>
          </Form>
        </Card>
        <Card title={t('Change password')} >
          <Form
            form={form}
            layout="vertical"
            onFinish={async (v) => {
              const r = await run(() => api.post<Session>('account/password', { currentPassword: v.currentPassword, newPassword: v.newPassword }), t('Password changed.'));
              if (r.ok) {
                setSession(r.data);
                form.resetFields();
              } else if (r.error.field) form.setFields([{ name: r.error.field, errors: [r.error.message] }]);
            }}
          >
            <Form.Item name="currentPassword" label={t('Current password')} rules={[{ required: true }]}>
              <Input.Password autoComplete="current-password" />
            </Form.Item>
            <Form.Item name="newPassword" label={t('New password')} extra={t('At least 8 characters.')} rules={[{ required: true, min: 8, message: t('New password must be at least 8 characters.') }]}>
              <Input.Password autoComplete="new-password" />
            </Form.Item>
            <Button type="primary" htmlType="submit">
              {t('Change password')}
            </Button>
          </Form>
        </Card>
        {session.superuser && <Card title={t('Recovery code')} >
          <Typography.Paragraph type="secondary">{t('A new code replaces the old one, which stops working.')}</Typography.Paragraph>
          <Button onClick={() => setConfirmRegen(true)} disabled={!session.sprUnlocked}>
            {t('Create a new recovery code')}
          </Button>
        </Card>}
      </div>
      <Modal
        open={confirmRegen}
        title={t('Create a new recovery code?')}
        okText={t('Create new code')}
        cancelText={t('Cancel')}
        onCancel={() => setConfirmRegen(false)}
        onOk={async () => {
          const r = await run(() => api.post<Session & { code: string }>('recovery-code/regenerate'));
          setConfirmRegen(false);
          if (r.ok) setSession(r.data);
        }}
      >
        {t('The current recovery code will stop working.')}
      </Modal>
    </>
  );
}

interface McpPolicy {
  id: string;
  type: 'bool' | 'int';
  value: boolean | number;
  min?: number;
  max?: number;
  group: string;
  label: string;
  description: string;
}

interface McpActivityRow {
  ts: number;
  name: string | null;
  tool: string;
  submissionId: string | null;
  ok: boolean;
  note?: string;
}

interface McpData {
  policies: McpPolicy[];
  url: string;
  connections: { id: string; type: 'token' | 'oauth'; name: string; createdAt: number; lastUsedAt: number | null }[];
}

function ClaudeConnections() {
  const { t, fmtTime } = useI18n();
  const run = useAction();
  const { data, reload } = useLoad<McpData>('mcp');
  const logOn = !!data?.policies.find((p) => p.id === 'logActivity')?.value;
  const { data: activity } = useLoad<{ enabled: boolean; rows: McpActivityRow[] }>(logOn ? 'mcp/activity' : null, { pollMs: 10000 });
  const [creating, setCreating] = useState(false);
  const [label, setLabel] = useState('');
  const [created, setCreated] = useState<string | null>(null);

  const revoke = async (id: string) => {
    const r = await run(() => api.del(`mcp/connections/${encodeURIComponent(id)}`), t('Access removed.'));
    if (r.ok) reload();
  };
  const create = async () => {
    const r = await run(() => api.post<{ id: string; token: string }>('mcp/tokens', { label }));
    if (r.ok) {
      setCreating(false);
      setLabel('');
      setCreated(r.data.token);
      reload();
    }
  };

  const setPolicy = async (id: string, value: boolean | number) => {
    const r = await run(() => api.put('mcp/policies', { policies: { [id]: value } }), t('Saved.'));
    if (r.ok) reload();
  };
  // Policies are grouped by the group named in McpPolicies::DEFINITIONS; new ones appear here without UI changes.
  const groups = (data?.policies ?? []).reduce<Record<string, McpPolicy[]>>((acc, p) => ((acc[p.group] ??= []).push(p), acc), {});

  return (
    <>
      <Card title={t('MCP Policies')} style={{ maxWidth: 720, marginBottom: 16 }} loading={!data}>
        <Typography.Paragraph type="secondary">{t('Choose what Claude is allowed to do through the MCP server. Everything it suggests stays a draft until you save it.')}</Typography.Paragraph>
        {Object.entries(groups).map(([group, items]) => (
          <div key={group} style={{ marginBottom: 8 }}>
            <Typography.Text strong>{t(group)}</Typography.Text>
            {items.map((p) => (
              <div key={p.id} style={{ display: 'flex', gap: 16, alignItems: 'flex-start', justifyContent: 'space-between', padding: '12px 0' }}>
                <div>
                  <div>{t(p.label)}</div>
                  <Typography.Text type="secondary" style={{ fontSize: 12 }}>{t(p.description)}</Typography.Text>
                </div>
                {p.type === 'bool' && <Switch checked={p.value as boolean} onChange={(v) => setPolicy(p.id, v)} aria-label={t(p.label)} />}
                {p.type === 'int' && (
                  <InputNumber
                    key={`${p.id}-${p.value}`}
                    defaultValue={p.value as number}
                    min={p.min}
                    max={p.max}
                    precision={0}
                    style={{ width: 96 }}
                    aria-label={t(p.label)}
                    onBlur={(e) => {
                      const v = Number(e.target.value);
                      if (Number.isInteger(v) && v !== p.value && v >= (p.min ?? 0) && v <= (p.max ?? Infinity)) setPolicy(p.id, v);
                    }}
                    onPressEnter={(e) => (e.target as HTMLInputElement).blur()}
                  />
                )}
              </div>
            ))}
          </div>
        ))}
      </Card>
      {activity?.enabled && (
        <Card title={t('MCP activity')} style={{ maxWidth: 720, marginBottom: 16 }}>
          <Table
            size="small"
            rowKey={(r) => `${r.ts}-${r.tool}-${r.submissionId ?? ''}`}
            pagination={{ pageSize: 10, hideOnSinglePage: true }}
            dataSource={activity.rows}
            locale={{ emptyText: t('Nothing yet.') }}
            scroll={{ x: true }}
            columns={[
              { title: t('When'), dataIndex: 'ts', render: (v: number) => fmtTime(v) },
              { title: t('Connection'), dataIndex: 'name', render: (v: string | null) => v ?? '—' },
              { title: t('Action'), dataIndex: 'tool', render: (v: string) => <code>{v}</code> },
              { title: t('Submission'), dataIndex: 'submissionId', render: (v: string | null) => (v ? <code>{v.slice(0, 8)}</code> : '—') },
              { title: t('Result'), dataIndex: 'ok', render: (v: boolean, r: McpActivityRow) => (v ? <Tag color="green">{t('ok')}</Tag> : <Tag color="red" title={r.note}>{t('refused')}</Tag>) },
            ]}
          />
        </Card>
      )}
      <Card title={t('Claude connections')} style={{ maxWidth: 720 }}>
        <Typography.Paragraph type="secondary">
          {t('Claude can read assignments and anonymous submissions and save draft marks. It cannot record marks or see student records. To connect, add this address as a custom connector in Claude and approve it with your password.')}
        </Typography.Paragraph>
        {data && (
          <Space.Compact style={{ width: '100%', marginBottom: 16 }}>
            <Input readOnly value={data.url} />
            <Button icon={<CopyOutlined />} onClick={() => copyText(data.url)}>{t('Copy')}</Button>
          </Space.Compact>
        )}
        <Table
          size="small"
          rowKey="id"
          pagination={false}
          loading={!data}
          dataSource={data?.connections ?? []}
          locale={{ emptyText: t('Nothing is connected yet.') }}
          scroll={{ x: true }}
          columns={[
            { title: t('Name'), dataIndex: 'name' },
            { title: t('Type'), dataIndex: 'type', render: (v: string) => <Tag>{v === 'oauth' ? t('Connector') : t('Access token')}</Tag> },
            { title: t('Connected'), dataIndex: 'createdAt', render: (v: number) => fmtTime(v) },
            { title: t('Last used'), dataIndex: 'lastUsedAt', render: (v: number | null) => (v ? fmtTime(v) : t('never')) },
            {
              title: '',
              key: 'x',
              align: 'right',
              render: (_: unknown, row: McpData['connections'][number]) => (
                <Popconfirm title={t('Remove this access?')} description={t('Claude will no longer be able to use MatHub with it.')} okText={t('Remove')} okButtonProps={{ danger: true }} cancelText={t('Cancel')} onConfirm={() => revoke(row.id)}>
                  <Button size="small" danger>{t('Remove')}</Button>
                </Popconfirm>
              ),
            },
          ]}
        />
        <Button style={{ marginTop: 16 }} onClick={() => setCreating(true)}>{t('Create access token')}</Button>
        <Typography.Paragraph type="secondary" style={{ marginTop: 8, marginBottom: 0, fontSize: 12 }}>
          {t('A token is for tools such as Claude Code that cannot open the approval page.')}
        </Typography.Paragraph>
      </Card>
      <Modal open={creating} title={t('Create access token')} okText={t('Create')} cancelText={t('Cancel')} onCancel={() => setCreating(false)} onOk={create}>
        <Input value={label} onChange={(e) => setLabel(e.target.value)} placeholder={t('Name, for example Claude Code')} maxLength={80} onPressEnter={create} />
      </Modal>
      <Modal open={created !== null} title={t('Your access token')} footer={<Button type="primary" onClick={() => setCreated(null)}>{t('I have copied it')}</Button>} closable={false} maskClosable={false} onCancel={() => setCreated(null)}>
        <Alert type="warning" showIcon style={{ marginBottom: 12 }} message={t('It is shown only once. Store it somewhere safe.')} />
        <Space.Compact style={{ width: '100%' }}>
          <Input readOnly value={created ?? ''} />
          <Button icon={<CopyOutlined />} onClick={() => created && copyText(created)}>{t('Copy')}</Button>
        </Space.Compact>
      </Modal>
    </>
  );
}

import { Alert, Button, Card, Checkbox, Form, Input, Typography, Space, Modal } from 'antd';
import { CopyOutlined } from '@ant-design/icons';
import { useEffect, useState, type ReactNode } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { api, ApiError, setCsrf, type Session } from '../api';
import { useApp } from '../app-context';
import { useI18n } from '../i18n';
import { useAction } from '../hooks';
import { PageHeader, Page } from '../components/PageHeader';
import { copyText } from '../util';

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

export function Account() {
  const { t } = useI18n();
  const { session, setSession } = useApp();
  const run = useAction();
  const [form] = Form.useForm();
  const [confirmRegen, setConfirmRegen] = useState(false);
  return (
    <>
      <PageHeader title={t('Account')} subtitle={session.username ?? undefined} />
      <Page narrow>
        <Card title={t('Change password')} style={{ maxWidth: 480, marginBottom: 16 }}>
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
        <Card title={t('Recovery code')} style={{ maxWidth: 480 }}>
          <Typography.Paragraph type="secondary">{t('A new code replaces the old one, which stops working.')}</Typography.Paragraph>
          <Button onClick={() => setConfirmRegen(true)} disabled={!session.sprUnlocked}>
            {t('Create a new recovery code')}
          </Button>
        </Card>
      </Page>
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

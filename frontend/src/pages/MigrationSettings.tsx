import { Alert, Button, Card, Input, Radio, Space, Steps, Table, Tag, Typography, Upload } from 'antd';
import { DownloadOutlined, InboxOutlined, ThunderboltOutlined } from '@ant-design/icons';
import { useState } from 'react';
import { api, enc, getCsrf } from '../api';
import { useAction } from '../hooks';
import { useI18n } from '../i18n';
import { fmtBytes } from '../util';

interface Side {
  files: number;
  bytes: number;
  modified: number;
  submissions: number;
}
interface Item {
  key: string;
  kind: string;
  label: string;
  status: 'new' | 'conflict';
  default: 'current' | 'migrated';
  current: Side | null;
  migrated: Side;
  notes: string[];
}
interface Report {
  id: string;
  items: Item[];
  summary: { new: number; identical: number; conflict: number; onlyCurrent: number };
  warnings: string[];
  source: { createdAt: number; host: string; files: number };
}
interface Result {
  imported: number;
  replaced: number;
  kept: number;
  undo: string | null;
  accountsReplaced: boolean;
  codesChanged: number;
  warnings: string[];
}

const randomKey = () => {
  const a = new Uint8Array(18);
  crypto.getRandomValues(a);
  return Array.from(a, (b) => 'abcdefghijkmnpqrstuvwxyz23456789'[b % 32]).join('').replace(/(.{6})(?=.)/g, '$1-');
};

/** Settings → Migration (superuser only): export the whole site into one encrypted file, or import such a file with a report and per-conflict choices. */
export function MigrationSettings() {
  const { t, fmtDateTime } = useI18n();
  const run = useAction();
  const [key, setKey] = useState('');
  const [password, setPassword] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const [impKey, setImpKey] = useState('');
  const [report, setReport] = useState<Report | null>(null);
  const [choices, setChoices] = useState<Record<string, 'current' | 'migrated'>>({});
  const [confirmPw, setConfirmPw] = useState('');
  const [result, setResult] = useState<Result | null>(null);
  const [busy, setBusy] = useState(false);

  const kindLabel: Record<string, string> = {
    class: t('Class'), paper: t('Paper'), assignment: t('Assignment'), accounts: t('Teacher accounts, record keys and student records'),
    studentAccounts: t('Student accounts'), preferences: t('Preferences'), connections: t('Claude connections (tokens and keys)'),
    audit: t('Audit log'), languages: t('Language files'), other: t('Other data'),
  };
  const noteLabel: Record<string, string> = {
    code: t('Its code is used by another assignment here, so the imported one gets a new code.'),
    'records-follow-accounts': t('Its student records are imported only if you take the migrated accounts and keys.'),
  };
  const warnLabel: Record<string, string> = {
    'keys-differ': t('Both sites have their own student-record keys. Student records only open with the keys that belong to them, so take the accounts and keys and the records together, or keep both current.'),
    'records-skipped': t('Student records of the imported classes were not imported, because the migrated keys were not taken.'),
    'records-unreadable': t('Student records of classes that are only on this site cannot be opened with the migrated keys. They are still on disk; the undo copy does not hold them.'),
  };

  const analyze = async () => {
    if (!file) return;
    setBusy(true);
    const form = new FormData();
    form.append('file', file);
    form.append('key', impKey);
    const r = await run<Report>(() => api.post('migration/analyze', form));
    setBusy(false);
    if (r.ok && r.data) {
      setReport(r.data);
      setChoices(Object.fromEntries(r.data.items.filter((i) => i.status === 'conflict').map((i) => [i.key, i.default])));
    }
  };
  const cancel = async () => {
    if (report) await run(() => api.del(`migration/import/${enc(report.id)}`));
    setReport(null);
    setFile(null);
    setConfirmPw('');
  };
  const apply = async () => {
    if (!report) return;
    setBusy(true);
    const r = await run<Result>(() => api.post(`migration/import/${enc(report.id)}`, { choices, password: confirmPw }));
    setBusy(false);
    if (r.ok && r.data) {
      setResult(r.data);
      setReport(null);
      setFile(null);
      setConfirmPw('');
    }
  };

  const conflicts = report?.items.filter((i) => i.status === 'conflict') ?? [];
  const fresh = report?.items.filter((i) => i.status === 'new') ?? [];
  const side = (s: Side | null) => (s ? <span>{t('{n} files', { n: s.files })} · {fmtBytes(s.bytes)}{s.submissions > 0 && <> · {t('{n} attempts', { n: s.submissions })}</>}<br /><Typography.Text type="secondary">{t('changed {when}', { when: fmtDateTime(s.modified) })}</Typography.Text></span> : <Typography.Text type="secondary">—</Typography.Text>);
  const name = (i: Item) => (i.kind === 'class' || i.kind === 'paper' || i.kind === 'assignment' ? i.label : kindLabel[i.kind] ?? i.kind);

  return (
    <Space direction="vertical" size={16} style={{ width: '100%', maxWidth: 1000 }}>
      <Card title={t('Export everything')}>
        <Typography.Paragraph type="secondary">
          {t('One file with every class, paper, assignment and submission, the accounts, the encrypted student records and their keys, and all Claude tokens and keys. It is encrypted with the migration key you choose; without that key the file is useless. Keep both safe and separate.')}
        </Typography.Paragraph>
        <form method="post" action="/newadmin/api/migration/export" onSubmit={() => window.setTimeout(() => setPassword(''), 500)} style={{ margin: 0 }}>
          <input type="hidden" name="csrf_token" value={getCsrf()} />
          <Space direction="vertical" style={{ width: '100%', maxWidth: 480 }}>
            <Space.Compact style={{ width: '100%' }}>
              <Input name="key" value={key} onChange={(e) => setKey(e.target.value)} placeholder={t('Migration key (at least 10 characters)')} autoComplete="off" aria-label={t('Migration key')} />
              <Button onClick={() => setKey(randomKey())}>{t('Generate')}</Button>
            </Space.Compact>
            <Input.Password name="password" value={password} onChange={(e) => setPassword(e.target.value)} placeholder={t('Your password')} autoComplete="current-password" aria-label={t('Your password')} />
            {key.length >= 10 && <Alert type="info" showIcon message={t('Write the migration key down now. It is not stored anywhere, and the file cannot be opened without it.')} />}
            <Button type="primary" icon={<DownloadOutlined />} htmlType="submit" disabled={key.length < 10 || !password}>{t('Download migration file')}</Button>
          </Space>
        </form>
      </Card>

      <Card title={t('Import a migration')}>
        {result ? (
          <Space direction="vertical" style={{ width: '100%' }}>
            <Alert
              type="success"
              showIcon
              message={t('Import finished: {a} new, {b} replaced, {c} kept as they were.', { a: result.imported, b: result.replaced, c: result.kept })}
              description={[
                result.codesChanged > 0 ? t('{n} assignment codes were changed because they clashed.', { n: result.codesChanged }) : '',
                result.undo ? t('What was replaced is saved in data/migrations/{name} on the server for 30 days.', { name: result.undo }) : '',
              ].filter(Boolean).join(' ')}
            />
            {result.warnings.map((w) => <Alert key={w} type="warning" showIcon message={warnLabel[w] ?? w} />)}
            {result.accountsReplaced ? (
              <Alert type="info" showIcon message={t('The accounts were replaced. Sign in again with the migrated password.')} action={<Button size="small" type="primary" onClick={() => window.location.assign('/newadmin')}>{t('Sign in')}</Button>} />
            ) : (
              <Button onClick={() => { setResult(null); window.location.reload(); }}>{t('Done')}</Button>
            )}
          </Space>
        ) : !report ? (
          <Space direction="vertical" style={{ width: '100%', maxWidth: 480 }}>
            <Typography.Paragraph type="secondary" style={{ marginBottom: 0 }}>
              {t('Choose a migration file from another MatHub and enter its migration key. Nothing changes yet: you first get a report of what is new and what clashes.')}
            </Typography.Paragraph>
            <Upload.Dragger
              maxCount={1}
              beforeUpload={(f) => { setFile(f); return false; }}
              onRemove={() => setFile(null)}
              fileList={file ? [{ uid: '1', name: file.name, size: file.size } as never] : []}
            >
              <p className="ant-upload-drag-icon"><InboxOutlined /></p>
              <p>{t('Drop the migration file here or click to choose it')}</p>
            </Upload.Dragger>
            <Input.Password value={impKey} onChange={(e) => setImpKey(e.target.value)} placeholder={t('Migration key')} autoComplete="off" aria-label={t('Migration key')} onPressEnter={() => file && impKey && void analyze()} />
            <Button type="primary" icon={<ThunderboltOutlined />} loading={busy} disabled={!file || !impKey} onClick={() => void analyze()}>{t('Read the file and build the report')}</Button>
          </Space>
        ) : (
          <Space direction="vertical" size={16} style={{ width: '100%' }}>
            <Steps size="small" current={1} items={[{ title: t('File read') }, { title: t('Decide') }, { title: t('Imported') }]} />
            <Typography.Text>
              {t('File made {when}.', { when: fmtDateTime(report.source.createdAt) })}{' '}
              <Tag color="green">{t('{n} new', { n: fresh.length })}</Tag>
              <Tag color="orange">{t('{n} conflicts', { n: conflicts.length })}</Tag>
              <Tag>{t('{n} identical (skipped)', { n: report.summary.identical })}</Tag>
              <Tag>{t('{n} only on this site (untouched)', { n: report.summary.onlyCurrent })}</Tag>
            </Typography.Text>
            {report.warnings.map((w) => <Alert key={w} type="warning" showIcon message={warnLabel[w] ?? w} />)}

            {fresh.length > 0 && (
              <Table
                size="small"
                pagination={fresh.length > 10 ? { pageSize: 10 } : false}
                rowKey="key"
                dataSource={fresh}
                title={() => <strong>{t('New: will be imported')}</strong>}
                columns={[
                  { title: t('Item'), render: (_, i: Item) => <>{name(i)} <Tag>{kindLabel[i.kind]}</Tag>{i.notes.map((n) => <div key={n}><Typography.Text type="secondary">{noteLabel[n] ?? n}</Typography.Text></div>)}</> },
                  { title: t('Migration'), render: (_, i: Item) => side(i.migrated) },
                ]}
              />
            )}

            {conflicts.length > 0 ? (
              <Table
                size="small"
                pagination={conflicts.length > 10 ? { pageSize: 10 } : false}
                rowKey="key"
                dataSource={conflicts}
                title={() => (
                  <Space style={{ width: '100%', justifyContent: 'space-between' }}>
                    <strong>{t('Conflicts: choose which version to keep')}</strong>
                    <Space>
                      <Button size="small" onClick={() => setChoices(Object.fromEntries(conflicts.map((i) => [i.key, 'current'])))}>{t('Keep all current')}</Button>
                      <Button size="small" onClick={() => setChoices(Object.fromEntries(conflicts.map((i) => [i.key, 'migrated'])))}>{t('Take all migrated')}</Button>
                    </Space>
                  </Space>
                )}
                columns={[
                  { title: t('Item'), render: (_, i: Item) => <>{name(i)} <Tag>{kindLabel[i.kind]}</Tag>{i.notes.map((n) => <div key={n}><Typography.Text type="secondary">{noteLabel[n] ?? n}</Typography.Text></div>)}</> },
                  { title: t('Current'), render: (_, i: Item) => side(i.current) },
                  { title: t('Migration'), render: (_, i: Item) => side(i.migrated) },
                  {
                    title: t('Keep'),
                    render: (_, i: Item) => (
                      <Radio.Group optionType="button" size="small" value={choices[i.key]} onChange={(e) => setChoices({ ...choices, [i.key]: e.target.value })}>
                        <Radio.Button value="current">{t('Current')}</Radio.Button>
                        <Radio.Button value="migrated">{t('Migrated')}</Radio.Button>
                      </Radio.Group>
                    ),
                  },
                ]}
              />
            ) : (
              <Alert type="success" showIcon message={t('No conflicts.')} />
            )}

            <Alert type="info" showIcon message={t('Whatever is replaced is first moved to data/migrations/ on the server, so it can be put back by hand.')} />
            <Space wrap>
              <Input.Password value={confirmPw} onChange={(e) => setConfirmPw(e.target.value)} placeholder={t('Your password')} autoComplete="current-password" style={{ width: 240 }} aria-label={t('Your password')} onPressEnter={() => confirmPw && void apply()} />
              <Button type="primary" loading={busy} disabled={!confirmPw || (fresh.length === 0 && conflicts.length === 0)} onClick={() => void apply()}>{t('Import')}</Button>
              <Button onClick={() => void cancel()}>{t('Cancel')}</Button>
            </Space>
          </Space>
        )}
      </Card>
    </Space>
  );
}

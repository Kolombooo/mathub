import { Alert, Card, Tag, Typography } from 'antd';
import dayjs from 'dayjs';
import { DataTable, type Col } from '../components/DataTable';
import { useLoad } from '../hooks';
import { useI18n } from '../i18n';

interface Entry {
  ts: number;
  user: string;
  kind: string;
  verb: string;
  target: string;
  label: string;
  detail: string;
}

const KINDS = ['setting', 'class', 'student', 'assignment', 'paper', 'account'];
const VERBS = ['create', 'update', 'delete'];
const VERB_COLOR: Record<string, string> = { create: 'green', update: 'blue', delete: 'red' };

/** Settings → Audit log (superuser only): who changed what, newest first. Uses the shared DataTable filters. */
export function AuditSettings() {
  const { t } = useI18n();
  const { data, loading, error } = useLoad<{ entries: Entry[]; total: number; users: string[] }>('audit?limit=5000', { pollMs: 10000 });
  const kindLabel: Record<string, string> = {
    setting: t('Setting'), class: t('Class'), student: t('Student'), assignment: t('Assignment'), paper: t('Paper'), account: t('Account'),
  };
  const verbLabel: Record<string, string> = { create: t('Created'), update: t('Changed'), delete: t('Deleted') };

  const cols: Col<Entry>[] = [
    { key: 'ts', title: t('When'), kind: 'date', width: 170, value: (r) => r.ts, render: (r) => dayjs.unix(r.ts).format('L LT') },
    { key: 'user', title: t('Who'), kind: 'select', options: (data?.users ?? []).map((u) => ({ value: u, label: u })), width: 120 },
    { key: 'kind', title: t('Area'), kind: 'select', options: KINDS.map((k) => ({ value: k, label: kindLabel[k] })), value: (r) => r.kind, render: (r) => kindLabel[r.kind] ?? r.kind, width: 130 },
    {
      key: 'verb',
      title: t('Action'),
      kind: 'select',
      options: VERBS.map((v) => ({ value: v, label: verbLabel[v] })),
      render: (r) => <Tag color={VERB_COLOR[r.verb]}>{verbLabel[r.verb] ?? r.verb}</Tag>,
      width: 110,
    },
    { key: 'label', title: t('Target'), kind: 'text', value: (r) => r.label || r.target },
    { key: 'detail', title: t('Details'), kind: 'text' },
  ];

  return (
    <Card title={t('Audit log')} style={{ maxWidth: 1100 }}>
      <Typography.Paragraph type="secondary">
        {t('A record of changes to settings, classes, students, assignments, papers and accounts. Passwords, student names and record text are never stored here.')}
      </Typography.Paragraph>
      {error && <Alert type="error" showIcon message={error.message} style={{ marginBottom: 16 }} />}
      <DataTable<Entry>
        rows={data?.entries ?? []}
        rowKey={(r) => `${r.ts}|${r.user}|${r.kind}|${r.verb}|${r.target}|${r.detail}`}
        columns={cols}
        loading={loading && !data}
        pageSize={50}
        searchPlaceholder={t('Search the audit log')}
        countLabel={(n) => t('{n} entries', { n })}
        views={[
          { value: 'all', label: t('All entries') },
          { value: 'today', label: t('Today'), apply: (r) => r.filter((e) => dayjs.unix(e.ts).isSame(dayjs(), 'day')) },
          { value: 'week', label: t('Last 7 days'), apply: (r) => r.filter((e) => dayjs.unix(e.ts).isAfter(dayjs().subtract(7, 'day'))) },
          { value: 'deleted', label: t('Deletions'), apply: (r) => r.filter((e) => e.verb === 'delete') },
        ]}
        empty={<Typography.Text type="secondary">{t('Nothing logged yet.')}</Typography.Text>}
      />
    </Card>
  );
}

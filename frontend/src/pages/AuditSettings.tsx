import { Card, Input, Select, Space, Table, Tag, Typography } from 'antd';
import { useState } from 'react';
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

const KINDS = ['setting', 'class', 'student', 'assignment', 'paper', 'account'] as const;
const VERB_COLOR: Record<string, string> = { create: 'green', update: 'blue', delete: 'red' };
const PAGE = 50;

/** Settings → Audit log (superuser only): who changed what, newest first. */
export function AuditSettings() {
  const { t } = useI18n();
  const [kind, setKind] = useState('');
  const [user, setUser] = useState('');
  const [q, setQ] = useState('');
  const [page, setPage] = useState(1);
  const qs = new URLSearchParams({ limit: String(PAGE), offset: String((page - 1) * PAGE), kind, user, q });
  const { data, loading } = useLoad<{ entries: Entry[]; total: number; users: string[] }>(`audit?${qs}`, { pollMs: 10000 });
  const kindLabel: Record<string, string> = {
    setting: t('Setting'), class: t('Class'), student: t('Student'), assignment: t('Assignment'), paper: t('Paper'), account: t('Account'),
  };
  const verbLabel: Record<string, string> = { create: t('Created'), update: t('Changed'), delete: t('Deleted') };
  const reset = <T,>(set: (v: T) => void) => (v: T) => { set(v); setPage(1); };

  return (
    <Card title={t('Audit log')} style={{ maxWidth: 960 }}>
      <Typography.Paragraph type="secondary">
        {t('A record of changes to settings, classes, students, assignments, papers and accounts. Passwords, student names and record text are never stored here.')}
      </Typography.Paragraph>
      <Space wrap style={{ marginBottom: 12 }}>
        <Select
          allowClear
          placeholder={t('All areas')}
          style={{ width: 160 }}
          value={kind || undefined}
          onChange={(v) => reset(setKind)(v ?? '')}
          options={KINDS.map((k) => ({ value: k, label: kindLabel[k] }))}
        />
        <Select
          allowClear
          placeholder={t('All teachers')}
          style={{ width: 160 }}
          value={user || undefined}
          onChange={(v) => reset(setUser)(v ?? '')}
          options={(data?.users ?? []).map((u) => ({ value: u, label: u }))}
        />
        <Input.Search allowClear placeholder={t('Search')} style={{ width: 220 }} onSearch={reset(setQ)} />
      </Space>
      <Table<Entry>
        size="small"
        rowKey={(r) => `${r.ts}-${r.kind + r.verb}-${r.target}-${r.detail}`}
        loading={loading && !data}
        dataSource={data?.entries ?? []}
        pagination={{ current: page, pageSize: PAGE, total: data?.total ?? 0, showSizeChanger: false, onChange: setPage, hideOnSinglePage: true }}
        locale={{ emptyText: t('Nothing logged yet.') }}
        columns={[
          { title: t('When'), width: 150, render: (_: unknown, r) => new Date(r.ts * 1000).toLocaleString() },
          { title: t('Who'), dataIndex: 'user', width: 110 },
          {
            title: t('What'),
            width: 190,
            render: (_: unknown, r) => (
              <Space size={4}>
                <Tag color={VERB_COLOR[r.verb]}>{verbLabel[r.verb] ?? r.verb}</Tag>
                {kindLabel[r.kind] ?? r.kind}
              </Space>
            ),
          },
          { title: t('Target'), render: (_: unknown, r) => r.label || r.target },
          { title: t('Details'), dataIndex: 'detail', ellipsis: true },
        ]}
      />
    </Card>
  );
}

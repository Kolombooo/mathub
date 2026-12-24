import { Alert, Button, Card, Col as GridCol, InputNumber, Row, Skeleton, Table, Tooltip } from 'antd';
import { DownloadOutlined } from '@ant-design/icons';
import { api, getCsrf } from '../api';
import { useI18n } from '../i18n';
import { useAction, useLoad } from '../hooks';
import { fmtBytes } from '../util';
import { Page, PageHeader } from '../components/PageHeader';

interface Part {
  name: string;
  size: number;
}
interface Folder {
  total: number;
  categories: Part[];
}
interface BigFile {
  class: string;
  classTitle: string;
  topic: string;
  filename: string;
  size: number;
  url: string;
}
interface StorageData {
  content: Folder;
  data: Folder;
  largest: BigFile[];
  backup: { lastAt: number | null; days: number; due: boolean; ageDays: number | null };
}

const COLORS = ['#1677ff', '#13a8a8', '#faad14', '#eb2f96', '#722ed1', '#52c41a', '#8c8c8c'];

function Distribution({ folder, label }: { folder: Folder; label: string }) {
  const { t } = useI18n();
  const parts = folder.categories.filter((c) => c.size > 0);
  return (
    <Card title={label} style={{ height: '100%' }}>
      <div style={{ fontSize: 28, fontWeight: 600 }}>{fmtBytes(folder.total)}</div>
      {folder.total === 0 ? (
        <div style={{ opacity: 0.6, marginTop: 12 }}>{t('No uploaded files yet.')}</div>
      ) : (
        <>
          <div
            role="img"
            aria-label={t('Distribution')}
            style={{ display: 'flex', height: 18, borderRadius: 4, overflow: 'hidden', margin: '16px 0', background: 'rgba(128,128,128,.15)' }}
          >
            {parts.map((p, i) => (
              <Tooltip key={p.name} title={`${t(p.name)}: ${fmtBytes(p.size)}`}>
                <div style={{ width: `${(p.size / folder.total) * 100}%`, background: COLORS[i % COLORS.length], minWidth: 2 }} />
              </Tooltip>
            ))}
          </div>
          {parts.map((p, i) => (
            <div key={p.name} style={{ display: 'flex', alignItems: 'center', gap: 8, padding: '3px 0' }}>
              <span style={{ width: 10, height: 10, borderRadius: 2, background: COLORS[i % COLORS.length], flex: 'none' }} />
              <span style={{ flex: 1 }}>{t(p.name)}</span>
              <span style={{ opacity: 0.7 }}>{((p.size / folder.total) * 100).toFixed(1).replace('.', ',')} %</span>
              <span style={{ minWidth: 70, textAlign: 'right' }}>{fmtBytes(p.size)}</span>
            </div>
          ))}
        </>
      )}
    </Card>
  );
}

export function StoragePage() {
  const { t, fmtDateTime } = useI18n();
  const run = useAction();
  const { data, error, reload } = useLoad<StorageData>('storage');
  const grand = data ? data.content.total + data.data.total : 0;
  return (
    <>
      <PageHeader title={t('Storage')} subtitle={t('Disk space used by uploaded content and by application data.')} />
      <Page>
        {error && <Alert type="error" message={error.message} showIcon style={{ marginBottom: 16 }} />}
        {!data ? (
          <Skeleton active />
        ) : (
          <>
            <Row gutter={[16, 16]}>
              <GridCol xs={24} md={12}>
                <Distribution folder={data.content} label={t('Content folder')} />
              </GridCol>
              <GridCol xs={24} md={12}>
                <Distribution folder={data.data} label={t('Data folder')} />
              </GridCol>
            </Row>
            <div style={{ margin: '12px 0 16px', opacity: 0.7 }}>
              {t('Total')}: {fmtBytes(grand)}
            </div>
            <Card title={t('Backup')} style={{ marginBottom: 16 }}>
              <p style={{ marginTop: 0 }}>
                {t('Download everything MatHub stores (classes, materials, uploads, papers, assignments, submissions and the encrypted student records) as one ZIP. Keep it private: it contains the account password hash and the wrapped record key. Claude connections are not included.')}
              </p>
              {data.backup.due && <Alert type="warning" showIcon style={{ marginBottom: 12 }} message={data.backup.lastAt ? t('Your last backup is {n} days old.', { n: data.backup.ageDays ?? 0 }) : t('You have not downloaded a backup yet.')} />}
              <p style={{ margin: '0 0 12px', opacity: 0.8 }}>
                {data.backup.lastAt ? t('Last backup downloaded: {when}', { when: fmtDateTime(data.backup.lastAt) }) : t('No backup downloaded yet.')}
              </p>
              <form method="post" action="/newadmin/api/storage/backup" style={{ margin: 0 }} onSubmit={() => window.setTimeout(reload, 1500)}>
                <input type="hidden" name="csrf_token" value={getCsrf()} />
                <Button type="primary" icon={<DownloadOutlined />} htmlType="submit">{t('Download backup')}</Button>
                <span style={{ marginInlineStart: 12, opacity: 0.7 }}>{t('About {size} before compression', { size: fmtBytes(grand) })}</span>
              </form>
              <div style={{ marginTop: 16, display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                <span>{t('Remind me to back up every')}</span>
                <InputNumber
                  min={0}
                  max={3650}
                  style={{ width: 90 }}
                  defaultValue={data.backup.days}
                  onBlur={async (e) => {
                    const days = Math.max(0, Math.min(3650, Math.floor(Number(e.target.value.replace(',', '.')) || 0)));
                    if (days === data.backup.days) return;
                    if ((await run(() => api.put('storage/backup-reminder', { days }), t('Saved.'))).ok) reload();
                  }}
                  aria-label={t('Days between backup reminders')}
                />
                <span>{t('days (0 turns the reminder off)')}</span>
              </div>
            </Card>
            <Card title={t('10 largest uploaded files')}>
              <Table
                size="small"
                pagination={false}
                rowKey={(r) => r.url}
                dataSource={data.largest}
                locale={{ emptyText: t('No uploaded files yet.') }}
                scroll={{ x: true }}
                columns={[
                  { title: t('File'), dataIndex: 'filename', render: (v: string, r: BigFile) => <a href={r.url} target="_blank" rel="noreferrer">{v}</a> },
                  { title: t('Class'), dataIndex: 'classTitle' },
                  { title: t('Topic'), dataIndex: 'topic' },
                  { title: t('Size'), dataIndex: 'size', align: 'right' as const, render: (v: number) => fmtBytes(v) },
                ]}
              />
            </Card>
          </>
        )}
      </Page>
    </>
  );
}

import { Alert, Button, Card, Dropdown, Modal, Upload, Typography } from 'antd';
import { MoreOutlined, PlusOutlined, SettingOutlined, UploadOutlined } from '@ant-design/icons';
import { useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { api, enc, getCsrf } from '../api';
import { useI18n } from '../i18n';
import { useAction, useLoad } from '../hooks';
import { DataTable, type Col } from '../components/DataTable';
import { Page, PageHeader } from '../components/PageHeader';
import { copyText, fileKind, fmtBytes } from '../util';
import { TopicSettingsModal } from './Class';
import { App as AntApp } from 'antd';

interface TopicData {
  class: { slug: string; title: string };
  topic: { slug: string; title: string; lang: string; recordStudents: number | null };
  materials: { slug: string; title: string; changedAt: number | null }[];
  uploads: { filename: string; size: number; url: string }[];
  languages: { code: string; name: string }[];
}

export function TopicPage() {
  const { classSlug = '', topicSlug = '' } = useParams();
  const { t, fmtDate } = useI18n();
  const navigate = useNavigate();
  const run = useAction();
  const { message } = AntApp.useApp();
  const base = `classes/${enc(classSlug)}/topics/${enc(topicSlug)}`;
  const { data, error, loading, reload } = useLoad<TopicData>(base);
  const [settings, setSettings] = useState(false);
  const [removeMaterial, setRemoveMaterial] = useState<{ slug: string; title: string } | null>(null);
  const [removeFile, setRemoveFile] = useState<string | null>(null);
  const [uploading, setUploading] = useState(false);

  if (error?.status === 404) return <Page><Alert type="error" showIcon message={error.message} /></Page>;
  const materials = (data?.materials ?? []).map((m, i) => ({ ...m, order: i + 1 }));
  const editUrl = (slug: string) => `/newadmin/classes/${enc(classSlug)}/topics/${enc(topicSlug)}/materials/${enc(slug)}`;

  const reorder = async (order: string[]) => {
    const r = await run(() => api.post(`${base}/materials/order`, { order }));
    if (r.ok) reload();
  };
  const move = (slug: string, dir: -1 | 1) => {
    const order = materials.map((m) => m.slug);
    const i = order.indexOf(slug);
    const j = i + dir;
    if (j < 0 || j >= order.length) return;
    [order[i], order[j]] = [order[j], order[i]];
    reorder(order);
  };

  const matCols: Col<(typeof materials)[number]>[] = [
    { key: 'order', title: t('Order'), kind: 'number', width: 90 },
    { key: 'title', title: t('Material'), kind: 'text', render: (r) => <Link to={editUrl(r.slug)}>{r.title}</Link> },
    { key: 'changedAt', title: t('Changed'), kind: 'date', value: (r) => r.changedAt ?? 0, render: (r) => fmtDate(r.changedAt) },
    {
      key: 'actions',
      title: t('Actions'),
      kind: 'none',
      fixed: 'right',
      render: (r) => (
        <span style={{ display: 'flex', gap: 12, alignItems: 'center' }}>
          <Link to={editUrl(r.slug)}>{t('Edit')}</Link>
          <a href={`/class/${enc(classSlug)}/${enc(topicSlug)}/${enc(r.slug)}`} target="_blank" rel="noopener">
            {t('View as student')}
          </a>
          <Dropdown
            trigger={['click']}
            menu={{
              items: [
                { key: 'up', label: t('Move up'), disabled: r.order === 1, onClick: () => move(r.slug, -1) },
                { key: 'down', label: t('Move down'), disabled: r.order === materials.length, onClick: () => move(r.slug, 1) },
                { key: 'del', label: t('Delete material…'), danger: true, onClick: () => setRemoveMaterial(r) },
              ],
            }}
          >
            <Button type="text" size="small" icon={<MoreOutlined />} aria-label={t('More')} />
          </Dropdown>
        </span>
      ),
    },
  ];

  const fileCols: Col<TopicData['uploads'][number]>[] = [
    { key: 'filename', title: t('File'), kind: 'text', render: (r) => <a href={r.url} target="_blank" rel="noopener">{r.filename}</a> },
    { key: 'type', title: t('Type'), kind: 'select', value: (r) => t(fileKind(r.filename)) },
    { key: 'size', title: t('Size'), kind: 'number', render: (r) => fmtBytes(r.size) },
    {
      key: 'actions',
      title: t('Actions'),
      kind: 'none',
      fixed: 'right',
      render: (r) => (
        <span style={{ display: 'flex', gap: 12 }}>
          <a onClick={() => copyText(location.origin + r.url).then(() => message.success(t('Link copied.')))}>{t('Copy link')}</a>
          <a href={r.url} target="_blank" rel="noopener">{t('Open')}</a>
          <a style={{ color: '#ff4d4f' }} onClick={() => setRemoveFile(r.filename)}>{t('Delete')}</a>
        </span>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ title: t('Classes'), to: '/newadmin/classes' }, { title: data?.class.title ?? '…', to: `/newadmin/classes/${enc(classSlug)}` }, { title: data?.topic.title ?? '…' }]}
        title={data?.topic.title ?? '…'}
        extra={
          <>
            {data?.topic.recordStudents ? (
              <Link to={`/newadmin/classes/${enc(classSlug)}?tab=students`}>{t('{n} students with records', { n: data.topic.recordStudents })}</Link>
            ) : null}
            <Button icon={<SettingOutlined />} onClick={() => setSettings(true)}>
              {t('Topic settings')}
            </Button>
            <Button type="primary" icon={<PlusOutlined />} onClick={() => navigate(`/newadmin/classes/${enc(classSlug)}/topics/${enc(topicSlug)}/materials/new`)}>
              {t('New material')}
            </Button>
          </>
        }
      />
      <Page>
        <Card title={t('Materials')} styles={{ body: { padding: 0 } }} style={{ marginBottom: 16 }}>
          <DataTable
            rows={materials}
            rowKey={(r) => r.slug}
            columns={matCols}
            loading={loading && !data}
            searchPlaceholder={t('Search materials')}
            countLabel={(n) => t('{n} materials', { n })}
            views={[{ value: 'order', label: t('Student order') }]}
            draggable
            onReorder={reorder}
            empty={
              <div style={{ textAlign: 'center' }}>
                <p>{t('No materials yet.')}</p>
                <Button type="primary" onClick={() => navigate(`/newadmin/classes/${enc(classSlug)}/topics/${enc(topicSlug)}/materials/new`)}>{t('New material')}</Button>
              </div>
            }
          />
        </Card>
        <Card
          title={t('Files')}
          extra={
            <Upload
              multiple
              showUploadList={false}
              accept=".png,.jpg,.jpeg,.gif,.webp,.svg,.pdf"
              customRequest={async ({ file, onSuccess, onError }) => {
                setUploading(true);
                const fd = new FormData();
                fd.append('file', file as Blob);
                try {
                  const res = await fetch(`/newadmin/api/${base}/uploads`, { method: 'POST', body: fd, headers: { 'X-CSRF-Token': getCsrf() }, credentials: 'same-origin' });
                  const body = await res.json();
                  if (!res.ok) throw new Error(body.error);
                  onSuccess?.(body);
                  reload();
                } catch (e) {
                  message.error((e as Error).message);
                  onError?.(e as Error);
                } finally {
                  setUploading(false);
                }
              }}
            >
              <Button icon={<UploadOutlined />} loading={uploading}>
                {t('Upload files')}
              </Button>
            </Upload>
          }
          styles={{ body: { padding: 0 } }}
        >
          <DataTable
            rows={data?.uploads ?? []}
            rowKey={(r) => r.filename}
            columns={fileCols}
            loading={loading && !data}
            searchPlaceholder={t('Search files')}
            countLabel={(n) => t('{n} files', { n })}
            views={[{ value: 'all', label: t('All files') }]}
            empty={<Typography.Text type="secondary">{t('No files yet. Images and PDFs you upload appear here.')}</Typography.Text>}
          />
        </Card>
      </Page>

      <Modal
        open={!!removeMaterial}
        title={t('Delete {name}?', { name: removeMaterial?.title ?? '' })}
        okText={t('Delete material')}
        okButtonProps={{ danger: true }}
        cancelText={t('Cancel')}
        onCancel={() => setRemoveMaterial(null)}
        onOk={async () => {
          if (!removeMaterial) return;
          const r = await run(() => api.del(`${base}/materials/${enc(removeMaterial.slug)}`), t('Material deleted.'));
          setRemoveMaterial(null);
          if (r.ok) reload();
        }}
      >
        {t('Students will no longer see it. This cannot be undone.')}
      </Modal>
      <Modal
        open={!!removeFile}
        title={t('Delete {name}?', { name: removeFile ?? '' })}
        okText={t('Delete file')}
        okButtonProps={{ danger: true }}
        cancelText={t('Cancel')}
        onCancel={() => setRemoveFile(null)}
        onOk={async () => {
          if (!removeFile) return;
          const r = await run(() => api.del(`${base}/uploads/${enc(removeFile)}`), t('File deleted.'));
          setRemoveFile(null);
          if (r.ok) reload();
        }}
      >
        {t('Materials that link to this file will show a broken link.')}
      </Modal>
      <TopicSettingsModal
        classSlug={classSlug}
        topic={settings && data ? { slug: data.topic.slug, title: data.topic.title, lang: data.topic.lang } : null}
        languages={data?.languages ?? []}
        onClose={() => setSettings(false)}
        onSaved={() => {
          setSettings(false);
          reload();
        }}
        onDeleted={() => navigate(`/newadmin/classes/${enc(classSlug)}`)}
      />
    </>
  );
}

import { Button, Form, Input, Modal, Radio, Tag, Alert, Tooltip } from 'antd';
import { CopyOutlined, DeleteOutlined, FolderOpenOutlined, PlusOutlined } from '@ant-design/icons';
import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { api, enc, type PaperSummary } from '../api';
import { useI18n } from '../i18n';
import { useAction, useLoad } from '../hooks';
import { DataTable, type Col } from '../components/DataTable';
import { Page, PageHeader } from '../components/PageHeader';
import { Hint, Keys } from '../hotkeys';

export const KIND_COLOR: Record<string, string> = { written: 'blue', code: 'geekblue', essay: 'gold' };

export function variantLabel(p: PaperSummary): string {
  const keys = p.variants.map((v) => v.key);
  if (keys.length === 1) return '1';
  return keys.length === 2 ? `2 (${keys[0]}, ${keys[1]})` : `${keys.length} (${keys[0]}–${keys[keys.length - 1]})`;
}

export function PapersPage() {
  const { t } = useI18n();
  const navigate = useNavigate();
  const run = useAction();
  const { data, error, loading, reload } = useLoad<{ papers: PaperSummary[] }>('papers');
  const [creating, setCreating] = useState(false);
  const [removing, setRemoving] = useState<PaperSummary | null>(null);
  const [blocked, setBlocked] = useState<PaperSummary | null>(null);
  const [form] = Form.useForm();
  const kindLabel = (k: string) => (k === 'code' ? t('Code') : k === 'essay' ? t('Essay') : t('Written'));

  const dup = async (p: PaperSummary) => {
    const r = await run(() => api.post<{ id: string }>(`papers/${enc(p.id)}/duplicate`, {}), t('Paper duplicated.'));
    if (r.ok) navigate(`/newadmin/papers/${enc(r.data.id)}`);
  };

  const cols: Col<PaperSummary>[] = [
    { key: 'title', title: t('Title'), kind: 'text', render: (r) => <Link to={`/newadmin/papers/${enc(r.id)}`}>{r.title}</Link> },
    { key: 'kind', title: t('Kind'), kind: 'select', value: (r) => kindLabel(r.kind), render: (r) => <Tag color={KIND_COLOR[r.kind]}>{kindLabel(r.kind)}</Tag> },
    { key: 'variants', title: t('Variants'), kind: 'number', value: (r) => r.variants.length, render: (r) => variantLabel(r) },
    {
      key: 'questions',
      title: t('Questions'),
      kind: 'number',
      value: (r) => r.variants[0]?.questions ?? 0,
      render: (r) => {
        const counts = new Set(r.variants.map((v) => v.questions));
        return counts.size === 1 && r.variants.length > 1 ? t('{n} each', { n: r.variants[0].questions }) : r.variants.map((v) => v.questions).join(' / ');
      },
    },
    { key: 'points', title: t('Points'), kind: 'number', value: (r) => r.variants[0]?.points ?? 0, render: (r) => String(r.variants[0]?.points ?? 0).replace('.', ',') },
    {
      key: 'usedBy',
      title: t('Used by'),
      kind: 'number',
      render: (r) => (r.usedBy === 0 ? t('Not used') : r.usedBy === 1 ? t('1 assignment') : t('{n} assignments', { n: r.usedBy })),
    },
    {
      key: 'actions',
      title: t('Actions'),
      kind: 'none',
      fixed: 'right',
      render: (r) => (
        <span style={{ display: 'flex', gap: 4, alignItems: 'center' }}>
          <Tooltip title={t('Open')}>
            <Button type="text" size="small" icon={<FolderOpenOutlined />} aria-label={t('Open')} onClick={() => navigate(`/newadmin/papers/${enc(r.id)}`)} />
          </Tooltip>
          <Tooltip title={t('Duplicate')}>
            <Button type="text" size="small" icon={<CopyOutlined />} aria-label={t('Duplicate')} onClick={() => dup(r)} />
          </Tooltip>
          <Tooltip title={t('Delete paper…')}>
            <Button type="text" size="small" danger icon={<DeleteOutlined />} aria-label={t('Delete paper…')} onClick={() => (r.usedBy > 0 ? setBlocked(r) : setRemoving(r))} />
          </Tooltip>
        </span>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        title={t('Papers')}
        subtitle={t("A paper is what's on the assignment: the questions, essay prompt or code tasks. One paper can be used by many assignments.")}
        extra={<Hint action="new"><Button type="primary" icon={<PlusOutlined />} onClick={() => setCreating(true)}>{t('New paper')}</Button></Hint>}
      />
      <Keys map={{ new: () => setCreating(true) }} />
      <Page>
        {error && <Alert type="error" showIcon message={error.message} style={{ marginBottom: 16 }} />}
        <DataTable<PaperSummary>
          rows={data?.papers ?? []}
          rowKey={(r) => r.id}
          columns={cols}
          loading={loading && !data}
          searchPlaceholder={t('Search papers')}
          countLabel={(n) => t('{n} papers', { n })}
          views={[
            { value: 'all', label: t('All papers') },
            { value: 'unused', label: t('Not used'), apply: (r) => r.filter((p) => p.usedBy === 0) },
          ]}
          footer={t("A paper can't be deleted while an assignment uses it.")}
          empty={
            <div style={{ textAlign: 'center' }}>
              <p>{t('No papers yet. A paper holds the questions of an assignment.')}</p>
              <Button type="primary" onClick={() => setCreating(true)}>{t('New paper')}</Button>
            </div>
          }
        />
      </Page>

      <Modal open={creating} title={t('New paper')} okText={t('Create paper')} cancelText={t('Cancel')} onCancel={() => setCreating(false)} onOk={() => form.submit()} destroyOnClose afterClose={() => form.resetFields()}>
        <Form
          form={form}
          layout="vertical"
          initialValues={{ kind: 'written' }}
          onFinish={async (v) => {
            const r = await run(() => api.post<{ id: string }>('papers', v));
            if (r.ok) {
              setCreating(false);
              navigate(`/newadmin/papers/${enc(r.data.id)}`);
            }
          }}
        >
          <Form.Item name="title" label={t('Title')} rules={[{ required: true, whitespace: true, message: t('Paper title cannot be empty.') }]}>
            <Input autoFocus />
          </Form.Item>
          <Form.Item name="kind" label={t('Kind')} extra={t('The kind cannot be changed later.')}>
            <Radio.Group>
              <Radio.Button value="written">{t('Written')}</Radio.Button>
              <Radio.Button value="code">{t('Code')}</Radio.Button>
              <Radio.Button value="essay">{t('Essay')}</Radio.Button>
            </Radio.Group>
          </Form.Item>
        </Form>
      </Modal>

      <Modal
        open={!!removing}
        title={t('Delete paper {name}?', { name: removing?.title ?? '' })}
        okText={t('Delete paper')}
        okButtonProps={{ danger: true }}
        cancelText={t('Cancel')}
        onCancel={() => setRemoving(null)}
        onOk={async () => {
          if (!removing) return;
          const r = await run(() => api.del(`papers/${enc(removing.id)}`), t('Paper deleted.'));
          setRemoving(null);
          if (r.ok) reload();
        }}
      >
        {t('All its variants and questions are deleted. This cannot be undone.')}
      </Modal>
      <Modal open={!!blocked} title={t("This paper can't be deleted yet")} footer={<Button onClick={() => setBlocked(null)}>{t('Close')}</Button>} onCancel={() => setBlocked(null)}>
        {t('{name} is used by {n} assignment(s). Delete those assignments or switch them to another paper first.', { name: blocked?.title ?? '', n: blocked?.usedBy ?? 0 })}
      </Modal>
    </>
  );
}

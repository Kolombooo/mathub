import { Button, Dropdown, Form, Input, Modal, Select, Alert } from 'antd';
import { MoreOutlined, PlusOutlined } from '@ant-design/icons';
import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { api, enc } from '../api';
import { useApp } from '../app-context';
import { useI18n } from '../i18n';
import { useAction, useLoad } from '../hooks';
import { DataTable, type Col } from '../components/DataTable';
import { Page, PageHeader } from '../components/PageHeader';
import { Hint, Keys } from '../hotkeys';

interface ClassRow {
  slug: string;
  title: string;
  lang: string;
  topics: number;
  materials: number;
  students: number | null;
}

export function ClassesPage() {
  const { t } = useI18n();
  const navigate = useNavigate();
  const run = useAction();
  const { refreshNav } = useApp();
  const { data, error, loading, reloadWithSpinner } = useLoad<{ classes: ClassRow[] }>('classes');
  const [creating, setCreating] = useState(false);
  const [deleting, setDeleting] = useState<ClassRow | null>(null);
  const [form] = Form.useForm();
  const langName = (code: string) => ({ cs: 'Čeština', en: 'English' } as Record<string, string>)[code] ?? code;

  const cols: Col<ClassRow>[] = [
    { key: 'title', title: t('Class'), kind: 'text', render: (r) => <Link to={`/newadmin/classes/${enc(r.slug)}`}>{r.title}</Link> },
    { key: 'topics', title: t('Topics'), kind: 'number' },
    { key: 'materials', title: t('Materials'), kind: 'number' },
    { key: 'students', title: t('Students'), kind: 'number', value: (r) => r.students ?? -1, render: (r) => (r.students == null ? '—' : r.students) },
    { key: 'lang', title: t('Page language'), kind: 'select', value: (r) => langName(r.lang), render: (r) => langName(r.lang) },
    {
      key: 'actions',
      title: t('Actions'),
      kind: 'none',
      fixed: 'right',
      label: t('Actions'),
      render: (r) => (
        <span style={{ display: 'flex', gap: 12, alignItems: 'center' }}>
          <a href={`/class/${enc(r.slug)}`} target="_blank" rel="noopener">
            {t('View as student')}
          </a>
          <Dropdown
            trigger={['click']}
            menu={{
              items: [
                { key: 'open', label: t('Open'), onClick: () => navigate(`/newadmin/classes/${enc(r.slug)}`) },
                { key: 'del', label: t('Delete class…'), danger: true, onClick: () => setDeleting(r) },
              ],
            }}
          >
            <Button type="text" size="small" icon={<MoreOutlined />} aria-label={t('More')} />
          </Dropdown>
        </span>
      ),
    },
  ];

  return (
    <>
      <PageHeader title={t('Classes')} extra={<Hint action="new"><Button type="primary" icon={<PlusOutlined />} onClick={() => setCreating(true)}>{t('New class')}</Button></Hint>} />
      <Keys map={{ new: () => setCreating(true) }} />
      <Page>
        {error && <Alert type="error" showIcon message={error.message} style={{ marginBottom: 16 }} />}
        <DataTable<ClassRow>
          rows={data?.classes ?? []}
          rowKey={(r) => r.slug}
          columns={cols}
          loading={loading && !data}
          searchPlaceholder={t('Search classes')}
          countLabel={(n) => t('{n} classes', { n })}
          empty={
            <div style={{ textAlign: 'center' }}>
              <p>{t('No classes yet. Create your first class to add topics and materials.')}</p>
              <Button type="primary" onClick={() => setCreating(true)}>{t('New class')}</Button>
            </div>
          }
        />
      </Page>
      <Modal
        open={creating}
        title={t('New class')}
        okText={t('Create class')}
        cancelText={t('Cancel')}
        onCancel={() => setCreating(false)}
        onOk={() => form.submit()}
        destroyOnClose
        afterClose={() => form.resetFields()}
      >
        <Form
          form={form}
          layout="vertical"
          onFinish={async (v) => {
            const r = await run(() => api.post<{ slug: string }>('classes', { title: v.title }));
            if (r.ok) {
              setCreating(false);
              refreshNav();
              navigate(`/newadmin/classes/${enc(r.data.slug)}`);
            }
          }}
        >
          <Form.Item name="title" label={t('Class name')} rules={[{ required: true, whitespace: true, message: t('Class name cannot be empty.') }]}>
            <Input autoFocus placeholder="3.B Matematika" />
          </Form.Item>
        </Form>
      </Modal>
      <DeleteClassModal
        target={deleting && { slug: deleting.slug, title: deleting.title }}
        onClose={() => setDeleting(null)}
        onDeleted={() => {
          setDeleting(null);
          refreshNav();
          reloadWithSpinner();
        }}
      />
    </>
  );
}

export function DeleteClassModal({ target, onClose, onDeleted }: { target: { slug: string; title: string } | null; onClose: () => void; onDeleted: () => void }) {
  const { t } = useI18n();
  const run = useAction();
  const [typed, setTyped] = useState('');
  return (
    <Modal
      open={!!target}
      title={t('Delete class {name}?', { name: target?.title ?? '' })}
      okText={t('Delete class')}
      okButtonProps={{ danger: true, disabled: typed.trim() !== target?.title }}
      cancelText={t('Cancel')}
      onCancel={onClose}
      afterClose={() => setTyped('')}
      onOk={async () => {
        if (!target) return;
        const r = await run(() => api.del(`classes/${enc(target.slug)}`), t('Class deleted.'));
        if (r.ok) onDeleted();
      }}
    >
      <p>{t('This permanently deletes the class with all its topics, materials, uploaded files and student records. It cannot be undone.')}</p>
      <p>{t('Type the class name to confirm:')}</p>
      <Input value={typed} onChange={(e) => setTyped(e.target.value)} placeholder={target?.title} />
    </Modal>
  );
}

export function LanguageSelect(props: { value?: string; onChange?: (v: string) => void; languages: { code: string; name: string }[] }) {
  return <Select value={props.value} onChange={props.onChange} options={props.languages.map((l) => ({ value: l.code, label: l.name }))} />;
}

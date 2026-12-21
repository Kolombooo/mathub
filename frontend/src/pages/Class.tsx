import { Alert, App as AntApp, Button, Card, Dropdown, Empty, Form, Input, Modal, Space, Typography } from 'antd';
import { EyeOutlined, LockOutlined, MoreOutlined, PlusOutlined, SettingOutlined, UserAddOutlined } from '@ant-design/icons';
import { useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { api, enc } from '../api';
import { useApp } from '../app-context';
import { useI18n } from '../i18n';
import { useAction, useLoad } from '../hooks';
import { DataTable, type Col } from '../components/DataTable';
import { Page, PageHeader } from '../components/PageHeader';
import { DeleteClassModal, LanguageSelect } from './Classes';

interface TopicRow {
  slug: string;
  title: string;
  lang: string;
  materials: number;
  files: number;
  recordStudents: number | null;
}
interface ClassData {
  slug: string;
  title: string;
  lang: string;
  topics: TopicRow[];
  students: number | null;
  languages: { code: string; name: string }[];
}
interface StudentRow {
  id: string;
  name: string;
  records: number;
  topicsWithRecords: number;
  lastRecordAt: number | null;
  exams: number;
  latest: { score: number; max: number; topic: string | null } | null;
}

const langName = (code: string) => ({ cs: 'Čeština', en: 'English' } as Record<string, string>)[code] ?? code;

export function ClassPage() {
  const { classSlug = '' } = useParams();
  const { t } = useI18n();
  const navigate = useNavigate();
  const run = useAction();
  const { refreshNav, session } = useApp();
  const [params, setParams] = useSearchParams();
  const tab = params.get('tab') === 'students' ? 'students' : 'topics';
  const { data, error, loading, reload } = useLoad<ClassData>(`classes/${enc(classSlug)}`);
  const [newTopic, setNewTopic] = useState(false);
  const [settings, setSettings] = useState(false);
  const [deleteClass, setDeleteClass] = useState(false);
  const [topicTarget, setTopicTarget] = useState<TopicRow | null>(null);
  const [addStudents, setAddStudents] = useState(false);
  const [studentsReload, setStudentsReload] = useState(0);
  const [form] = Form.useForm();
  const [settingsForm] = Form.useForm();

  if (error?.status === 404) return <Page><Alert type="error" showIcon message={error.message} /></Page>;

  const topics = data?.topics ?? [];
  const move = async (slug: string, dir: -1 | 1) => {
    const order = topics.map((x) => x.slug);
    const i = order.indexOf(slug);
    const j = i + dir;
    if (j < 0 || j >= order.length) return;
    [order[i], order[j]] = [order[j], order[i]];
    await reorder(order);
  };
  const reorder = async (order: string[]) => {
    const r = await run(() => api.post(`classes/${enc(classSlug)}/topics/order`, { order }));
    if (r.ok) reload();
  };

  const topicCols: Col<TopicRow & { order: number }>[] = [
    { key: 'order', title: t('Order'), kind: 'number', width: 90 },
    { key: 'title', title: t('Topic'), kind: 'text', render: (r) => <Link to={`/newadmin/classes/${enc(classSlug)}/topics/${enc(r.slug)}`}>{r.title}</Link> },
    { key: 'lang', title: t('Language'), kind: 'select', value: (r) => langName(r.lang), render: (r) => langName(r.lang) },
    { key: 'materials', title: t('Materials'), kind: 'number' },
    { key: 'files', title: t('Files'), kind: 'number' },
    {
      key: 'records',
      title: t('Records'),
      kind: 'number',
      value: (r) => r.recordStudents ?? -1,
      render: (r) =>
        r.recordStudents == null ? '—' : r.recordStudents > 0 ? (
          <a onClick={() => setParams({ tab: 'students' })}>{t('{n} students', { n: r.recordStudents })}</a>
        ) : (
          <Typography.Text type="secondary">{t('None')}</Typography.Text>
        ),
    },
    {
      key: 'menu',
      title: '',
      kind: 'none',
      label: t('Actions'),
      width: 48,
      fixed: 'right',
      render: (r) => (
        <Dropdown
          trigger={['click']}
          menu={{
            items: [
              { key: 'open', label: t('Open'), onClick: () => navigate(`/newadmin/classes/${enc(classSlug)}/topics/${enc(r.slug)}`) },
              { key: 'settings', label: t('Topic settings'), onClick: () => setTopicTarget(r) },
              { key: 'up', label: t('Move up'), disabled: r.order === 1, onClick: () => move(r.slug, -1) },
              { key: 'down', label: t('Move down'), disabled: r.order === topics.length, onClick: () => move(r.slug, 1) },
            ],
          }}
        >
          <Button type="text" size="small" icon={<MoreOutlined />} aria-label={t('More')} />
        </Dropdown>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        crumbs={[{ title: t('Classes'), to: '/newadmin/classes' }, { title: data?.title ?? '…' }]}
        title={data?.title ?? '…'}
        extra={
          <Space wrap>
            <Button icon={<EyeOutlined />} href={`/class/${enc(classSlug)}`} target="_blank">
              {t('View as student')}
            </Button>
            <Button
              icon={<SettingOutlined />}
              onClick={() => {
                settingsForm.setFieldsValue({ title: data?.title, lang: data?.lang });
                setSettings(true);
              }}
            >
              {t('Class settings')}
            </Button>
            {tab === 'topics' ? (
              <Button type="primary" icon={<PlusOutlined />} onClick={() => setNewTopic(true)}>
                {t('New topic')}
              </Button>
            ) : (
              <Button type="primary" icon={<UserAddOutlined />} onClick={() => setAddStudents(true)} disabled={!session.sprUnlocked}>
                {t('Add students')}
              </Button>
            )}
          </Space>
        }
        tabs={[
          { key: 'topics', label: `${t('Topics')} (${topics.length})` },
          { key: 'students', label: `${t('Students')}${data?.students != null ? ` (${data.students})` : ''}` },
        ]}
        activeTab={tab}
        onTab={(k) => setParams(k === 'students' ? { tab: 'students' } : {})}
      />
      <Page>
        {tab === 'topics' ? (
          <DataTable<TopicRow & { order: number }>
            rows={topics.map((x, i) => ({ ...x, order: i + 1 }))}
            rowKey={(r) => r.slug}
            columns={topicCols}
            loading={loading && !data}
            searchPlaceholder={t('Search topics')}
            countLabel={(n) => t('{n} topics', { n })}
            draggable
            onReorder={reorder}
            views={[{ value: 'order', label: t('Student order') }]}
            footer={t('Students see topics in this order. Drag a row to move it, or use Move up and Move down in its menu.')}
            empty={
              <div style={{ textAlign: 'center' }}>
                <p>{t('No topics yet. Topics group the materials students see.')}</p>
                <Button type="primary" onClick={() => setNewTopic(true)}>{t('New topic')}</Button>
              </div>
            }
          />
        ) : (
          <StudentsTab classSlug={classSlug} reloadKey={studentsReload} onAdd={() => setAddStudents(true)} />
        )}
      </Page>

      <Modal
        open={newTopic}
        title={t('New topic')}
        okText={t('Create topic')}
        cancelText={t('Cancel')}
        onCancel={() => setNewTopic(false)}
        onOk={() => form.submit()}
        destroyOnClose
        afterClose={() => form.resetFields()}
      >
        <Form
          form={form}
          layout="vertical"
          onFinish={async (v) => {
            const r = await run(() => api.post<{ slug: string }>(`classes/${enc(classSlug)}/topics`, { title: v.title }));
            if (r.ok) {
              setNewTopic(false);
              navigate(`/newadmin/classes/${enc(classSlug)}/topics/${enc(r.data.slug)}`);
            }
          }}
        >
          <Form.Item name="title" label={t('Topic name')} rules={[{ required: true, whitespace: true, message: t('Topic name cannot be empty.') }]}>
            <Input autoFocus />
          </Form.Item>
        </Form>
      </Modal>

      <Modal
        open={settings}
        title={t('Class settings')}
        okText={t('Save')}
        cancelText={t('Cancel')}
        onCancel={() => setSettings(false)}
        onOk={() => settingsForm.submit()}
        footer={(_, { OkBtn, CancelBtn }) => (
          <div style={{ display: 'flex', justifyContent: 'space-between' }}>
            <Button danger onClick={() => { setSettings(false); setDeleteClass(true); }}>{t('Delete class…')}</Button>
            <Space><CancelBtn /><OkBtn /></Space>
          </div>
        )}
      >
        <Form
          form={settingsForm}
          layout="vertical"
          onFinish={async (v) => {
            const r = await run(() => api.put(`classes/${enc(classSlug)}`, { title: v.title, lang: v.lang }), t('Class settings saved.'));
            if (r.ok) {
              setSettings(false);
              reload();
              refreshNav();
            }
          }}
        >
          <Form.Item name="title" label={t('Class name')} rules={[{ required: true, whitespace: true }]}>
            <Input />
          </Form.Item>
          <Form.Item name="lang" label={t('Page language')} extra={t('The language students see on this class page.')}>
            <LanguageSelect languages={data?.languages ?? []} />
          </Form.Item>
        </Form>
      </Modal>

      <DeleteClassModal
        target={deleteClass && data ? { slug: data.slug, title: data.title } : null}
        onClose={() => setDeleteClass(false)}
        onDeleted={() => {
          refreshNav();
          navigate('/newadmin/classes');
        }}
      />

      <TopicSettingsModal
        classSlug={classSlug}
        topic={topicTarget}
        languages={data?.languages ?? []}
        onClose={() => setTopicTarget(null)}
        onSaved={() => {
          setTopicTarget(null);
          reload();
        }}
        onDeleted={() => {
          setTopicTarget(null);
          reload();
        }}
      />

      <AddStudentsModal
        open={addStudents}
        classSlug={classSlug}
        classTitle={data?.title ?? ''}
        onClose={() => setAddStudents(false)}
        onAdded={() => {
          setAddStudents(false);
          setStudentsReload((n) => n + 1);
          reload();
        }}
      />
    </>
  );
}

export function TopicSettingsModal({
  classSlug,
  topic,
  languages,
  onClose,
  onSaved,
  onDeleted,
}: {
  classSlug: string;
  topic: { slug: string; title: string; lang: string } | null;
  languages: { code: string; name: string }[];
  onClose: () => void;
  onSaved: () => void;
  onDeleted: () => void;
}) {
  const { t } = useI18n();
  const run = useAction();
  const [form] = Form.useForm();
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [typed, setTyped] = useState('');
  return (
    <>
      <Modal
        open={!!topic && !confirmDelete}
        title={t('Topic settings')}
        okText={t('Save')}
        cancelText={t('Cancel')}
        onCancel={onClose}
        onOk={() => form.submit()}
        afterOpenChange={(o) => o && topic && form.setFieldsValue({ title: topic.title, lang: topic.lang })}
        footer={(_, { OkBtn, CancelBtn }) => (
          <div style={{ display: 'flex', justifyContent: 'space-between' }}>
            <Button danger onClick={() => setConfirmDelete(true)}>{t('Delete topic…')}</Button>
            <Space><CancelBtn /><OkBtn /></Space>
          </div>
        )}
      >
        <Form
          form={form}
          layout="vertical"
          onFinish={async (v) => {
            if (!topic) return;
            const r = await run(() => api.put(`classes/${enc(classSlug)}/topics/${enc(topic.slug)}`, { title: v.title, lang: v.lang }), t('Topic settings saved.'));
            if (r.ok) onSaved();
          }}
        >
          <Form.Item name="title" label={t('Topic name')} rules={[{ required: true, whitespace: true }]}>
            <Input />
          </Form.Item>
          <Form.Item name="lang" label={t('Language')} extra={t('The language students see for this topic.')}>
            <LanguageSelect languages={languages} />
          </Form.Item>
        </Form>
      </Modal>
      <Modal
        open={!!topic && confirmDelete}
        title={t('Delete topic {name}?', { name: topic?.title ?? '' })}
        okText={t('Delete topic')}
        okButtonProps={{ danger: true, disabled: typed.trim() !== topic?.title }}
        cancelText={t('Cancel')}
        onCancel={() => setConfirmDelete(false)}
        afterClose={() => setTyped('')}
        onOk={async () => {
          if (!topic) return;
          const r = await run(() => api.del(`classes/${enc(classSlug)}/topics/${enc(topic.slug)}`), t('Topic deleted.'));
          setConfirmDelete(false);
          if (r.ok) onDeleted();
        }}
      >
        <p>{t('This permanently deletes the topic with its materials and files. Student records for it are kept but hidden. It cannot be undone.')}</p>
        <p>{t('Type the topic name to confirm:')}</p>
        <Input value={typed} onChange={(e) => setTyped(e.target.value)} placeholder={topic?.title} />
      </Modal>
    </>
  );
}

function AddStudentsModal({ open, classSlug, classTitle, onClose, onAdded }: { open: boolean; classSlug: string; classTitle: string; onClose: () => void; onAdded: () => void }) {
  const { t } = useI18n();
  const run = useAction();
  const { message } = AntApp.useApp();
  const [form] = Form.useForm();
  const [names, setNames] = useState('');
  const count = names.split(/\r?\n/).filter((l) => l.trim()).length;
  return (
    <Modal
      open={open}
      title={t('Add students to {name}', { name: classTitle })}
      okText={count ? t('Add {n} students', { n: count }) : t('Add students')}
      okButtonProps={{ disabled: count === 0 }}
      cancelText={t('Cancel')}
      onCancel={onClose}
      onOk={() => form.submit()}
      afterClose={() => {
        form.resetFields();
        setNames('');
      }}
    >
      <Form
        form={form}
        layout="vertical"
        onFinish={async () => {
          const r = await run(() => api.post<{ added: number; skipped: number }>(`classes/${enc(classSlug)}/students`, { names }));
          if (r.ok) {
            const { added, skipped } = r.data;
            message.success(added > 0 ? t('{n} students added.', { n: added }) + (skipped ? ' ' + t('{n} skipped (already in the class or repeated).', { n: skipped }) : '') : t('No new students were added.'));
            onAdded();
          }
        }}
      >
        <Form.Item label={t('Names, one per line')} extra={t('Names already in the class are skipped.')}>
          <Input.TextArea rows={8} value={names} onChange={(e) => setNames(e.target.value)} autoFocus />
        </Form.Item>
      </Form>
    </Modal>
  );
}
function StudentsTab({ classSlug, reloadKey, onAdd }: { classSlug: string; reloadKey: number; onAdd: () => void }) {
  const { t, fmtDate } = useI18n();
  const navigate = useNavigate();
  const run = useAction();
  const { session } = useApp();
  const { data, error, loading, reload } = useLoad<{ students: StudentRow[]; topicCount: number }>(session.sprUnlocked ? `classes/${enc(classSlug)}/students?k=${reloadKey}` : null);
  const [renaming, setRenaming] = useState<StudentRow | null>(null);
  const [removing, setRemoving] = useState<StudentRow | null>(null);
  const [form] = Form.useForm();

  if (!session.sprUnlocked || error?.locked) {
    return (
      <Card>
        <Empty image={<LockOutlined style={{ fontSize: 48, color: 'var(--ant-color-text-quaternary)' }} />} description={<><b>{t('Student records are locked')}</b><br />{t('Log out and log in again with your password to unlock them.')}</>} />
      </Card>
    );
  }
  if (error) return <Alert type="error" showIcon message={error.message} />;

  const cols: Col<StudentRow>[] = [
    { key: 'name', title: t('Student'), kind: 'text', render: (r) => <Link to={`/newadmin/classes/${enc(classSlug)}/students/${enc(r.id)}`}>{r.name}</Link> },
    { key: 'records', title: t('Records'), kind: 'number' },
    { key: 'topicsWithRecords', title: t('Topics with records'), kind: 'number', render: (r) => `${r.topicsWithRecords} ${t('of')} ${data?.topicCount ?? 0}` },
    { key: 'lastRecordAt', title: t('Last record'), kind: 'date', value: (r) => r.lastRecordAt ?? 0, render: (r) => fmtDate(r.lastRecordAt) },
    { key: 'exams', title: t('Exams'), kind: 'number' },
    {
      key: 'latest',
      title: t('Latest result'),
      kind: 'text',
      value: (r) => (r.latest ? `${r.latest.score} / ${r.latest.max} ${r.latest.topic ?? ''}` : ''),
      render: (r) => (r.latest ? `${String(r.latest.score).replace('.', ',')} / ${r.latest.max}${r.latest.topic ? ', ' + r.latest.topic : ''}` : '—'),
    },
    {
      key: 'menu',
      title: '',
      kind: 'none',
      label: t('Actions'),
      width: 48,
      fixed: 'right',
      render: (r) => (
        <Dropdown
          trigger={['click']}
          menu={{
            items: [
              { key: 'open', label: t('Open records'), onClick: () => navigate(`/newadmin/classes/${enc(classSlug)}/students/${enc(r.id)}`) },
              { key: 'rename', label: t('Rename'), onClick: () => { form.setFieldsValue({ name: r.name }); setRenaming(r); } },
              { key: 'del', label: t('Delete student…'), danger: true, onClick: () => setRemoving(r) },
            ],
          }}
        >
          <Button type="text" size="small" icon={<MoreOutlined />} aria-label={t('More')} />
        </Dropdown>
      ),
    },
  ];
  const rows = data?.students ?? [];
  return (
    <>
      <DataTable<StudentRow>
        rows={rows}
        rowKey={(r) => r.id}
        columns={cols}
        loading={loading && !data}
        searchPlaceholder={t('Search students')}
        countLabel={(n) => t('{n} students', { n })}
        views={[
          { value: 'all', label: t('All students') },
          { value: 'none', label: t('Without records'), apply: (r) => r.filter((x) => x.records === 0) },
        ]}
        footer={
          <span>
            <LockOutlined /> {t("Encrypted. Only you can read this, and only while you're logged in.")}
          </span>
        }
        empty={
          <div style={{ textAlign: 'center' }}>
            <p>{t('No students yet. Paste a list of names to add them.')}</p>
            <Button type="primary" icon={<UserAddOutlined />} onClick={onAdd}>{t('Add students')}</Button>
          </div>
        }
      />
      <Modal
        open={!!renaming}
        title={t('Rename student')}
        okText={t('Save')}
        cancelText={t('Cancel')}
        onCancel={() => setRenaming(null)}
        onOk={() => form.submit()}
      >
        <Form
          form={form}
          layout="vertical"
          onFinish={async (v) => {
            if (!renaming) return;
            const r = await run(() => api.put(`classes/${enc(classSlug)}/students/${enc(renaming.id)}`, { name: v.name }), t('Student renamed.'));
            if (r.ok) {
              setRenaming(null);
              reload();
            }
          }}
        >
          <Form.Item name="name" label={t('Name')} rules={[{ required: true, whitespace: true }]}>
            <Input autoFocus />
          </Form.Item>
        </Form>
      </Modal>
      <Modal
        open={!!removing}
        title={t('Delete {name}?', { name: removing?.name ?? '' })}
        okText={t('Delete student')}
        okButtonProps={{ danger: true }}
        cancelText={t('Cancel')}
        onCancel={() => setRemoving(null)}
        onOk={async () => {
          if (!removing) return;
          const r = await run(() => api.del(`classes/${enc(classSlug)}/students/${enc(removing.id)}`), t('Student deleted.'));
          setRemoving(null);
          if (r.ok) reload();
        }}
      >
        {t('This also deletes all of their records. It cannot be undone.')}
      </Modal>
    </>
  );
}

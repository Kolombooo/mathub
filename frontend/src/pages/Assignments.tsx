import { Alert, Badge, Button, Checkbox, DatePicker, Dropdown, Form, Input, Modal, Radio, Select, Tag, Typography } from 'antd';
import { MoreOutlined, PlusOutlined } from '@ant-design/icons';
import { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { api, enc, type AssignmentSummary, type AssignmentType, type PaperSummary, type RosterOption } from '../api';
import { useApp } from '../app-context';
import { useI18n } from '../i18n';
import { useAction, useLoad } from '../hooks';
import { DataTable, type Col } from '../components/DataTable';
import { Page, PageHeader } from '../components/PageHeader';
import { variantLabel } from './Papers';
import { Hint, Keys } from '../hotkeys';

export function useTypeLabel() {
  const { t } = useI18n();
  return (type: AssignmentType) => (type === 'classwork' ? t('Classwork') : type === 'homework' ? t('Homework') : t('Exam'));
}

export function StatusDot({ color, children }: { color: string; children: React.ReactNode }) {
  return (
    <span style={{ display: 'inline-flex', alignItems: 'center', gap: 8 }}>
      <span style={{ width: 6, height: 6, borderRadius: '50%', background: color, display: 'inline-block' }} />
      {children}
    </span>
  );
}

export function AssignmentsPage() {
  const { t } = useI18n();
  const navigate = useNavigate();
  const run = useAction();
  const typeLabel = useTypeLabel();
  const { fmtDateTime } = useI18n();
  const { refreshNav } = useApp();
  const { data, error, loading, reload } = useLoad<{ assignments: AssignmentSummary[] }>('assignments', { pollMs: 20000 });
  const [creating, setCreating] = useState(false);
  const [removing, setRemoving] = useState<AssignmentSummary | null>(null);

  const cols: Col<AssignmentSummary>[] = [
    {
      key: 'title',
      title: t('Assignment'),
      kind: 'text',
      value: (r) => r.title,
      render: (r) => (
        <div>
          <Link to={`/newadmin/assignments/${enc(r.id)}`}>{r.title}</Link>
          <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>{r.paper ? t('Paper: {name}', { name: r.paper.title }) : t('No paper yet')}</div>
        </div>
      ),
    },
    {
      key: 'type',
      title: t('Type'),
      kind: 'select',
      value: (r) => typeLabel(r.type),
      render: (r) => (
        <div>
          <Tag>{typeLabel(r.type)}</Tag>
          {r.type === 'homework' && r.dueAt && <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>{t('Due {when}', { when: fmtDateTime(r.dueAt) })}</div>}
        </div>
      ),
    },
    {
      key: 'state',
      title: t('State'),
      kind: 'select',
      value: (r) => (r.published ? t('Published') : t('Draft')),
      render: (r) => <StatusDot color={r.published ? '#52c41a' : '#bfbfbf'}>{r.published ? t('Published') : t('Draft')}</StatusDot>,
    },
    {
      key: 'codes',
      title: t('Codes'),
      kind: 'text',
      value: (r) => r.codes.map((c) => c.code).join(' '),
      render: (r) =>
        r.codes.length === 0 ? (
          <div>
            {t('None yet')}
            <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>{t('Codes appear with a paper')}</div>
          </div>
        ) : (
          <div>
            <span style={{ fontFamily: 'ui-monospace, Menlo, monospace' }}>{r.codes[0].code}</span>
            <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>{r.codes.length === 1 ? t('1 variant') : t('+ {n} more variants', { n: r.codes.length - 1 })}</div>
          </div>
        ),
    },
    { key: 'toMark', title: t('To mark'), kind: 'number', render: (r) => <span style={{ color: r.toMark ? '#ff4d4f' : 'var(--ant-color-text-quaternary)' }}>{r.toMark}</span> },
    { key: 'working', title: t('Working'), kind: 'number', render: (r) => (r.working ? <StatusDot color="#1890ff">{r.working}</StatusDot> : <span style={{ color: 'var(--ant-color-text-quaternary)' }}>0</span>) },
    { key: 'total', title: t('Submissions'), kind: 'number', render: (r) => r.total },
    {
      key: 'actions',
      title: t('Actions'),
      kind: 'none',
      fixed: 'right',
      render: (r) => (
        <span style={{ display: 'flex', gap: 12, alignItems: 'center' }}>
          {r.published || r.total > 0 ? (
            <Link to={`/newadmin/assignments/${enc(r.id)}?tab=results`}>{t('Results')}</Link>
          ) : r.paper ? (
            <Link to={`/newadmin/assignments/${enc(r.id)}`}>{t('Set up')}</Link>
          ) : (
            <Link to={`/newadmin/assignments/${enc(r.id)}?tab=paper`}>{t('Choose paper')}</Link>
          )}
          <Dropdown
            trigger={['click']}
            menu={{
              items: [
                { key: 'setup', label: t('Set up'), onClick: () => navigate(`/newadmin/assignments/${enc(r.id)}`) },
                ...(r.published
                  ? [{
                      key: 'unpublish',
                      label: t('Unpublish'),
                      onClick: async () => {
                        const res = await run(() => api.post(`assignments/${enc(r.id)}/publish`, { published: false }), t('Assignment unpublished.'));
                        if (res.ok) {
                          reload();
                          refreshNav();
                        }
                      },
                    }]
                  : []),
                { key: 'del', label: t('Delete assignment…'), danger: true, onClick: () => setRemoving(r) },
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
      <PageHeader
        title={t('Assignments')}
        subtitle={t('An assignment is one sitting: a paper, its codes, who takes it and the results.')}
        extra={<Hint action="new"><Button type="primary" icon={<PlusOutlined />} onClick={() => setCreating(true)}>{t('New assignment')}</Button></Hint>}
      />
      <Keys map={{ new: () => setCreating(true) }} />
      <Page>
        {error && <Alert type="error" showIcon message={error.message} style={{ marginBottom: 16 }} />}
        <DataTable<AssignmentSummary>
          rows={data?.assignments ?? []}
          rowKey={(r) => r.id}
          columns={cols}
          loading={loading && !data}
          searchPlaceholder={t('Search assignments')}
          countLabel={(n) => t('{n} assignments', { n })}
          views={[
            { value: 'all', label: t('All assignments') },
            { value: 'mark', label: t('To mark first'), apply: (r) => [...r].sort((a, b) => b.toMark - a.toMark) },
            { value: 'drafts', label: t('Drafts'), apply: (r) => r.filter((e) => !e.published) },
            { value: 'published', label: t('Published'), apply: (r) => r.filter((e) => e.published) },
            { value: 'exam', label: t('Exams'), apply: (r) => r.filter((e) => e.type === 'exam') },
            { value: 'classwork', label: t('Classwork'), apply: (r) => r.filter((e) => e.type === 'classwork') },
            { value: 'homework', label: t('Homework'), apply: (r) => r.filter((e) => e.type === 'homework') },
          ]}
          empty={
            <div style={{ textAlign: 'center' }}>
              <p>{t('No assignments yet. Create an assignment, pick a paper, publish it, and hand out the code.')}</p>
              <Button type="primary" onClick={() => setCreating(true)}>{t('New assignment')}</Button>
            </div>
          }
        />
      </Page>
      <NewAssignmentModal open={creating} onClose={() => setCreating(false)} onCreated={(id) => navigate(`/newadmin/assignments/${enc(id)}?tab=setup`)} />
      <Modal
        open={!!removing}
        title={t('Delete assignment {name}?', { name: removing?.title ?? '' })}
        okText={t('Delete assignment')}
        okButtonProps={{ danger: true }}
        cancelText={t('Cancel')}
        onCancel={() => setRemoving(null)}
        onOk={async () => {
          if (!removing) return;
          const r = await run(() => api.del(`assignments/${enc(removing.id)}`), t('Assignment deleted.'));
          setRemoving(null);
          if (r.ok) {
            reload();
            refreshNav();
          }
        }}
      >
        {removing && removing.total > 0
          ? t('This permanently deletes the assignment with its {n} submissions, marks and uploaded drawings. The paper stays. It cannot be undone.', { n: removing.total })
          : t('The paper stays in your library.')}
      </Modal>
    </>
  );
}

interface Options {
  papers: PaperSummary[];
  languages: { code: string; name: string }[];
  rosterOptions: RosterOption[] | null;
}

/** Students picker for "Who takes it" (also used by the assignment setup tab). */
export function RosterPicker({
  options,
  value,
  onChange,
}: {
  options: RosterOption[] | null;
  value: { mode: 'free' | 'class'; class: string; students: string[] };
  onChange: (v: { mode: 'free' | 'class'; class: string; students: string[] }) => void;
}) {
  const { t } = useI18n();
  const [showAll, setShowAll] = useState(false);
  const cls = options?.find((c) => c.slug === value.class);
  const students = cls?.students ?? [];
  const visible = showAll ? students : students.slice(0, 9);
  if (!options) {
    return <Alert type="info" showIcon message={t('Student records are locked. Log out and log in again to choose class members.')} />;
  }
  return (
    <div>
      <Radio.Group value={value.mode} onChange={(e) => onChange({ ...value, mode: e.target.value })}>
        <Radio value="free">{t('Free choice: students type any name')}</Radio>
        <Radio value="class" disabled={options.length === 0}>
          {t('Class members')}
        </Radio>
      </Radio.Group>
      {value.mode === 'class' && (
        <div style={{ marginTop: 16 }}>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: 16 }}>
            <div>
              <div style={{ marginBottom: 4 }}>{t('Class')}</div>
              <Select
                style={{ width: '100%' }}
                value={value.class || undefined}
                options={options.map((c) => ({ value: c.slug, label: c.title }))}
                onChange={(slug) => onChange({ ...value, class: slug, students: [] })}
              />
            </div>
          </div>
          <div style={{ margin: '16px 0 4px' }}>{t('Students ({a} of {b} selected)', { a: value.students.length, b: students.length })}</div>
          <div style={{ border: '1px solid var(--ant-color-split)', padding: 12, borderRadius: 2 }}>
            <Checkbox
              checked={students.length > 0 && value.students.length === students.length}
              indeterminate={value.students.length > 0 && value.students.length < students.length}
              onChange={(e) => onChange({ ...value, students: e.target.checked ? students.map((s) => s.id) : [] })}
            >
              {t('Select all')}
            </Checkbox>
            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(180px, 1fr))', gap: 8, marginTop: 8 }}>
              {visible.map((s) => (
                <Checkbox key={s.id} checked={value.students.includes(s.id)} onChange={(e) => onChange({ ...value, students: e.target.checked ? [...value.students, s.id] : value.students.filter((x) => x !== s.id) })}>
                  {s.name}
                </Checkbox>
              ))}
            </div>
            {students.length > 9 && (
              <Button type="link" style={{ paddingLeft: 0 }} onClick={() => setShowAll(!showAll)}>
                {showAll ? t('Show fewer') : t('Show all {n}', { n: students.length })}
              </Button>
            )}
          </div>
          <Alert style={{ marginTop: 12 }} type="info" showIcon message={t('Selected names are stored unencrypted with this assignment, so students can pick their name.')} />
        </div>
      )}
    </div>
  );
}

export function NewAssignmentModal({ open, onClose, onCreated }: { open: boolean; onClose: () => void; onCreated: (id: string) => void }) {
  const { t, lang } = useI18n();
  const run = useAction();
  const [form] = Form.useForm();
  const typeLabel = useTypeLabel();
  const typeW: AssignmentType | undefined = Form.useWatch('type', form);
  const [opts, setOpts] = useState<Options | null>(null);
  const [roster, setRoster] = useState<{ mode: 'free' | 'class'; class: string; students: string[] }>({ mode: 'free', class: '', students: [] });
  useEffect(() => {
    if (open) api.get<Options>('assignments/options').then(setOpts).catch(() => {});
  }, [open]);
  return (
    <Modal
      open={open}
      title={t('New assignment')}
      okText={t('Create assignment')}
      cancelText={t('Cancel')}
      onCancel={onClose}
      onOk={() => form.submit()}
      destroyOnClose
      width={560}
      afterClose={() => {
        form.resetFields();
        setRoster({ mode: 'free', class: '', students: [] });
      }}
    >
      <Form
        form={form}
        layout="vertical"
        initialValues={{ lang, contentId: '', type: 'exam' }}
        onFinish={async (v) => {
          const r = await run(() =>
            api.post<{ id: string }>('assignments', {
              title: v.title,
              contentId: v.contentId || '',
              lang: v.lang,
              type: v.type,
              dueAt: v.type === 'homework' && v.dueAt ? v.dueAt.unix() : null,
              roster: { mode: roster.mode, class: roster.class, students: roster.students },
            }),
          );
          if (r.ok) {
            onClose();
            onCreated(r.data.id);
          }
        }}
      >
        <Form.Item name="title" label={t('Title')} rules={[{ required: true, whitespace: true, message: t('Assignment title cannot be empty.') }]}>
          <Input autoFocus />
        </Form.Item>
        <Form.Item name="type" label={t('Type')}>
          <Radio.Group optionType="button" buttonStyle="solid" options={(['exam', 'classwork', 'homework'] as AssignmentType[]).map((v) => ({ value: v, label: typeLabel(v) }))} />
        </Form.Item>
        {typeW === 'homework' && (
          <Form.Item name="dueAt" label={t('Due date')} extra={t('You can also set it later.')}>
            <DatePicker showTime={{ format: 'HH:mm' }} format="D. M. YYYY HH:mm" style={{ width: 240 }} />
          </Form.Item>
        )}
        <Form.Item name="contentId" label={t('Paper')} extra={t('You can choose or create the paper later.')}>
          <Select
            options={[{ value: '', label: t('Choose later') }, ...(opts?.papers ?? []).map((p) => ({ value: p.id, label: `${p.title} (${p.kind === 'code' ? t('Code') : p.kind === 'essay' ? t('Essay') : t('Written')}, ${variantLabel(p)})` }))]}
          />
        </Form.Item>
        <Form.Item name="lang" label={t('Assignment language')} extra={t('What students see during the assignment.')}>
          <Select options={(opts?.languages ?? []).map((l) => ({ value: l.code, label: l.name }))} />
        </Form.Item>
        <Typography.Text strong>{t('Who takes it')}</Typography.Text>
        <div style={{ marginTop: 8 }}>
          <RosterPicker options={opts?.rosterOptions ?? null} value={roster} onChange={setRoster} />
        </div>
      </Form>
      <span hidden>
        <Badge />
      </span>
    </Modal>
  );
}

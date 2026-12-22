import { Alert, Badge, Button, Card, Dropdown, Empty, Form, Input, InputNumber, Modal, Radio, Segmented, Select, Space, Switch, Typography, Spin, Tag } from 'antd';
import { CheckCircleFilled, CopyOutlined, DownOutlined, EditOutlined, ExportOutlined, FullscreenOutlined, ReloadOutlined, MinusCircleFilled } from '@ant-design/icons';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { api, enc, getCsrf, type ExamSummary, type PaperSummary, type RosterOption } from '../api';
import { useApp } from '../app-context';
import { useI18n } from '../i18n';
import { useAction, useBeforeUnload, useLoad } from '../hooks';
import { DataTable, type Col } from '../components/DataTable';
import { Page, PageHeader } from '../components/PageHeader';
import { copyText, fmtClock, fmtDuration, fmtScore } from '../util';
import { StatusDot, RosterPicker } from './Exams';
import { KIND_COLOR, variantLabel } from './Papers';
import { App as AntApp } from 'antd';

interface ExamData {
  exam: ExamSummary & {
    codesByVariant: Record<string, string>;
    variantKeys: string[];
    settings: { monitor: boolean; fullscreen: boolean; timeLimitMin: number };
    roster: { class: string; topic: string; students: { id: string; name: string }[] } | null;
  };
  paperDetail: PaperSummary | null;
  papers: PaperSummary[];
  languages: { code: string; name: string }[];
  rosterOptions: RosterOption[] | null;
  submissionCount: number;
}

type RosterState = { mode: 'free' | 'class'; class: string; topic: string; students: string[] };

export function ExamPage() {
  const { examId = '' } = useParams();
  const [params, setParams] = useSearchParams();
  const tab = (['setup', 'paper', 'results'].includes(params.get('tab') ?? '') ? params.get('tab') : 'setup') as 'setup' | 'paper' | 'results';
  const { t } = useI18n();
  const navigate = useNavigate();
  const run = useAction();
  const { refreshNav } = useApp();
  const { data, error, reload } = useLoad<ExamData>(`exams/${enc(examId)}`);
  const [form] = Form.useForm();
  const [dirty, setDirty] = useState(false);
  const [saving, setSaving] = useState(false);
  const [roster, setRoster] = useState<RosterState>({ mode: 'free', class: '', topic: '', students: [] });
  const [codes, setCodes] = useState<Record<string, string>>({});
  const [removing, setRemoving] = useState(false);
  const [sharing, setSharing] = useState(false);
  const [paperId, setPaperId] = useState('');
  useBeforeUnload(dirty);

  // Seed the form whenever the server copy changes (and nothing is being edited).
  useEffect(() => {
    if (!data) return;
    const e = data.exam;
    form.setFieldsValue({ title: e.title, lang: e.lang, contentId: e.paper?.id ?? '', monitor: e.settings.monitor, fullscreen: e.settings.fullscreen, timeLimitMin: e.settings.timeLimitMin });
    setCodes({ ...e.codesByVariant });
    setPaperId(e.paper?.id ?? '');
    setRoster(
      e.roster
        ? { mode: 'class', class: e.roster.class, topic: e.roster.topic, students: e.roster.students.map((s) => s.id) }
        : { mode: 'free', class: '', topic: '', students: [] },
    );
    setDirty(false);
  }, [data, form]);

  if (error?.status === 404) return <Page><Alert type="error" showIcon message={error.message} /></Page>;
  if (!data) return <Page><Spin /></Page>;
  const exam = data.exam;
  const locked = data.submissionCount > 0;
  const paperChosen = paperId !== '';
  const chosenPaper = data.papers.find((p) => p.id === paperId) ?? null;
  const variantKeys = chosenPaper ? chosenPaper.variants.map((v) => v.key) : exam.variantKeys;
  const rosterOk = roster.mode === 'free' || (roster.class !== '' && roster.students.length > 0);

  const save = async (publish: boolean | null, generate = false) => {
    const v = form.getFieldsValue();
    setSaving(true);
    const r = await run(
      () =>
        api.put(`exams/${enc(examId)}`, {
          title: v.title,
          lang: v.lang,
          contentId: paperId,
          published: publish === null ? exam.published : publish,
          settings: { monitor: !!v.monitor, fullscreen: !!v.fullscreen, timeLimitMin: Number(v.timeLimitMin) || 0 },
          codes,
          generate,
          roster: data.rosterOptions === null ? undefined : { mode: roster.mode, class: roster.class, topic: roster.topic, students: roster.students },
        }),
      publish === true ? t('Exam published.') : publish === false && exam.published ? t('Exam unpublished.') : t('Exam saved.'),
    );
    setSaving(false);
    if (r.ok) {
      await reload();
      refreshNav();
    }
  };

  const tag = (
    <StatusDot color={exam.published ? '#52c41a' : '#bfbfbf'}>
      <span style={{ fontSize: 14, fontWeight: 400 }}>{exam.published ? t('Published') : t('Draft')}</span>
    </StatusDot>
  );

  const checklist = [
    { ok: paperChosen, title: t('Paper chosen'), detail: chosenPaper ? t('{v} variants, {p} points each', { v: chosenPaper.variants.length, p: String(chosenPaper.variants[0]?.points ?? 0).replace('.', ',') }) : t('Choose a paper first') },
    { ok: paperChosen && variantKeys.every((k) => (codes[k] ?? '').length >= 4), title: t('Codes set'), detail: t('One for each variant') },
    { ok: rosterOk, title: t('Students chosen'), detail: roster.mode === 'class' ? t('{n} from {c}', { n: roster.students.length, c: data.rosterOptions?.find((c) => c.slug === roster.class)?.title ?? '' }) : t('Anyone with the code can take it') },
  ];
  const canPublish = checklist.every((c) => c.ok);

  return (
    <>
      <PageHeader
        crumbs={[{ title: t('Exams'), to: '/newadmin/exams' }, { title: exam.title }]}
        title={exam.title}
        tag={tag}
        extra={
          <Space wrap>
            {tab === 'results' ? (
              exam.published ? <Button danger loading={saving} onClick={() => save(false)}>{t('Unpublish')}</Button> : null
            ) : (
              <>
                <Button icon={<FullscreenOutlined />} onClick={() => setSharing(true)} disabled={exam.variantKeys.length === 0}>
                  {t('Show for students')}
                </Button>
                <Dropdown
                  trigger={['click']}
                  menu={{
                    items: [
                      { key: 'results', label: t('Open results'), onClick: () => setParams({ tab: 'results' }) },
                      ...(exam.published ? [{ key: 'unpublish', label: t('Unpublish'), onClick: () => save(false) }] : []),
                      { key: 'del', label: t('Delete exam…'), danger: true, onClick: () => setRemoving(true) },
                    ],
                  }}
                >
                  <Button>
                    {t('More')} <DownOutlined />
                  </Button>
                </Dropdown>
                {dirty && <span style={{ color: '#faad14' }}>{t('Unsaved changes')}</span>}
                <Button loading={saving} onClick={() => save(null)}>
                  {exam.published ? t('Save') : t('Save draft')}
                </Button>
                {exam.published ? (
                  <Button danger onClick={() => save(false)}>{t('Unpublish')}</Button>
                ) : (
                  <Button type="primary" disabled={!canPublish} loading={saving} onClick={() => save(true)}>
                    {t('Publish')}
                  </Button>
                )}
              </>
            )}
          </Space>
        }
        tabs={[
          { key: 'setup', label: t('Setup') },
          { key: 'paper', label: t('Paper') },
          { key: 'results', label: <>{t('Results')}{exam.toMark > 0 && <Badge count={exam.toMark} style={{ marginInlineStart: 8 }} />}</> },
        ]}
        activeTab={tab}
        onTab={(k) => setParams(k === 'setup' ? {} : { tab: k })}
      />
      <Page>
        {tab === 'setup' && (
          <div style={{ display: 'grid', gridTemplateColumns: 'minmax(0, 1fr) 300px', gap: 16, alignItems: 'start' }} className="exam-grid">
            <Form form={form} layout="vertical" onValuesChange={() => setDirty(true)} component={false}>
              <Space direction="vertical" size={16} style={{ width: '100%' }}>
                <Card title={t('Basics')}>
                  <div style={{ display: 'grid', gridTemplateColumns: 'minmax(0,1fr) minmax(0, 220px)', gap: 16 }}>
                    <Form.Item name="title" label={t('Title')} rules={[{ required: true, whitespace: true }]}>
                      <Input />
                    </Form.Item>
                    <Form.Item name="lang" label={t('Exam language')} extra={t('What students see during the exam.')}>
                      <Select options={data.languages.map((l) => ({ value: l.code, label: l.name }))} />
                    </Form.Item>
                  </div>
                  <Form.Item label={t('Paper')} extra={locked ? t('Locked: students have already submitted.') : t('Locks after the first submission.')}>
                    <Space.Compact style={{ width: '100%' }}>
                      <Select
                        style={{ width: '100%' }}
                        disabled={locked}
                        value={paperId || undefined}
                        placeholder={t('Choose a paper')}
                        onChange={(v) => {
                          setPaperId(v);
                          setDirty(true);
                          setCodes({});
                        }}
                        options={data.papers.map((p) => ({ value: p.id, label: `${p.title} (${p.kind === 'code' ? t('Code') : p.kind === 'essay' ? t('Essay') : t('Written')}, ${variantLabel(p)})` }))}
                      />
                      {paperId && (
                        <Button icon={<EditOutlined />} onClick={() => navigate(`/newadmin/papers/${enc(paperId)}`)}>
                          {t('Edit paper')}
                        </Button>
                      )}
                    </Space.Compact>
                  </Form.Item>
                </Card>

                <Card
                  title={t('Exam codes')}
                  extra={
                    <Button type="link" icon={<ReloadOutlined />} onClick={() => { setCodes({}); setDirty(true); }} disabled={!paperChosen}>
                      {t('Generate new codes')}
                    </Button>
                  }
                >
                  <Typography.Paragraph type="secondary">{t('One code per variant. The code a student types decides which variant they get.')}</Typography.Paragraph>
                  {!paperChosen ? (
                    <Typography.Text type="secondary">{t('Codes appear once a paper is chosen.')}</Typography.Text>
                  ) : (
                    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(240px, 1fr))', gap: 16 }}>
                      {variantKeys.map((k) => (
                        <div key={k}>
                          <div style={{ marginBottom: 4 }}>{t('Variant')} {k}</div>
                          <Space.Compact style={{ width: '100%' }}>
                            <Input value={codes[k] ?? ''} placeholder={t('Generated when you save')} onChange={(e) => { setCodes({ ...codes, [k]: e.target.value }); setDirty(true); }} />
                            <CopyButton text={codes[k] ?? ''} />
                          </Space.Compact>
                        </div>
                      ))}
                    </div>
                  )}
                </Card>

                <Card title={t('Who takes it')}>
                  <RosterPicker options={data.rosterOptions} value={roster} onChange={(v) => { setRoster(v); setDirty(true); }} />
                </Card>

                <Card title={t('Conditions')}>
                  <SettingRow name="monitor" title={t('Log leaving the page')} help={t('Records tab switches, closing or reloading. Students are told monitoring is on.')} />
                  <SettingRow name="fullscreen" title={t('Require fullscreen')} help={t('Starts in fullscreen and requires it until the student submits.')} />
                  <div style={{ display: 'flex', alignItems: 'center', gap: 16, justifyContent: 'space-between' }}>
                    <div>
                      <div>{t('Time limit in minutes')}</div>
                      <Typography.Text type="secondary">{t('Students see a countdown and submit automatically at zero. Use 0 for no limit.')}</Typography.Text>
                    </div>
                    <Form.Item name="timeLimitMin" style={{ margin: 0 }}>
                      <InputNumber min={0} max={1440} style={{ width: 96 }} />
                    </Form.Item>
                  </div>
                </Card>
              </Space>
            </Form>
            <Card title={t('Before you publish')} style={{ position: 'sticky', top: 8 }}>
              <Space direction="vertical" size={12} style={{ width: '100%' }}>
                {checklist.map((c) => (
                  <div key={c.title} style={{ display: 'flex', gap: 8 }}>
                    {c.ok ? <CheckCircleFilled style={{ color: '#52c41a', marginTop: 4 }} /> : <MinusCircleFilled style={{ color: '#d9d9d9', marginTop: 4 }} />}
                    <div>
                      <div>{c.title}</div>
                      <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>{c.detail}</div>
                    </div>
                  </div>
                ))}
                <Typography.Paragraph type="secondary" style={{ margin: 0 }}>
                  {exam.published ? t('This exam is published: students can start with the codes above.') : t("This is a draft, so the codes don't work yet. Publish it when you want students to be able to start.")}
                </Typography.Paragraph>
                {!exam.published && (
                  <Button type="primary" block disabled={!canPublish} loading={saving} onClick={() => save(true)}>
                    {t('Publish')}
                  </Button>
                )}
              </Space>
            </Card>
          </div>
        )}
        {tab === 'paper' && <PaperTab data={data} onChanged={reload} />}
        {tab === 'results' && <ResultsTab examId={examId} />}
      </Page>
      <ShareModal open={sharing} onClose={() => setSharing(false)} exam={exam} dirty={dirty} />
      <Modal
        open={removing}
        title={t('Delete exam {name}?', { name: exam.title })}
        okText={t('Delete exam')}
        okButtonProps={{ danger: true }}
        cancelText={t('Cancel')}
        onCancel={() => setRemoving(false)}
        onOk={async () => {
          const r = await run(() => api.del(`exams/${enc(examId)}`), t('Exam deleted.'));
          setRemoving(false);
          if (r.ok) {
            setDirty(false);
            refreshNav();
            navigate('/newadmin/exams');
          }
        }}
      >
        {data.submissionCount > 0 ? t('This permanently deletes the exam with its {n} submissions, marks and uploaded drawings. The paper stays. It cannot be undone.', { n: data.submissionCount }) : t('The paper stays in your library.')}
      </Modal>
    </>
  );
}

function ShareModal({ open, onClose, exam, dirty }: { open: boolean; onClose: () => void; exam: ExamData['exam']; dirty: boolean }) {
  const { t } = useI18n();
  const url = `${window.location.origin}/`;
  const limit = exam.settings.timeLimitMin;
  const big = { fontSize: 'clamp(28px, 5vw, 56px)', fontWeight: 600, lineHeight: 1.2, wordBreak: 'break-all' as const };
  const label = { color: 'var(--ant-color-text-tertiary)', fontSize: 16, marginBottom: 4 };
  return (
    <Modal open={open} onCancel={onClose} footer={null} width="min(1100px, 94vw)" centered title={exam.title}>
      <Space direction="vertical" size={32} style={{ width: '100%', padding: '8px 0 16px' }}>
        {dirty && <Alert type="warning" showIcon message={t('You have unsaved changes. Save the exam to show the saved codes and time limit.')} />}
        <div>
          <div style={label}>{t('Open this page')}</div>
          <div style={big}>{url}</div>
        </div>
        <div>
          <div style={label}>{t('Time limit')}</div>
          <div style={big}>{limit > 0 ? t('{n} minutes', { n: limit }) : t('No time limit')}</div>
        </div>
        <div>
          <div style={label}>{exam.variantKeys.length > 1 ? t('Codes') : t('Code')}</div>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(260px, 1fr))', gap: 24 }}>
            {exam.variantKeys.map((k) => (
              <div key={k}>
                {exam.variantKeys.length > 1 && <div style={{ fontSize: 18 }}>{t('Variant')} {k}</div>}
                <div style={{ ...big, fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace', letterSpacing: '0.04em' }}>{exam.codesByVariant[k] || '—'}</div>
              </div>
            ))}
          </div>
        </div>
      </Space>
    </Modal>
  );
}

function CopyButton({ text }: { text: string }) {
  const { t } = useI18n();
  const { message } = AntApp.useApp();
  return (
    <Button icon={<CopyOutlined />} disabled={!text} onClick={() => copyText(text).then(() => message.success(t('Code copied.')))}>
      {t('Copy')}
    </Button>
  );
}

function SettingRow({ name, title, help }: { name: string; title: string; help: string }) {
  return (
    <div style={{ display: 'flex', alignItems: 'center', gap: 16, justifyContent: 'space-between', marginBottom: 16 }}>
      <div>
        <div>{title}</div>
        <Typography.Text type="secondary">{help}</Typography.Text>
      </div>
      <Form.Item name={name} valuePropName="checked" style={{ margin: 0 }}>
        <Switch />
      </Form.Item>
    </div>
  );
}

function PaperTab({ data, onChanged }: { data: ExamData; onChanged: () => void }) {
  const { t } = useI18n();
  const run = useAction();
  const navigate = useNavigate();
  const [pick, setPick] = useState('');
  const [title, setTitle] = useState(data.exam.title);
  const [kind, setKind] = useState<'written' | 'code' | 'essay'>('written');
  const p = data.paperDetail;
  if (!p) {
    return (
      <Card style={{ maxWidth: 720 }}>
        <Typography.Title level={5} style={{ marginTop: 0 }}>{t('This exam has no paper yet')}</Typography.Title>
        <Typography.Paragraph type="secondary">{t('Pick a paper from your library, or start a new one.')}</Typography.Paragraph>
        <Space.Compact style={{ width: '100%', marginBottom: 24 }}>
          <Select style={{ width: '100%' }} placeholder={t('Choose a paper')} value={pick || undefined} onChange={setPick} options={data.papers.map((x) => ({ value: x.id, label: `${x.title} (${x.kind}, ${variantLabel(x)})` }))} />
          <Button type="primary" disabled={!pick} onClick={async () => { const r = await run(() => api.post(`exams/${enc(data.exam.id)}/paper`, { contentId: pick }), t('Paper chosen.')); if (r.ok) onChanged(); }}>
            {t('Use this paper')}
          </Button>
        </Space.Compact>
        <Typography.Title level={5}>{t('Or create a new paper')}</Typography.Title>
        <Space direction="vertical" style={{ width: '100%' }}>
          <Input value={title} onChange={(e) => setTitle(e.target.value)} placeholder={t('Title')} />
          <Radio.Group value={kind} onChange={(e) => setKind(e.target.value)}>
            <Radio.Button value="written">{t('Written')}</Radio.Button>
            <Radio.Button value="code">{t('Code')}</Radio.Button>
            <Radio.Button value="essay">{t('Essay')}</Radio.Button>
          </Radio.Group>
          <Button
            onClick={async () => {
              const r = await run(() => api.post(`exams/${enc(data.exam.id)}/paper`, { title, kind }));
              if (r.ok) {
                await onChanged();
                navigate(`/newadmin/exams/${enc(data.exam.id)}?tab=paper`);
              }
            }}
          >
            {t('Create and attach')}
          </Button>
        </Space>
      </Card>
    );
  }
  return (
    <Card style={{ maxWidth: 720 }}>
      <Space direction="vertical" size={12} style={{ width: '100%' }}>
        <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
          <Typography.Title level={5} style={{ margin: 0 }}>{p.title}</Typography.Title>
          <Tag color={KIND_COLOR[p.kind]}>{p.kind === 'code' ? t('Code') : p.kind === 'essay' ? t('Essay') : t('Written')}</Tag>
        </div>
        {p.variants.map((v) => (
          <div key={v.key} style={{ display: 'flex', justifyContent: 'space-between' }}>
            <span>{t('Variant')} {v.key}</span>
            <span style={{ color: 'var(--ant-color-text-tertiary)' }}>{t('{q} questions, {p} points', { q: v.questions, p: String(v.points).replace('.', ',') })}</span>
          </div>
        ))}
        <Typography.Paragraph type="secondary" style={{ margin: 0 }}>{t('The paper is shared: editing it changes every exam that uses it.')}</Typography.Paragraph>
        <Button type="primary" onClick={() => navigate(`/newadmin/papers/${enc(p.id)}`)}>{t('Edit paper')}</Button>
      </Space>
    </Card>
  );
}

interface ResultRow {
  id: string;
  name: string;
  variant: string;
  status: 'working' | 'submitted' | 'marked';
  score: number | null;
  max: number | null;
  startedAt: number | null;
  submittedAt: number | null;
  durationSec: number | null;
  flags: { count: number; awaySec: number };
  lostContact: boolean;
  assigned: { id: string; name: string; class: string | null; topic: string | null } | null;
}
interface ResultsData {
  exam: ExamSummary & { variantKeys: string[] };
  rows: ResultRow[];
  now: number;
  rosterOptions: RosterOption[] | null;
}

function ResultsTab({ examId }: { examId: string }) {
  const { t, fmtTime } = useI18n();
  const navigate = useNavigate();
  const run = useAction();
  const { refreshNav } = useApp();
  const { message } = AntApp.useApp();
  const { data, loading, reload, updatedAt } = useLoad<ResultsData>(`exams/${enc(examId)}/results`, { pollMs: 10000 });
  const [filter, setFilter] = useState<'all' | 'submitted' | 'working' | 'marked'>('all');
  const [selected, setSelected] = useState<string[]>([]);
  const [assigning, setAssigning] = useState<ResultRow | null>(null);
  const [removing, setRemoving] = useState<ResultRow | null>(null);
  const [auto, setAuto] = useState<{ classes: { slug: string; title: string; topics: { slug: string; title: string }[]; count: number }[]; located: number; notFound: number } | null>(null);
  const [autoTopics, setAutoTopics] = useState<Record<string, string>>({});
  const [tick, setTick] = useState(0);
  const formRef = useRef<HTMLFormElement>(null);
  useEffect(() => {
    const id = window.setInterval(() => setTick((n) => n + 1), 1000);
    return () => window.clearInterval(id);
  }, []);
  void tick;

  const rows = data?.rows ?? [];
  const counts = useMemo(() => ({ all: rows.length, submitted: rows.filter((r) => r.status === 'submitted').length, working: rows.filter((r) => r.status === 'working').length, marked: rows.filter((r) => r.status === 'marked').length }), [rows]);
  const markedRows = rows.filter((r) => r.status === 'marked' && r.score != null && r.max);
  const avg = markedRows.length ? markedRows.reduce((s, r) => s + (r.score as number), 0) / markedRows.length : null;
  const avgMax = markedRows.length ? markedRows.reduce((s, r) => s + (r.max as number), 0) / markedRows.length : null;
  const selectedWorking = rows.filter((r) => selected.includes(r.id) && r.status === 'working');
  const shown = rows.filter((r) => filter === 'all' || r.status === filter);
  const order = { submitted: 0, working: 1, marked: 2 } as const;
  const sorted = [...shown].sort((a, b) => order[a.status] - order[b.status] || (a.submittedAt ?? 0) - (b.submittedAt ?? 0) || a.name.localeCompare(b.name));
  const statusLabel = (s: string) => (s === 'submitted' ? t('To mark') : s === 'working' ? t('Working') : t('Marked'));
  const statusColor = (s: string) => (s === 'submitted' ? '#faad14' : s === 'working' ? '#1890ff' : '#52c41a');
  const ago = updatedAt ? Math.max(0, Math.round((Date.now() - updatedAt) / 1000)) : 0;

  const markNext = () => {
    const first = rows.filter((r) => r.status === 'submitted').sort((a, b) => (a.submittedAt ?? 0) - (b.submittedAt ?? 0))[0];
    if (first) navigate(`/newadmin/exams/${enc(examId)}/marking/${enc(first.id)}`);
    else message.info(t('Nothing is waiting to be marked.'));
  };
  const [params] = useSearchParams();
  const autoMark = params.get('mark') === 'next';
  const didAuto = useRef(false);
  useEffect(() => {
    if (autoMark && data && !didAuto.current) {
      didAuto.current = true;
      markNext();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [autoMark, data]);

  const cols: Col<ResultRow>[] = [
    { key: 'name', title: t('Student'), kind: 'text', render: (r) => <Link to={`/newadmin/exams/${enc(examId)}/marking/${enc(r.id)}`}>{r.name}</Link> },
    { key: 'variant', title: t('Variant'), kind: 'select', hidden: (data?.exam.variantKeys.length ?? 1) < 2 && false },
    { key: 'status', title: t('Status'), kind: 'select', value: (r) => statusLabel(r.status), render: (r) => <StatusDot color={statusColor(r.status)}>{statusLabel(r.status)}</StatusDot> },
    {
      key: 'score',
      title: t('Score'),
      kind: 'number',
      value: (r) => r.score ?? -1,
      render: (r) => (r.status === 'working' ? <span style={{ color: 'var(--ant-color-text-tertiary)' }}>{t('Not yet')}</span> : `${fmtScore(r.score)} / ${fmtScore(r.max)}${r.status === 'submitted' ? ' ' + t('auto') : ''}`),
    },
    {
      key: 'submittedAt',
      title: t('Submitted'),
      kind: 'date',
      value: (r) => r.submittedAt ?? r.startedAt ?? 0,
      render: (r) =>
        r.status === 'working' ? (
          <div>
            {t('Started {time}', { time: fmtTime(r.startedAt) })}
            <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>{t('{n} so far', { n: fmtDuration(data ? data.now - (r.startedAt ?? data.now) + ago : 0) })}</div>
          </div>
        ) : (
          <div>
            {fmtTime(r.submittedAt)}
            <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>{t('took {n}', { n: fmtDuration(r.durationSec) })}</div>
          </div>
        ),
    },
    {
      key: 'flags',
      title: t('Flags'),
      kind: 'number',
      value: (r) => r.flags.count,
      render: (r) =>
        r.flags.count === 0 ? (
          <span style={{ color: 'var(--ant-color-text-quaternary)' }}>{t('None')}</span>
        ) : (
          <div style={{ color: '#faad14' }}>
            {r.flags.count === 1 ? t('1 event') : t('{n} events', { n: r.flags.count })}
            <div style={{ fontSize: 12, color: 'var(--ant-color-text-tertiary)' }}>{r.lostContact && r.status === 'working' ? t('lost contact') : r.flags.awaySec ? t('away {n}', { n: fmtClock(r.flags.awaySec) }) : ''}</div>
          </div>
        ),
    },
    {
      key: 'assigned',
      title: t('Assigned to'),
      kind: 'text',
      value: (r) => r.assigned?.name ?? '',
      render: (r) =>
        r.assigned ? r.assigned.name : r.status === 'working' ? <span style={{ color: 'var(--ant-color-text-quaternary)' }}>—</span> : <a onClick={() => setAssigning(r)}>{t('Assign')}</a>,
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
              { key: 'open', label: r.status === 'working' ? t('Open') : t('Mark'), onClick: () => navigate(`/newadmin/exams/${enc(examId)}/marking/${enc(r.id)}`) },
              { key: 'assign', label: t('Assign to a student…'), disabled: r.status === 'working', onClick: () => setAssigning(r) },
              { key: 'del', label: t('Remove attempt…'), danger: true, onClick: () => setRemoving(r) },
            ],
          }}
        >
          <Button type="text" size="small" aria-label={t('More')}>⋮</Button>
        </Dropdown>
      ),
    },
  ];
  const variantCol = cols.find((c) => c.key === 'variant');
  if (variantCol) variantCol.hidden = (data?.exam.variantKeys.length ?? 1) < 2;

  return (
    <Space direction="vertical" size={16} style={{ width: '100%' }}>
      <div style={{ display: 'flex', justifyContent: 'flex-end', alignItems: 'center', gap: 12, flexWrap: 'wrap' }}>
        <span>
          <span className="live-dot" />
          {t('Live, updated {n} s ago', { n: ago })}
        </span>
      </div>
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: 0, background: 'var(--ant-color-bg-container, #fff)' }}>
        <Stat label={t('To mark')} value={counts.submitted} color="#faad14" />
        <Stat label={t('Still working')} value={counts.working} color="#1890ff" />
        <Stat label={t('Marked')} value={counts.marked} color="#52c41a" />
        <Stat label={t('Average of marked')} value={avg == null ? '—' : `${fmtScore(avg)} / ${fmtScore(avgMax)}`} />
      </div>
      <Card styles={{ body: { padding: 0 } }}>
        <div style={{ padding: '16px 16px 0' }}>
          <Segmented
            value={filter}
            onChange={(v) => setFilter(v as typeof filter)}
            options={[
              { value: 'all', label: `${t('All')} ${counts.all}` },
              { value: 'submitted', label: `${t('To mark')} ${counts.submitted}` },
              { value: 'working', label: `${t('Still working')} ${counts.working}` },
              { value: 'marked', label: `${t('Marked')} ${counts.marked}` },
            ]}
          />
        </div>
        <DataTable<ResultRow>
          rows={sorted}
          rowKey={(r) => r.id}
          columns={cols}
          loading={loading && !data}
          searchPlaceholder={t('Search students')}
          countLabel={(n) => t('{n} submissions', { n })}
          rowSelection={{ selected, onChange: setSelected }}
          pageSize={25}
          footer={t('To mark comes first, oldest at the top.')}
          empty={
            <div style={{ textAlign: 'center' }}>
              <p>{t('Nothing here yet. Submissions appear as students start the exam.')}</p>
            </div>
          }
        />
      </Card>
      <AssignModal
        examId={examId}
        row={assigning}
        options={data?.rosterOptions ?? null}
        examRosterClass={data?.exam.rosterClass ?? null}
        onClose={() => setAssigning(null)}
        onDone={() => {
          setAssigning(null);
          reload();
        }}
      />
      <Modal
        open={!!removing}
        title={t('Remove {name}’s attempt?', { name: removing?.name ?? '' })}
        okText={t('Remove attempt')}
        okButtonProps={{ danger: true }}
        cancelText={t('Cancel')}
        onCancel={() => setRemoving(null)}
        onOk={async () => {
          if (!removing) return;
          const r = await run(() => api.del(`exams/${enc(examId)}/submissions/${enc(removing.id)}`), t('Attempt removed.'));
          setRemoving(null);
          if (r.ok) {
            reload();
            refreshNav();
          }
        }}
      >
        {t('Their answers, marks and uploads are deleted for good. They can start again with the code.')}
      </Modal>
      <Modal
        open={!!auto}
        title={t('Auto-assign to students')}
        okText={t('Assign')}
        cancelText={t('Cancel')}
        okButtonProps={{ disabled: !auto || auto.classes.some((c) => !autoTopics[c.slug]) }}
        onCancel={() => setAuto(null)}
        onOk={async () => {
          const r = await run<{ assigned: number; notFound: number }>(() => api.post(`exams/${enc(examId)}/submissions/auto-assign`, { sids: selected, topics: autoTopics }));
          setAuto(null);
          if (r.ok && r.data) {
            const msg = t('Auto-assigned {a}, could not locate {n}.', { a: r.data.assigned, n: r.data.notFound });
            if (r.data.notFound > 0) message.warning(msg); else message.success(msg);
            setSelected([]);
            reload();
          }
        }}
      >
        {auto && (
          <Space direction="vertical" style={{ width: '100%' }}>
            <Typography.Text type="secondary">{t('Found {a} students by name, {n} could not be located. Choose the topic each class\u2019s results go to.', { a: auto.located, n: auto.notFound })}</Typography.Text>
            {auto.classes.map((c) => (
              <div key={c.slug}>
                <div>{c.title} ({c.count})</div>
                <Select style={{ width: '100%' }} value={autoTopics[c.slug] || undefined} options={c.topics.map((x) => ({ value: x.slug, label: x.title }))} onChange={(v) => setAutoTopics((m) => ({ ...m, [c.slug]: v }))} />
              </div>
            ))}
          </Space>
        )}
      </Modal>
      {selected.length > 0 && (
        <div
          style={{
            position: 'fixed', left: 0, right: 0, bottom: 0, zIndex: 100, display: 'flex', justifyContent: 'flex-end', alignItems: 'center', gap: 12, flexWrap: 'wrap',
            padding: '12px 24px', background: 'var(--ant-color-bg-container, #fff)', borderTop: '1px solid var(--ant-color-split)', boxShadow: '0 -2px 8px rgba(0,0,0,0.08)',
          }}
        >
          <span style={{ marginRight: 'auto' }}>{t('{n} selected', { n: selected.length })}</span>
          <Button onClick={() => setSelected([])}>{t('Clear selection')}</Button>
          <Button
            danger
            disabled={selectedWorking.length === 0}
            onClick={() =>
              Modal.confirm({
                title: t('Force submit {n} working students?', { n: selectedWorking.length }),
                content: t('Their autosaved work is submitted now. They cannot continue the exam.'),
                okText: t('Force submit'),
                cancelText: t('Cancel'),
                okButtonProps: { danger: true },
                onOk: async () => {
                  const r = await run(() => api.post(`exams/${enc(examId)}/submissions/force-submit`, { sids: selectedWorking.map((x) => x.id) }), t('Submitted.'));
                  if (r.ok) {
                    setSelected([]);
                    reload();
                    refreshNav();
                  }
                },
              })
            }
          >
            {t('Force submit')}
          </Button>
          <Button
            danger
            onClick={() =>
              Modal.confirm({
                title: t('Remove {n} attempts?', { n: selected.length }),
                content: t('Their answers, marks and uploads are deleted for good. They can start again with the code.'),
                okText: t('Remove attempt'),
                cancelText: t('Cancel'),
                okButtonProps: { danger: true },
                onOk: async () => {
                  const r = await run(() => api.post(`exams/${enc(examId)}/submissions/bulk-delete`, { sids: selected }), t('Attempt removed.'));
                  if (r.ok) {
                    setSelected([]);
                    reload();
                    refreshNav();
                  }
                },
              })
            }
          >
            {t('Remove attempt')}
          </Button>
          <Button
            onClick={async () => {
              const r = await run<{ classes: { slug: string; title: string; topics: { slug: string; title: string }[]; count: number }[]; located: number; notFound: number }>(() => api.post(`exams/${enc(examId)}/submissions/auto-assign`, { sids: selected }));
              if (!r.ok || !r.data) return;
              if (r.data.classes.length === 0) {
                message.warning(t('Auto-assigned {a}, could not locate {n}.', { a: 0, n: r.data.notFound }));
                return;
              }
              setAutoTopics(Object.fromEntries(r.data.classes.map((c) => [c.slug, c.topics[0]?.slug ?? ''])));
              setAuto(r.data);
            }}
          >
            {t('Auto-assign')}
          </Button>
          <form ref={formRef} method="post" action={`/newadmin/api/exams/${enc(examId)}/submissions/export`} target="_blank" style={{ margin: 0 }}>
            <input type="hidden" name="csrf_token" value={getCsrf()} />
            {selected.map((s) => (
              <input key={s} type="hidden" name="sids[]" value={s} />
            ))}
            <Button icon={<ExportOutlined />} htmlType="submit">{t('Export {n}', { n: selected.length })}</Button>
          </form>
          <Button type="primary" onClick={markNext} disabled={counts.submitted === 0}>
            {t('Mark next')}
          </Button>
        </div>
      )}
    </Space>
  );
}

function Stat({ label, value, color }: { label: string; value: React.ReactNode; color?: string }) {
  return (
    <div style={{ padding: '16px 24px', borderRight: '1px solid var(--ant-color-split)' }}>
      <div style={{ color: 'var(--ant-color-text-tertiary)' }}>{label}</div>
      <div className="stat-num" style={{ color }}>{value}</div>
    </div>
  );
}

export function AssignModal({
  examId,
  row,
  options,
  examRosterClass,
  onClose,
  onDone,
}: {
  examId: string;
  row: { id: string; name: string; assigned: { id: string; name: string; class: string | null; topic: string | null } | null } | null;
  options: RosterOption[] | null;
  examRosterClass: string | null;
  onClose: () => void;
  onDone: () => void;
}) {
  const { t } = useI18n();
  const run = useAction();
  const [cls, setCls] = useState('');
  const [topic, setTopic] = useState('');
  const [student, setStudent] = useState('');
  useEffect(() => {
    if (!row || !options) return;
    const c = row.assigned?.class ?? examRosterClass ?? options[0]?.slug ?? '';
    const opt = options.find((o) => o.slug === c);
    setCls(c);
    setTopic(row.assigned?.topic ?? opt?.topics[0]?.slug ?? '');
    setStudent(row.assigned?.id ?? '');
  }, [row, options, examRosterClass]);
  const opt = options?.find((o) => o.slug === cls);
  return (
    <Modal
      open={!!row}
      title={t('Assign to a class student')}
      okText={t('Assign')}
      okButtonProps={{ disabled: !cls || !topic || !student }}
      cancelText={t('Cancel')}
      onCancel={onClose}
      footer={(_, { OkBtn, CancelBtn }) => (
        <div style={{ display: 'flex', justifyContent: 'space-between' }}>
          {row?.assigned ? (
            <Button
              danger
              onClick={async () => {
                if (!row) return;
                const r = await run(() => api.post(`exams/${enc(examId)}/submissions/${enc(row.id)}/assign`, { student: '' }), t('Detached from the student.'));
                if (r.ok) onDone();
              }}
            >
              {t('Detach')}
            </Button>
          ) : (
            <span />
          )}
          <Space><CancelBtn /><OkBtn /></Space>
        </div>
      )}
      onOk={async () => {
        if (!row) return;
        const r = await run(() => api.post(`exams/${enc(examId)}/submissions/${enc(row.id)}/assign`, { class: cls, topic, student }), t('Assigned to the student.'));
        if (r.ok) onDone();
      }}
    >
      {!options ? (
        <Alert type="info" showIcon message={t('Student records are locked. Log out and log in again to unlock them.')} />
      ) : options.length === 0 ? (
        <Empty description={t('No class has students yet.')} />
      ) : (
        <Space direction="vertical" style={{ width: '100%' }}>
          <Typography.Text type="secondary">{t('The attempt of {name} becomes a record for the student you choose.', { name: row?.name ?? '' })}</Typography.Text>
          <div>{t('Class')}</div>
          <Select style={{ width: '100%' }} value={cls || undefined} options={options.map((o) => ({ value: o.slug, label: o.title }))} onChange={(v) => { setCls(v); setTopic(options.find((o) => o.slug === v)?.topics[0]?.slug ?? ''); setStudent(''); }} />
          <div>{t('Results go to topic')}</div>
          <Select style={{ width: '100%' }} value={topic || undefined} options={(opt?.topics ?? []).map((x) => ({ value: x.slug, label: x.title }))} onChange={setTopic} />
          <div>{t('Student')}</div>
          <Select showSearch optionFilterProp="label" style={{ width: '100%' }} value={student || undefined} options={(opt?.students ?? []).map((s) => ({ value: s.id, label: s.name }))} onChange={setStudent} />
        </Space>
      )}
    </Modal>
  );
}

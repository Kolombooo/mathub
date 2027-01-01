import { Alert, Badge, Button, Card, Checkbox, DatePicker, Dropdown, Empty, Form, Input, InputNumber, Modal, Progress, Radio, Segmented, Select, Space, Switch, Table, Typography, Spin, Tag } from 'antd';
import dayjs from 'dayjs';
import { CheckCircleFilled, ClockCircleOutlined, CopyOutlined, DeleteOutlined, DownOutlined, DownloadOutlined, EditOutlined, ExportOutlined, FullscreenOutlined, PlusOutlined, ReloadOutlined, MinusCircleFilled } from '@ant-design/icons';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { api, enc, getCsrf, type AssignmentSummary, type AssignmentType, type PaperSummary, type RosterOption } from '../api';
import { useApp } from '../app-context';
import { useI18n } from '../i18n';
import { useAction, useBeforeUnload, useLoad } from '../hooks';
import { DataTable, type Col } from '../components/DataTable';
import { Page, PageHeader } from '../components/PageHeader';
import { copyText, fmtClock, fmtDuration, fmtPct, fmtScore, gradeOf, pctOf } from '../util';
import { StatusDot, RosterPicker, useTypeLabel } from './Assignments';
import { KIND_COLOR, variantLabel } from './Papers';
import { App as AntApp } from 'antd';
import { Hint, Keys } from '../hotkeys';
import { useTab } from '../defaultTabs';

interface AssignmentData {
  assignment: AssignmentSummary & {
    codesByVariant: Record<string, string>;
    variantKeys: string[];
    settings: { monitor: boolean; fullscreen: boolean; timeLimitMin: number };
    roster: { class: string; students: { id: string; name: string }[] } | null;
  };
  paperDetail: PaperSummary | null;
  papers: PaperSummary[];
  languages: { code: string; name: string }[];
  rosterOptions: RosterOption[] | null;
  submissionCount: number;
}

type RosterState = { mode: 'free' | 'class'; class: string; students: string[] };

export function AssignmentPage() {
  const { assignmentId = '' } = useParams();
  const [params, setParams] = useSearchParams();
  const tab = useTab('assignment', params.get('tab')) as 'setup' | 'paper' | 'results';
  const { t } = useI18n();
  const navigate = useNavigate();
  const run = useAction();
  const { refreshNav } = useApp();
  const { data, error, reload } = useLoad<AssignmentData>(`assignments/${enc(assignmentId)}`);
  const [form] = Form.useForm();
  const [dirty, setDirty] = useState(false);
  const [saving, setSaving] = useState(false);
  const [roster, setRoster] = useState<RosterState>({ mode: 'free', class: '', students: [] });
  const [codes, setCodes] = useState<Record<string, string>>({});
  const [removing, setRemoving] = useState(false);
  const [sharing, setSharing] = useState(false);
  const [paperId, setPaperId] = useState('');
  const [extraOpen, setExtraOpen] = useState(false);
  const [exportOpen, setExportOpen] = useState(false);
  const [grades, setGrades] = useState<{ label: string; min: number }[]>([]);
  const typeLabel = useTypeLabel();
  const typeW: AssignmentType | undefined = Form.useWatch('type', form);
  useBeforeUnload(dirty);

  // Seed the form whenever the server copy changes (and nothing is being edited).
  useEffect(() => {
    if (!data) return;
    const e = data.assignment;
    form.setFieldsValue({ title: e.title, lang: e.lang, contentId: e.paper?.id ?? '', type: e.type, dueAt: e.dueAt ? dayjs.unix(e.dueAt) : null, monitor: e.settings.monitor, fullscreen: e.settings.fullscreen, timeLimitMin: e.settings.timeLimitMin, scheduleEnabled: e.schedule.enabled, opensAt: e.schedule.opensAt ? dayjs.unix(e.schedule.opensAt) : null, closesAt: e.schedule.closesAt ? dayjs.unix(e.schedule.closesAt) : null, showPercent: e.grading.showPercent, gradesEnabled: e.grading.gradesEnabled, latePenaltyPct: e.grading.latePenaltyPct });
    setGrades(e.grading.grades.map((g) => ({ ...g })));
    setCodes({ ...e.codesByVariant });
    setPaperId(e.paper?.id ?? '');
    setRoster(
      e.roster
        ? { mode: 'class', class: e.roster.class, students: e.roster.students.map((s) => s.id) }
        : { mode: 'free', class: '', students: [] },
    );
    setDirty(false);
  }, [data, form]);

  if (error?.status === 404) return <Page><Alert type="error" showIcon message={error.message} /></Page>;
  if (!data) return <Page><Spin /></Page>;
  const assignment = data.assignment;
  const locked = data.submissionCount > 0;
  const paperChosen = paperId !== '';
  const chosenPaper = data.papers.find((p) => p.id === paperId) ?? null;
  const variantKeys = chosenPaper ? chosenPaper.variants.map((v) => v.key) : assignment.variantKeys;
  const rosterOk = roster.mode === 'free' || (roster.class !== '' && roster.students.length > 0);
  const type: AssignmentType = typeW ?? assignment.type;
  const dueOk = type !== 'homework' || !!form.getFieldValue('dueAt');

  const save = async (publish: boolean | null, generate = false) => {
    const v = form.getFieldsValue();
    setSaving(true);
    const r = await run(
      () =>
        api.put(`assignments/${enc(assignmentId)}`, {
          title: v.title,
          lang: v.lang,
          contentId: paperId,
          published: publish === null ? assignment.published : publish,
          type: v.type ?? assignment.type,
          dueAt: v.type === 'homework' && v.dueAt ? v.dueAt.unix() : null,
          settings: { monitor: !!v.monitor, fullscreen: !!v.fullscreen, timeLimitMin: Number(v.timeLimitMin) || 0 },
          schedule: { enabled: !!v.scheduleEnabled, opensAt: v.opensAt ? v.opensAt.unix() : null, closesAt: v.closesAt ? v.closesAt.unix() : null },
          grading: { showPercent: !!v.showPercent, gradesEnabled: !!v.gradesEnabled, grades, latePenaltyPct: Number(v.latePenaltyPct) || 0 },
          codes,
          generate,
          roster: data.rosterOptions === null ? undefined : { mode: roster.mode, class: roster.class, students: roster.students },
        }),
      publish === true ? t('Assignment published.') : publish === false && assignment.published ? t('Assignment unpublished.') : t('Assignment saved.'),
    );
    setSaving(false);
    if (r.ok) {
      await reload();
      refreshNav();
    }
  };

  const tag = (
    <StatusDot color={assignment.published ? '#52c41a' : '#bfbfbf'}>
      <span style={{ fontSize: 14, fontWeight: 400 }}>{assignment.published ? t('Published') : t('Draft')}</span>
    </StatusDot>
  );
  const headTag = (
    <Space size={12}>
      <Tag>{typeLabel(assignment.type)}</Tag>
      {tag}
      {assignment.published && assignment.schedule.state === 'before' && <Tag color="gold">{t('Opens {time}', { time: dayjs.unix(assignment.schedule.opensAt ?? 0).format('D. M. HH:mm') })}</Tag>}
      {assignment.published && assignment.schedule.state === 'after' && <Tag>{t('Closed by schedule')}</Tag>}
    </Space>
  );

  const checklist = [
    { ok: paperChosen, title: t('Paper chosen'), detail: chosenPaper ? t('{v} variants, {p} points each', { v: chosenPaper.variants.length, p: String(chosenPaper.variants[0]?.points ?? 0).replace('.', ',') }) : t('Choose a paper first') },
    { ok: paperChosen && variantKeys.every((k) => (codes[k] ?? '').length >= 4), title: t('Codes set'), detail: t('One for each variant') },
    ...(type === 'homework' ? [{ ok: dueOk, title: t('Due date set'), detail: t('Students can still hand in later, marked as late') }] : []),
    { ok: rosterOk, title: t('Students chosen'), detail: roster.mode === 'class' ? t('{n} from {c}', { n: roster.students.length, c: data.rosterOptions?.find((c) => c.slug === roster.class)?.title ?? '' }) : t('Anyone with the code can take it') },
  ];
  const canPublish = checklist.every((c) => c.ok);

  return (
    <>
      <Keys map={{ save: tab !== 'results' && !saving ? () => void save(null) : undefined }} />
      <PageHeader
        backDisabled={dirty}
        crumbs={[{ title: t('Assignments'), to: '/newadmin/assignments' }, { title: assignment.title }]}
        title={assignment.title}
        tag={headTag}
        extra={
          <Space wrap>
            {tab === 'results' ? (
              <>
                {assignment.type === 'exam' && assignment.timeLimitMin > 0 && assignment.published && (
                  <Button icon={<ClockCircleOutlined />} onClick={() => setExtraOpen(true)}>{t('Extra time')}</Button>
                )}
                <Button icon={<DownloadOutlined />} onClick={() => setExportOpen(true)}>{t('Export results')}</Button>
                {assignment.published ? <Button danger loading={saving} onClick={() => save(false)}>{t('Unpublish')}</Button> : null}
              </>
            ) : (
              <>
                <Button icon={<FullscreenOutlined />} onClick={() => setSharing(true)} disabled={assignment.variantKeys.length === 0}>
                  {t('Show for students')}
                </Button>
                <Dropdown
                  trigger={['click']}
                  menu={{
                    items: [
                      { key: 'results', label: t('Open results'), onClick: () => setParams({ tab: 'results' }) },
                      ...(assignment.published ? [{ key: 'unpublish', label: t('Unpublish'), onClick: () => save(false) }] : []),
                      { key: 'del', label: t('Delete assignment…'), danger: true, onClick: () => setRemoving(true) },
                    ],
                  }}
                >
                  <Button>
                    {t('More')} <DownOutlined />
                  </Button>
                </Dropdown>
                {dirty && <span style={{ color: '#faad14' }}>{t('Unsaved changes')}</span>}
                <Hint action="save">
                  <Button loading={saving} onClick={() => save(null)}>
                    {assignment.published ? t('Save') : t('Save draft')}
                  </Button>
                </Hint>
                {assignment.published ? (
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
          { key: 'results', label: <>{t('Results')}{assignment.toMark > 0 && <Badge count={assignment.toMark} style={{ marginInlineStart: 8 }} />}</> },
        ]}
        activeTab={tab}
        onTab={(k) => setParams({ tab: k })}
      />
      <Page>
        {tab === 'setup' && (
          <div className="assignment-grid">
            <Form form={form} layout="vertical" onValuesChange={() => setDirty(true)} component={false}>
              <Space direction="vertical" size={16} style={{ width: '100%' }}>
                <Card title={t('Basics')}>
                  <div className="assignment-basics">
                    <Form.Item name="title" label={t('Title')} rules={[{ required: true, whitespace: true }]}>
                      <Input />
                    </Form.Item>
                    <Form.Item name="lang" label={t('Assignment language')} extra={t('What students see during the assignment.')}>
                      <Select options={data.languages.map((l) => ({ value: l.code, label: l.name }))} />
                    </Form.Item>
                  </div>
                  <Form.Item name="type" label={t('Type')} extra={locked ? t('Locked: students have already submitted.') : undefined}>
                    <Radio.Group disabled={locked} optionType="button" buttonStyle="solid" options={(['exam', 'classwork', 'homework'] as AssignmentType[]).map((v) => ({ value: v, label: typeLabel(v) }))} />
                  </Form.Item>
                  <Typography.Paragraph type="secondary" style={{ marginTop: -8 }}>
                    {type === 'exam' ? t('Timed and monitored. Students submit once.') : type === 'classwork' ? t('No time limit. Students can fill it out and come back to it until you unpublish it or force the submission.') : t('Has a due date instead of a time limit. Students can come back to it, and hand it in late (it is flagged).')}
                  </Typography.Paragraph>
                  {type === 'homework' && (
                    <Form.Item name="dueAt" label={t('Due date')} rules={[{ required: true, message: t('Set a due date before publishing homework.') }]}>
                      <DatePicker showTime={{ format: 'HH:mm' }} format="D. M. YYYY HH:mm" style={{ width: 240 }} />
                    </Form.Item>
                  )}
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
                  title={t('Assignment codes')}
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

                <Card title={t('Schedule')}>
                  <SettingRow name="scheduleEnabled" title={t('Open and close automatically')} help={t('Students can only start between these times, on top of being published. Turn it off and the assignment is open whenever it is published.')} />
                  <Form.Item noStyle shouldUpdate={(a, b) => a.scheduleEnabled !== b.scheduleEnabled}>
                    {({ getFieldValue }) =>
                      getFieldValue('scheduleEnabled') ? (
                        <Space wrap size={16} align="start">
                          <Form.Item name="opensAt" label={t('Opens')} style={{ margin: 0 }}>
                            <DatePicker showTime={{ format: 'HH:mm' }} format="D. M. YYYY HH:mm" style={{ width: 220 }} />
                          </Form.Item>
                          <Form.Item
                            name="closesAt"
                            label={t('Closes')}
                            dependencies={['opensAt']}
                            style={{ margin: 0 }}
                            rules={[({ getFieldValue: g }) => ({ validator: (_, v) => (!v || !g('opensAt') || v.isAfter(g('opensAt')) ? Promise.resolve() : Promise.reject(new Error(t('The closing time must be after the opening time.')))) })]}
                          >
                            <DatePicker showTime={{ format: 'HH:mm' }} format="D. M. YYYY HH:mm" style={{ width: 220 }} />
                          </Form.Item>
                        </Space>
                      ) : null
                    }
                  </Form.Item>
                  <Typography.Paragraph type="secondary" style={{ margin: '12px 0 0' }}>{t('Students who are already working can still finish and hand in after it closes.')}</Typography.Paragraph>
                </Card>

                <Card title={t('Marks and grades')}>
                  <SettingRow name="showPercent" title={t('Show the percentage while marking')} help={t('Next to the total in the marking screen.')} />
                  <SettingRow name="gradesEnabled" title={t('Show a grade')} help={t('Turns the percentage into a grade using the scale below. Shown in marking, results and exports.')} />
                  <Form.Item noStyle shouldUpdate={(a, b) => a.gradesEnabled !== b.gradesEnabled}>
                    {({ getFieldValue }) =>
                      getFieldValue('gradesEnabled') ? (
                        <div style={{ marginBottom: 16 }}>
                          <Typography.Text type="secondary">{t('A student gets a grade from this percentage upwards.')}</Typography.Text>
                          {grades.map((g, i) => (
                            <Space key={i} style={{ display: 'flex', marginTop: 8 }}>
                              <Input style={{ width: 80 }} maxLength={8} value={g.label} placeholder={t('Grade')} onChange={(e) => { setGrades(grades.map((x, j) => (j === i ? { ...x, label: e.target.value } : x))); setDirty(true); }} />
                              <InputNumber style={{ width: 110 }} min={0} max={100} addonAfter="%" value={g.min} onChange={(v) => { setGrades(grades.map((x, j) => (j === i ? { ...x, min: Number(v) || 0 } : x))); setDirty(true); }} />
                              <Button type="text" icon={<DeleteOutlined />} aria-label={t('Remove')} disabled={grades.length <= 1} onClick={() => { setGrades(grades.filter((_, j) => j !== i)); setDirty(true); }} />
                            </Space>
                          ))}
                          <Space style={{ marginTop: 8 }}>
                            <Button size="small" icon={<PlusOutlined />} onClick={() => { setGrades([...grades, { label: '', min: 0 }]); setDirty(true); }}>{t('Add grade')}</Button>
                            <Button size="small" type="link" onClick={() => { setGrades([{ label: '1', min: 90 }, { label: '2', min: 75 }, { label: '3', min: 60 }, { label: '4', min: 45 }, { label: '5', min: 0 }]); setDirty(true); }}>{t('Reset to 1–5')}</Button>
                          </Space>
                        </div>
                      ) : null
                    }
                  </Form.Item>
                  <div style={{ display: 'flex', alignItems: 'center', gap: 16, justifyContent: 'space-between' }}>
                    <div>
                      <div>{t('Late penalty (%)')}</div>
                      <Typography.Text type="secondary">{t('Late hand-ins show a suggested score with this percentage taken off, as a hint while marking. 0 turns it off.')}</Typography.Text>
                    </div>
                    <Form.Item name="latePenaltyPct" style={{ margin: 0 }}>
                      <InputNumber min={0} max={100} style={{ width: 96 }} />
                    </Form.Item>
                  </div>
                </Card>

                {type === 'exam' && <Card title={t('Conditions')}>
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
                </Card>}
              </Space>
            </Form>
            <Card title={t('Before you publish')} className="assignment-side" style={{ position: 'sticky', top: 8 }}>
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
                  {assignment.published ? t('This assignment is published: students can start with the codes above.') : t("This is a draft, so the codes don't work yet. Publish it when you want students to be able to start.")}
                </Typography.Paragraph>
                {!assignment.published && (
                  <Button type="primary" block disabled={!canPublish} loading={saving} onClick={() => save(true)}>
                    {t('Publish')}
                  </Button>
                )}
              </Space>
            </Card>
          </div>
        )}
        {tab === 'paper' && <PaperTab data={data} onChanged={reload} />}
        {tab === 'results' && <ResultsTab assignmentId={assignmentId} assignment={assignment} exportOpen={exportOpen} onExportClose={() => setExportOpen(false)} extraOpen={extraOpen} onExtraClose={() => { setExtraOpen(false); reload(); }} />}
      </Page>
      <ShareModal open={sharing} onClose={() => setSharing(false)} assignment={assignment} dirty={dirty} />
      <Modal
        open={removing}
        title={t('Delete assignment {name}?', { name: assignment.title })}
        okText={t('Delete assignment')}
        okButtonProps={{ danger: true }}
        cancelText={t('Cancel')}
        onCancel={() => setRemoving(false)}
        onOk={async () => {
          const r = await run(() => api.del(`assignments/${enc(assignmentId)}`), t('Assignment deleted.'));
          setRemoving(false);
          if (r.ok) {
            setDirty(false);
            refreshNav();
            navigate('/newadmin/assignments');
          }
        }}
      >
        {data.submissionCount > 0 ? t('This permanently deletes the assignment with its {n} submissions, marks and uploaded drawings. The paper stays. It cannot be undone.', { n: data.submissionCount }) : t('The paper stays in your library.')}
      </Modal>
    </>
  );
}

function ShareModal({ open, onClose, assignment, dirty }: { open: boolean; onClose: () => void; assignment: AssignmentData['assignment']; dirty: boolean }) {
  const { t, fmtDateTime } = useI18n();
  const url = `${window.location.origin}/`;
  const limit = assignment.settings.timeLimitMin;
  const big = { fontSize: 'clamp(28px, 5vw, 56px)', fontWeight: 600, lineHeight: 1.2, wordBreak: 'break-all' as const };
  const label = { color: 'var(--ant-color-text-tertiary)', fontSize: 16, marginBottom: 4 };
  return (
    <Modal open={open} onCancel={onClose} footer={null} width="min(1100px, 94vw)" centered title={assignment.title}>
      <Space direction="vertical" size={32} style={{ width: '100%', padding: '8px 0 16px' }}>
        {dirty && <Alert type="warning" showIcon message={t('You have unsaved changes. Save the assignment to show the saved codes and time limit.')} />}
        <div>
          <div style={label}>{t('Open this page')}</div>
          <div style={big}>{url}</div>
        </div>
        <div>
          <div style={label}>{assignment.type === 'homework' ? t('Due date') : t('Time limit')}</div>
          <div style={big}>
            {assignment.type === 'homework'
              ? (assignment.dueAt ? fmtDateTime(assignment.dueAt) : '—')
              : limit > 0 && assignment.type === 'exam' ? t('{n} minutes', { n: limit }) : t('No time limit')}
          </div>
        </div>
        <div>
          <div style={label}>{assignment.variantKeys.length > 1 ? t('Codes') : t('Code')}</div>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(260px, 1fr))', gap: 24 }}>
            {assignment.variantKeys.map((k) => (
              <div key={k}>
                {assignment.variantKeys.length > 1 && <div style={{ fontSize: 18 }}>{t('Variant')} {k}</div>}
                <div style={{ ...big, fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace', letterSpacing: '0.04em' }}>{assignment.codesByVariant[k] || '—'}</div>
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

function PaperTab({ data, onChanged }: { data: AssignmentData; onChanged: () => void }) {
  const { t } = useI18n();
  const run = useAction();
  const navigate = useNavigate();
  const [pick, setPick] = useState('');
  const [title, setTitle] = useState(data.assignment.title);
  const [kind, setKind] = useState<'written' | 'code' | 'essay'>('written');
  const p = data.paperDetail;
  if (!p) {
    return (
      <Card style={{ maxWidth: 720 }}>
        <Typography.Title level={5} style={{ marginTop: 0 }}>{t('This assignment has no paper yet')}</Typography.Title>
        <Typography.Paragraph type="secondary">{t('Pick a paper from your library, or start a new one.')}</Typography.Paragraph>
        <Space.Compact style={{ width: '100%', marginBottom: 24 }}>
          <Select style={{ width: '100%' }} placeholder={t('Choose a paper')} value={pick || undefined} onChange={setPick} options={data.papers.map((x) => ({ value: x.id, label: `${x.title} (${x.kind}, ${variantLabel(x)})` }))} />
          <Button type="primary" disabled={!pick} onClick={async () => { const r = await run(() => api.post(`assignments/${enc(data.assignment.id)}/paper`, { contentId: pick }), t('Paper chosen.')); if (r.ok) onChanged(); }}>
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
              const r = await run(() => api.post(`assignments/${enc(data.assignment.id)}/paper`, { title, kind }));
              if (r.ok) {
                await onChanged();
                navigate(`/newadmin/assignments/${enc(data.assignment.id)}?tab=paper`);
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
        <Typography.Paragraph type="secondary" style={{ margin: 0 }}>{t('The paper is shared: editing it changes every assignment that uses it.')}</Typography.Paragraph>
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
  lastSeenAt: number | null;
  late: boolean;
  overtimeSec: number | null;
  extraMinutes: number;
  unlocked: boolean;
  outdated: boolean;
  previousScore: number | null;
  deadlineAt: number | null;
  assigned: { id: string; name: string; class: string | null } | null;
  markedBy: { username: string; name: string } | null;
  hasDraft: boolean;
}
interface QuestionStat {
  id: string;
  type: string;
  text: string;
  points: number;
  answered: number;
  scored: number;
  unscored: number;
  full: number;
  avg: number | null;
  choices: { text: string; correct: boolean; count: number }[];
  commonWrong: { text: string; count: number }[];
}
interface VariantStats {
  variant: string;
  count: number;
  questions: QuestionStat[];
}
interface ResultsData {
  assignment: AssignmentSummary & { variantKeys: string[] };
  questionStats: VariantStats[];
  rows: ResultRow[];
  now: number;
  rosterOptions: RosterOption[] | null;
  notSubmitted: { id: string; name: string; state: 'none' | 'working' }[];
}

function ResultsTab({ assignmentId, assignment, exportOpen, onExportClose, extraOpen, onExtraClose }: { assignmentId: string; assignment: AssignmentSummary; exportOpen: boolean; onExportClose: () => void; extraOpen: boolean; onExtraClose: () => void }) {
  const { t, fmtTime } = useI18n();
  const navigate = useNavigate();
  const run = useAction();
  const { refreshNav } = useApp();
  const { message } = AntApp.useApp();
  const { data, loading, reload, updatedAt } = useLoad<ResultsData>(`assignments/${enc(assignmentId)}/results`, { pollMs: 10000 });
  const [filter, setFilter] = useState<'all' | 'submitted' | 'working' | 'marked'>('all');
  const [selected, setSelected] = useState<string[]>([]);
  const [assigning, setAssigning] = useState<ResultRow | null>(null);
  const [removing, setRemoving] = useState<ResultRow | null>(null);
  const [unlocking, setUnlocking] = useState<ResultRow | null>(null);
  const [bulkUnlocking, setBulkUnlocking] = useState(false);
  const [unlockMin, setUnlockMin] = useState(10);
  const [auto, setAuto] = useState<{ classes: { slug: string; title: string; count: number }[]; located: number; notFound: number } | null>(null);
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
  // Bulk accept only covers submissions waiting to be marked; drafts on already-marked ones are reviewed one by one.
  const draftCount = rows.filter((r) => r.hasDraft && r.status === 'submitted').length;
  const selectedDone = rows.filter((r) => selected.includes(r.id) && r.status !== 'working');
  const selectedMarked = rows.filter((r) => selected.includes(r.id) && r.status === 'marked');
  const selectedWorking = rows.filter((r) => selected.includes(r.id) && r.status === 'working');
  const shown = rows.filter((r) => filter === 'all' || r.status === filter);
  const order = { submitted: 0, working: 1, marked: 2 } as const;
  const sorted = [...shown].sort((a, b) => order[a.status] - order[b.status] || (a.submittedAt ?? 0) - (b.submittedAt ?? 0) || a.name.localeCompare(b.name));
  const ago = updatedAt ? Math.max(0, Math.round((Date.now() - updatedAt) / 1000)) : 0;
  // Working, but no sign of the browser for 10 minutes: show Idle instead.
  const nowSecs = (data?.now ?? Math.floor(Date.now() / 1000)) + ago;
  const isIdle = (r: ResultRow) => r.status === 'working' && r.lastSeenAt != null && nowSecs - r.lastSeenAt >= 600;
  const statusLabel = (s: string, r?: ResultRow) => (s === 'submitted' ? t('To mark') : s === 'working' ? (r && isIdle(r) ? t('Idle') : t('Working')) : t('Marked'));
  const statusColor = (s: string, r?: ResultRow) => (s === 'submitted' ? '#faad14' : s === 'working' ? (r && isIdle(r) ? '#8c8c8c' : '#1890ff') : '#52c41a');

  const markNext = () => {
    const first = rows.filter((r) => r.status === 'submitted').sort((a, b) => (a.submittedAt ?? 0) - (b.submittedAt ?? 0))[0];
    if (first) navigate(`/newadmin/assignments/${enc(assignmentId)}/marking/${enc(first.id)}`);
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
    { key: 'name', title: t('Student'), kind: 'text', render: (r) => <Link to={`/newadmin/assignments/${enc(assignmentId)}/marking/${enc(r.id)}`}>{r.name}</Link> },
    { key: 'variant', title: t('Variant'), kind: 'select', hidden: (data?.assignment.variantKeys.length ?? 1) < 2 && false },
    { key: 'status', title: t('Status'), kind: 'select', value: (r) => statusLabel(r.status, r), render: (r) => (
      <div>
        <StatusDot color={statusColor(r.status, r)}>{statusLabel(r.status, r)}</StatusDot>
        {r.status === 'marked' && r.markedBy && <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>{t('by {name}', { name: r.markedBy.name })}</div>}
        {r.late && <Tag color="orange" style={{ marginTop: 4 }}>{assignment.type === 'homework' ? t('Late') : t('Over time')}</Tag>}
        {r.unlocked && r.status === 'working' && <Tag style={{ marginTop: 4 }}>{t('Reopened')}</Tag>}
        {r.outdated && <Tag color="gold" style={{ marginTop: 4 }}>{t('Marks outdated')}</Tag>}
      </div>
    ) },
    {
      key: 'score',
      title: t('Score'),
      kind: 'number',
      value: (r) => r.score ?? -1,
      render: (r) => {
        if (r.status === 'working') return <span style={{ color: 'var(--ant-color-text-tertiary)' }}>{t('Not yet')}</span>;
        const pct = r.score != null ? pctOf(r.score, r.max) : null;
        const grade = gradeOf(assignment.grading, pct);
        return (
          <>
            {`${fmtScore(r.score)} / ${fmtScore(r.max)}${r.status === 'submitted' ? ' ' + t('auto') : ''}`}
            {pct != null && assignment.grading.showPercent && <span style={{ color: 'var(--ant-color-text-tertiary)' }}> · {fmtPct(pct)}</span>}
            {grade != null && <Tag color="blue" style={{ marginInlineStart: 8 }}>{grade}</Tag>}
          </>
        );
      },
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
              { key: 'open', label: r.status === 'working' ? t('Open') : t('Mark'), onClick: () => navigate(`/newadmin/assignments/${enc(assignmentId)}/marking/${enc(r.id)}`) },
              { key: 'assign', label: t('Assign to a student…'), disabled: r.status === 'working', onClick: () => setAssigning(r) },
              { key: 'unlock', label: t('Let them work on it again…'), disabled: r.status === 'working', onClick: () => { setUnlockMin(10); setUnlocking(r); } },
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
  if (variantCol) variantCol.hidden = (data?.assignment.variantKeys.length ?? 1) < 2;

  return (
    <Space direction="vertical" size={16} style={{ width: '100%' }}>
      <Keys map={{ mark: counts.submitted > 0 ? markNext : undefined }} />
      <div style={{ display: 'flex', justifyContent: 'flex-end', alignItems: 'center', gap: 12, flexWrap: 'wrap' }}>
        {draftCount > 0 && (
          <Button
            onClick={() =>
              Modal.confirm({
                title: t('Accept Claude’s marks for {n} submissions?', { n: draftCount }),
                content: t('Each attempt is marked with the scores and comment Claude staged. A draft that leaves a question unscored is skipped. Review them first if you are unsure.'),
                okText: t('Accept and mark'),
                cancelText: t('Cancel'),
                onOk: async () => {
                  const r = await run<{ accepted: number; skipped: number }>(() => api.post(`assignments/${enc(assignmentId)}/claude-drafts/accept`, {}));
                  if (!r.ok || !r.data) return;
                  if (r.data.skipped > 0) message.warning(t('Marked {a}, skipped {n} with unscored questions.', { a: r.data.accepted, n: r.data.skipped }));
                  else message.success(t('Marked {a}.', { a: r.data.accepted }));
                  reload();
                  refreshNav();
                },
              })
            }
          >
            {t('Accept Claude’s marks ({n})', { n: draftCount })}
          </Button>
        )}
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
              <p>{t('Nothing here yet. Submissions appear as students start the assignment.')}</p>
            </div>
          }
        />
      </Card>
      <NotSubmitted students={data?.notSubmitted ?? []} />
      <QuestionAnalytics stats={data?.questionStats ?? []} />
      <ExportModal open={exportOpen} onClose={onExportClose} assignmentId={assignmentId} gradesEnabled={assignment.grading.gradesEnabled} multiVariant={(data?.assignment.variantKeys.length ?? 1) > 1} />
      <AssignModal
        assignmentId={assignmentId}
        row={assigning}
        options={data?.rosterOptions ?? null}
        assignmentRosterClass={data?.assignment.rosterClass ?? null}
        onClose={() => setAssigning(null)}
        onDone={() => {
          setAssigning(null);
          reload();
        }}
      />
      <Modal
        open={!!unlocking || bulkUnlocking}
        title={bulkUnlocking ? t('Additional work for {n} students?', { n: selectedDone.length }) : t('Let {name} work on it again?', { name: unlocking?.name ?? '' })}
        okText={t('Unlock')}
        cancelText={t('Cancel')}
        onCancel={() => { setUnlocking(null); setBulkUnlocking(false); }}
        onOk={async () => {
          if (bulkUnlocking) {
            const r = await run(() => api.post(`assignments/${enc(assignmentId)}/submissions/bulk-unlock`, { sids: selectedDone.map((x) => x.id), minutes: unlockMin, outdate: true }), t('Unlocked: it shows as being worked on again.'));
            setBulkUnlocking(false);
            if (r.ok) {
              setSelected([]);
              reload();
              refreshNav();
            }
            return;
          }
          if (!unlocking) return;
          const r = await run(() => api.post(`assignments/${enc(assignmentId)}/submissions/${enc(unlocking.id)}/unlock`, { minutes: unlockMin }), t('Unlocked: it shows as being worked on again.'));
          setUnlocking(null);
          if (r.ok) {
            reload();
            refreshNav();
          }
        }}
      >
        <Space direction="vertical" size={12} style={{ width: '100%' }}>
          <span>{t('Their answers are kept and it shows as working again. Marks are recalculated when they hand it in again.')}</span>
          {assignment.type === 'exam' && assignment.timeLimitMin > 0 && (
            <span>
              {t('Time they get from now')}: <InputNumber min={1} max={600} value={unlockMin} onChange={(v) => setUnlockMin(Number(v) || 10)} style={{ width: 90 }} /> {t('min')}
            </span>
          )}
        </Space>
      </Modal>
      <ExtraTimeModal open={extraOpen} onClose={onExtraClose} assignmentId={assignmentId} assignment={assignment} rows={rows} now={data?.now ?? Math.floor(Date.now() / 1000)} reload={reload} />
      <Modal
        open={!!removing}
        title={t('Remove {name}’s attempt?', { name: removing?.name ?? '' })}
        okText={t('Remove attempt')}
        okButtonProps={{ danger: true }}
        cancelText={t('Cancel')}
        onCancel={() => setRemoving(null)}
        onOk={async () => {
          if (!removing) return;
          const r = await run(() => api.del(`assignments/${enc(assignmentId)}/submissions/${enc(removing.id)}`), t('Attempt removed.'));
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
                onCancel={() => setAuto(null)}
        onOk={async () => {
          const r = await run<{ assigned: number; notFound: number }>(() => api.post(`assignments/${enc(assignmentId)}/submissions/auto-assign`, { sids: selected, confirm: true }));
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
            <Typography.Text type="secondary">{t('Found {a} students by name, {n} could not be located. Their attempts will be added to the students\u2019 records.', { a: auto.located, n: auto.notFound })}</Typography.Text>
            {auto.classes.map((c) => (
              <div key={c.slug}>
                {c.title} ({c.count})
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
          <Dropdown
            trigger={['click']}
            menu={{
              items: [
                { key: 'force', label: t('Force submit'), disabled: selectedWorking.length === 0 },
                { key: 'additional', label: t('Additional work'), disabled: selectedDone.length === 0 },
                { key: 'unmark', label: t('Remove marked status'), disabled: selectedMarked.length === 0 },
              ],
              onClick: ({ key }) => {
                if (key === 'additional') {
                  setUnlockMin(10);
                  setBulkUnlocking(true);
                } else if (key === 'unmark') {
                  Modal.confirm({
                    title: t('Remove the marked status of {n} submissions?', { n: selectedMarked.length }),
                    content: t('The marks are kept. The submissions go back to the marking queue.'),
                    okText: t('Remove marked status'),
                    cancelText: t('Cancel'),
                    onOk: async () => {
                      const r = await run(() => api.post(`assignments/${enc(assignmentId)}/submissions/bulk-unmark`, { sids: selectedMarked.map((x) => x.id) }), t('Marked status removed.'));
                      if (r.ok) {
                        setSelected([]);
                        reload();
                        refreshNav();
                      }
                    },
                  });
                } else if (key === 'force') {
                  Modal.confirm({
                    title: t('Force submit {n} working students?', { n: selectedWorking.length }),
                    content: t('Their autosaved work is submitted now. They cannot continue the assignment.'),
                    okText: t('Force submit'),
                    cancelText: t('Cancel'),
                    okButtonProps: { danger: true },
                    onOk: async () => {
                      const r = await run(() => api.post(`assignments/${enc(assignmentId)}/submissions/force-submit`, { sids: selectedWorking.map((x) => x.id) }), t('Submitted.'));
                      if (r.ok) {
                        setSelected([]);
                        reload();
                        refreshNav();
                      }
                    },
                  });
                }
              },
            }}
          >
            <Button>{t('Change status')} <DownOutlined /></Button>
          </Dropdown>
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
                  const r = await run(() => api.post(`assignments/${enc(assignmentId)}/submissions/bulk-delete`, { sids: selected }), t('Attempt removed.'));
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
              const r = await run<{ classes: { slug: string; title: string; count: number }[]; located: number; notFound: number }>(() => api.post(`assignments/${enc(assignmentId)}/submissions/auto-assign`, { sids: selected }));
              if (!r.ok || !r.data) return;
              if (r.data.classes.length === 0) {
                message.warning(t('Auto-assigned {a}, could not locate {n}.', { a: 0, n: r.data.notFound }));
                return;
              }
              setAuto(r.data);
            }}
          >
            {t('Auto-assign')}
          </Button>
          <form ref={formRef} method="post" action={`/newadmin/api/assignments/${enc(assignmentId)}/submissions/export`} target="_blank" style={{ margin: 0 }}>
            <input type="hidden" name="csrf_token" value={getCsrf()} />
            {selected.map((s) => (
              <input key={s} type="hidden" name="sids[]" value={s} />
            ))}
            <Button icon={<ExportOutlined />} htmlType="submit">{t('Export {n}', { n: selected.length })}</Button>
          </form>
          <Hint action="mark">
            <Button type="primary" onClick={markNext} disabled={counts.submitted === 0}>
              {t('Mark next')}
            </Button>
          </Hint>
        </div>
      )}
    </Space>
  );
}

function QuestionAnalytics({ stats }: { stats: VariantStats[] }) {
  const { t } = useI18n();
  const shown = stats.filter((v) => v.count > 0);
  if (!shown.length) return null;
  return (
    <Card title={t('How the questions went')}>
      <Space direction="vertical" size={16} style={{ width: '100%' }}>
        {shown.map((v) => (
          <div key={v.variant}>
            {stats.length > 1 && <Typography.Title level={5}>{t('Variant')} {v.variant} · {t('{n} submissions', { n: v.count })}</Typography.Title>}
            <Table<QuestionStat>
              size="small"
              pagination={false}
              rowKey={(q) => q.id}
              dataSource={v.questions}
              scroll={{ x: true }}
              columns={[
                { title: '#', width: 40, render: (_: unknown, __: QuestionStat, i: number) => i + 1 },
                { title: t('Question'), dataIndex: 'text', render: (x: string) => x || '—' },
                {
                  title: t('Average'),
                  width: 220,
                  render: (_: unknown, q: QuestionStat) =>
                    q.avg == null || q.points <= 0 ? (
                      <span style={{ opacity: 0.6 }}>{q.scored === 0 ? t('Not marked yet') : `${fmtScore(q.avg)}`}</span>
                    ) : (
                      <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                        <Progress percent={Math.round((q.avg / q.points) * 100)} size="small" style={{ margin: 0, minWidth: 110 }} status="normal" />
                        <span style={{ whiteSpace: 'nowrap' }}>{fmtScore(q.avg)} / {fmtScore(q.points)}</span>
                      </div>
                    ),
                },
                { title: t('Blank'), width: 70, align: 'right' as const, render: (_: unknown, q: QuestionStat) => v.count - q.answered },
                { title: t('Unmarked'), width: 90, align: 'right' as const, render: (_: unknown, q: QuestionStat) => q.unscored },
                {
                  title: t('Most common answers'),
                  render: (_: unknown, q: QuestionStat) =>
                    q.choices.length ? (
                      <div>
                        {q.choices.map((c, i) => (
                          <div key={i} style={{ fontSize: 12 }}>
                            <Tag color={c.correct ? 'green' : undefined} style={{ marginInlineEnd: 6 }}>{c.count}×</Tag>
                            {c.text}
                          </div>
                        ))}
                      </div>
                    ) : q.commonWrong.length ? (
                      <div>
                        {q.commonWrong.map((c, i) => (
                          <div key={i} style={{ fontSize: 12 }}>
                            <Tag color="red" style={{ marginInlineEnd: 6 }}>{c.count}×</Tag>
                            {c.text}
                          </div>
                        ))}
                      </div>
                    ) : (
                      '—'
                    ),
                },
              ]}
            />
          </div>
        ))}
      </Space>
    </Card>
  );
}

function NotSubmitted({ students }: { students: { id: string; name: string; state: 'none' | 'working' }[] }) {
  const { t } = useI18n();
  const { message } = AntApp.useApp();
  if (students.length === 0) return null;
  const none = students.filter((s) => s.state === 'none').length;
  return (
    <Card
      title={t('Not handed in yet ({n})', { n: students.length })}
      extra={
        <Button
          icon={<CopyOutlined />}
          onClick={async () => {
            await copyText(students.map((s) => s.name).join('\n'));
            message.success(t('Names copied.'));
          }}
        >
          {t('Copy names')}
        </Button>
      }
    >
      <Typography.Paragraph type="secondary" style={{ marginTop: 0 }}>
        {t('Students on the roster without a handed-in attempt: {a} have not started, {b} are still working.', { a: none, b: students.length - none })}
      </Typography.Paragraph>
      <Space size={[8, 8]} wrap>
        {students.map((s) => (
          <Tag key={s.id} color={s.state === 'working' ? 'blue' : undefined}>
            {s.name}
            {s.state === 'working' ? ` · ${t('Working')}` : ''}
          </Tag>
        ))}
      </Space>
    </Card>
  );
}

function ExportModal({ open, onClose, assignmentId, gradesEnabled, multiVariant }: { open: boolean; onClose: () => void; assignmentId: string; gradesEnabled: boolean; multiVariant: boolean }) {
  const { t } = useI18n();
  const formRef = useRef<HTMLFormElement>(null);
  const [o, setO] = useState({ scope: 'finished', delimiter: 'semicolon', perQuestion: false, percent: true, grade: true, late: false, comment: false });
  void multiVariant;
  const set = (k: keyof typeof o, v: string | boolean) => setO((x) => ({ ...x, [k]: v }));
  return (
    <Modal
      open={open}
      title={t('Export results')}
      okText={t('Download CSV')}
      okButtonProps={{ icon: <DownloadOutlined /> }}
      cancelText={t('Cancel')}
      onCancel={onClose}
      onOk={() => {
        formRef.current?.submit();
        onClose();
      }}
    >
      <form ref={formRef} method="post" action={`/newadmin/api/assignments/${enc(assignmentId)}/results/export`} target="_blank" style={{ margin: 0 }}>
        <input type="hidden" name="csrf_token" value={getCsrf()} />
        <input type="hidden" name="scope" value={o.scope} />
        <input type="hidden" name="delimiter" value={o.delimiter} />
        {(['perQuestion', 'percent', 'grade', 'late', 'comment'] as const).map((k) => (
          <input key={k} type="hidden" name={k} value={o[k] ? '1' : '0'} />
        ))}
      </form>
      <Space direction="vertical" size={16} style={{ width: '100%' }}>
        <div>
          <div style={{ marginBottom: 4 }}>{t('Which attempts')}</div>
          <Radio.Group value={o.scope} onChange={(e) => set('scope', e.target.value)} optionType="button" options={[
            { value: 'marked', label: t('Marked only') },
            { value: 'finished', label: t('Handed in') },
            { value: 'all', label: t('Everyone, also working') },
          ]} />
        </div>
        <div>
          <div style={{ marginBottom: 4 }}>{t('Columns')}</div>
          <Space direction="vertical" size={4}>
            <Checkbox checked={o.percent} onChange={(e) => set('percent', e.target.checked)}>{t('Percentage')}</Checkbox>
            <Checkbox checked={o.grade && gradesEnabled} disabled={!gradesEnabled} onChange={(e) => set('grade', e.target.checked)}>
              {t('Grade')} {!gradesEnabled && <Typography.Text type="secondary">({t('turn on grades in Setup')})</Typography.Text>}
            </Checkbox>
            <Checkbox checked={o.perQuestion} onChange={(e) => set('perQuestion', e.target.checked)}>{t('Score of every question')}</Checkbox>
            <Checkbox checked={o.late} onChange={(e) => set('late', e.target.checked)}>{t('Late flag')}</Checkbox>
            <Checkbox checked={o.comment} onChange={(e) => set('comment', e.target.checked)}>{t('Your comment')}</Checkbox>
          </Space>
        </div>
        <div>
          <div style={{ marginBottom: 4 }}>{t('Separator')}</div>
          <Radio.Group value={o.delimiter} onChange={(e) => set('delimiter', e.target.value)} optionType="button" options={[
            { value: 'semicolon', label: t('Semicolon (Czech Excel)') },
            { value: 'comma', label: t('Comma') },
            { value: 'tab', label: t('Tab') },
          ]} />
        </div>
      </Space>
    </Modal>
  );
}

function ExtraTimeModal({ open, onClose, assignmentId, assignment, rows, now, reload }: { open: boolean; onClose: () => void; assignmentId: string; assignment: AssignmentSummary; rows: ResultRow[]; now: number; reload: () => void }) {
  const { t } = useI18n();
  const run = useAction();
  const [all, setAll] = useState(5);
  const [per, setPer] = useState<Record<string, number>>({});
  const [total, setTotal] = useState(assignment.extraMinutes);
  const [tick, setTick] = useState(0);
  useEffect(() => setTotal(assignment.extraMinutes), [assignment.extraMinutes]);
  useEffect(() => {
    if (!open) return;
    const id = window.setInterval(() => setTick((n) => n + 1), 1000);
    return () => window.clearInterval(id);
  }, [open]);
  const t0 = useRef(Date.now());
  useEffect(() => { t0.current = Date.now(); }, [now]);
  void tick;
  const working = rows.filter((r) => r.status === 'working');
  const nowSec = now + (Date.now() - t0.current) / 1000;
  const left = (r: ResultRow) => (r.deadlineAt ? Math.round(r.deadlineAt - nowSec) : null);
  const addAll = async (minutes: number) => {
    const r = await run<{ extraMinutes: number }>(() => api.post(`assignments/${enc(assignmentId)}/extra-time`, { minutes }), minutes >= 0 ? t('Extra time added for everyone.') : t('Extra time reduced.'));
    if (r.ok && r.data) { setTotal(r.data.extraMinutes); reload(); }
  };
  const addOne = async (r: ResultRow) => {
    const minutes = per[r.id] ?? 5;
    const res = await run(() => api.post(`assignments/${enc(assignmentId)}/submissions/${enc(r.id)}/extra-time`, { minutes }), t('Extra time added.'));
    if (res.ok) reload();
  };
  return (
    <Modal open={open} onCancel={onClose} footer={<Button onClick={onClose}>{t('Close')}</Button>} title={t('Extra time')} width={640} destroyOnClose>
      <Space direction="vertical" size={16} style={{ width: '100%' }}>
        <Typography.Paragraph type="secondary" style={{ margin: 0 }}>
          {t('Students are not interrupted: their timers check for extra time once a minute, and again when the time runs out.')}
        </Typography.Paragraph>
        <Card size="small" title={t('Everyone')}>
          <Space wrap>
            <InputNumber min={1} max={600} value={all} onChange={(v) => setAll(Number(v) || 1)} addonAfter={t('min')} style={{ width: 130 }} />
            <Button type="primary" onClick={() => addAll(all)}>{t('Add to everyone')}</Button>
            <Button disabled={total === 0} onClick={() => addAll(-all)}>{t('Take back')}</Button>
          </Space>
          <div style={{ marginTop: 8, color: 'var(--ant-color-text-tertiary)' }}>
            {t('Time limit {n} min', { n: assignment.timeLimitMin })} {total > 0 ? `+ ${total} ${t('min')}` : ''}
          </div>
        </Card>
        <Card size="small" title={t('Individual students who are working now')}>
          {working.length === 0 ? (
            <Typography.Text type="secondary">{t('Nobody is working on this assignment right now.')}</Typography.Text>
          ) : (
            <Space direction="vertical" style={{ width: '100%' }} size={8}>
              {working.map((r) => {
                const l = left(r);
                return (
                  <div key={r.id} style={{ display: 'flex', alignItems: 'center', gap: 12, justifyContent: 'space-between', flexWrap: 'wrap' }}>
                    <div>
                      <div>{r.name}</div>
                      <div style={{ fontSize: 12, color: 'var(--ant-color-text-tertiary)' }}>
                        {l === null ? '' : l > 0 ? t('{n} left', { n: fmtClock(l) }) : t('Time is up')}
                        {r.extraMinutes > 0 ? ` · +${r.extraMinutes} ${t('min')}` : ''}
                      </div>
                    </div>
                    <Space>
                      <InputNumber min={1} max={600} value={per[r.id] ?? 5} onChange={(v) => setPer({ ...per, [r.id]: Number(v) || 1 })} addonAfter={t('min')} style={{ width: 130 }} />
                      <Button onClick={() => addOne(r)}>{t('Add')}</Button>
                    </Space>
                  </div>
                );
              })}
            </Space>
          )}
        </Card>
      </Space>
    </Modal>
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
  assignmentId,
  row,
  options,
  assignmentRosterClass,
  onClose,
  onDone,
}: {
  assignmentId: string;
  row: { id: string; name: string; assigned: { id: string; name: string; class: string | null } | null } | null;
  options: RosterOption[] | null;
  assignmentRosterClass: string | null;
  onClose: () => void;
  onDone: () => void;
}) {
  const { t } = useI18n();
  const run = useAction();
  const [cls, setCls] = useState('');
  const [student, setStudent] = useState('');
  // Initialise once per opening (per submission), not on every re-render or
  // options refresh, otherwise the user's class choice gets reset.
  const initedFor = useRef<string | null>(null);
  const rowId = row?.id ?? null;
  useEffect(() => {
    if (!rowId) {
      initedFor.current = null;
      return;
    }
    if (!row || !options || initedFor.current === rowId) return;
    initedFor.current = rowId;
    setCls(row.assigned?.class ?? assignmentRosterClass ?? options[0]?.slug ?? '');
    setStudent(row.assigned?.id ?? '');
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [rowId, options]);
  const opt = options?.find((o) => o.slug === cls);
  return (
    <Modal
      open={!!row}
      title={t('Assign to a class student')}
      okText={t('Assign')}
      okButtonProps={{ disabled: !cls || !student }}
      cancelText={t('Cancel')}
      onCancel={onClose}
      footer={(_, { OkBtn, CancelBtn }) => (
        <div style={{ display: 'flex', justifyContent: 'space-between' }}>
          {row?.assigned ? (
            <Button
              danger
              onClick={async () => {
                if (!row) return;
                const r = await run(() => api.post(`assignments/${enc(assignmentId)}/submissions/${enc(row.id)}/assign`, { student: '' }), t('Detached from the student.'));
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
        const r = await run(() => api.post(`assignments/${enc(assignmentId)}/submissions/${enc(row.id)}/assign`, { class: cls, student }), t('Assigned to the student.'));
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
          <Select style={{ width: '100%' }} value={cls || undefined} options={options.map((o) => ({ value: o.slug, label: o.title }))} onChange={(v) => { setCls(v); setStudent(''); }} />
          <div>{t('Student')}</div>
          <Select showSearch optionFilterProp="label" style={{ width: '100%' }} value={student || undefined} options={(opt?.students ?? []).map((s) => ({ value: s.id, label: s.name }))} onChange={setStudent} />
        </Space>
      )}
    </Modal>
  );
}

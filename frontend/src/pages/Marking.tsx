import { Alert, Button, Card, Input, InputNumber, Segmented, Select, Space, Spin, Switch, Tag, Typography } from 'antd';
import { ArrowLeftOutlined, CheckOutlined, CopyOutlined, CheckCircleOutlined, CloseCircleOutlined, EyeOutlined, FlagOutlined, CommentOutlined } from '@ant-design/icons';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { api, enc, type Grading, type Question, type RosterOption } from '../api';
import { useApp } from '../app-context';
import { useI18n } from '../i18n';
import { useAction, useBeforeUnload, useIsMobile, useLoad } from '../hooks';
import { highlightPython } from '../highlight';
import { fmtClock, fmtDuration, fmtPct, fmtScore, gradeOf, pctOf } from '../util';
import { AssignModal } from './Assignment';
import { updatePrefs, usePrefsStore } from '../prefs';
import { App as AntApp } from 'antd';
import { Hint, Keys } from '../hotkeys';

interface MarkData {
  assignment: { id: string; title: string; variantKeys: string[]; kind: string; type: string; grading: Grading };
  questions: Question[];
  maxScore: number;
  submission: {
    id: string;
    firstName: string;
    lastName: string;
    variant: string | null;
    status: 'working' | 'submitted' | 'marked';
    startedAt: number | null;
    submittedAt: number | null;
    durationSec: number | null;
    late: boolean;
    overtimeSec: number | null;
    answers: Record<string, any>;
    scores: Record<string, number | null>;
    autoScores: Record<string, number | null>;
    comment: string;
    qComments: Record<string, string>;
    events: { at: number; label: string; flagged: boolean }[];
    flags: { count: number; awaySec: number };
    assigned: { id: string; name: string; class: string | null } | null;
    markedBy: { username: string; name: string } | null;
    markedAt: number | null;
    total: number;
    outdated: boolean;
    previousScores: Record<string, number | null> | null;
    previousTotal: number | null;
  };
  liveDraft: Record<string, { code: string; at: number }>;
  queue: { id: string; name: string; variant: string | null; submittedAt: number | null; flagged: boolean; hasDraft?: boolean }[];
  claudeDraft: { scores: Record<string, number>; comment: string; rationale: Record<string, string>; qComments?: Record<string, string>; createdAt: number; onMarked?: boolean } | null;
  queuePosition: number | null;
  rosterOptions: RosterOption[] | null;
  filesBase: string;
}

export function MarkingPage() {
  const { assignmentId = '', sid = '' } = useParams();
  const { t, fmtTime, fmtDate } = useI18n();
  const navigate = useNavigate();
  const run = useAction();
  const { refreshNav } = useApp();
  const { message, modal } = AntApp.useApp();
  const mobile = useIsMobile();
  const { data, error, reload } = useLoad<MarkData>(`assignments/${enc(assignmentId)}/submissions/${enc(sid)}`);
  const [scores, setScores] = useState<Record<string, string>>({});
  const [comment, setComment] = useState('');
  const [qComments, setQComments] = useState<Record<string, string>>({});
  const [openC, setOpenC] = useState<Record<string, boolean>>({}); // task comment fields the teacher opened
  const [dirty, setDirty] = useState(false);
  const [saving, setSaving] = useState(false);
  const [assign, setAssign] = useState(false);
  const firstInput = useRef<any>(null);
  useBeforeUnload(dirty);
  // "By question": mark one question for every student in turn. The switch is remembered on the server.
  const [params, setParams] = useSearchParams();
  const byQuestion = !!usePrefsStore().markingByQuestion;
  const setByQuestion = (on: boolean) => updatePrefs({ markingByQuestion: on });
  const qParam = params.get('q');

  useEffect(() => {
    if (!data) return;
    const s: Record<string, string> = {};
    for (const q of data.questions) {
      const v = data.submission.scores[q.id as string];
      s[q.id as string] = v == null ? '' : String(v);
    }
    setScores(s);
    setComment(data.submission.comment);
    setQComments({ ...(data.submission.qComments ?? {}) });
    setOpenC({});
    setDirty(false);
  }, [data]);

  const total = useMemo(() => Object.values(scores).reduce((sum, v) => (v !== '' && !isNaN(Number(v.replace(',', '.'))) ? sum + Number(v.replace(',', '.')) : sum), 0), [scores]);
  const scored = Object.values(scores).filter((v) => v !== '' && !isNaN(Number(v.replace(',', '.')))).length;

  if (error) return <div style={{ padding: 24 }}><Alert type="error" showIcon message={error.message} action={<Link to={`/newadmin/assignments/${enc(assignmentId)}?tab=results`}>{t('Back to results')}</Link>} /></div>;
  if (!data) return <div style={{ padding: 48, textAlign: 'center' }}><Spin /></div>;

  const sub = data.submission;
  const working = sub.status === 'working';
  const name = `${sub.firstName} ${sub.lastName}`;
  const back = `/newadmin/assignments/${enc(assignmentId)}?tab=results`;
  const goto = (id: string) => navigate(`/newadmin/assignments/${enc(assignmentId)}/marking/${enc(id)}${byQuestion && qParam ? `?q=${enc(qParam)}` : ''}`);
  // The question being marked in by-question mode: the one in the URL, else the first that still needs a hand mark.
  const focusQ: Question | undefined = byQuestion
    ? data.questions.find((q) => q.id === qParam) ?? data.questions.find((q) => !Object.prototype.hasOwnProperty.call(sub.autoScores, q.id as string) || sub.autoScores[q.id as string] == null) ?? data.questions[0]
    : undefined;
  const pickQuestion = (id: string) => setParams({ q: id }, { replace: true });
  const pos = data.queuePosition;
  const prev = pos != null && pos > 0 ? data.queue[pos - 1].id : null;
  const next = pos != null ? (pos + 1 < data.queue.length ? data.queue[pos + 1].id : null) : data.queue[0]?.id ?? null;

  const confirmLeave = (to: () => void) => {
    if (!dirty) return to();
    modal.confirm({ title: t('Leave without saving?'), content: t('Your marks for this student have not been saved.'), okText: t('Leave'), okButtonProps: { danger: true }, cancelText: t('Keep marking'), onOk: to });
  };

  // By question: save, and finish the student (mark) once every question has a score; then on to the next one.
  const saveAndNext = async () => {
    const allScored = data.questions.every((q) => scores[q.id as string] !== '' && scores[q.id as string] != null);
    if (sub.status === 'submitted' && allScored) return save('mark');
    const ok = await save('save', true);
    if (!ok) return;
    if (next) goto(next);
    else message.info(t('That was the last student in the queue for this question.'));
  };

  const save = async (action: 'save' | 'mark' | 'unmark', quiet = false): Promise<boolean> => {
    setSaving(true);
    const r = await run(() => api.put<{ next: string | null }>(`assignments/${enc(assignmentId)}/submissions/${enc(sid)}`, { scores, comment, qComments, action }), quiet ? undefined : action === 'mark' ? t('Saved and marked.') : t('Saved.'));
    setSaving(false);
    if (!r.ok) return false;
    setDirty(false);
    refreshNav();
    if (quiet) return true;
    if (action === 'mark') {
      if (r.data.next) goto(r.data.next);
      else {
        message.success(t('All caught up. Nothing left to mark.'));
        navigate(back);
      }
    } else {
      reload();
    }
    return true;
  };

  const loadPrevious = () => {
    const prev = data.submission.previousScores;
    if (!prev) return;
    setScores((s) => {
      const next = { ...s };
      for (const [qid, v] of Object.entries(prev)) if (v != null) next[qid] = String(v);
      return next;
    });
    setDirty(true);
  };

  const loadDraft = () => {
    const d = data.claudeDraft;
    if (!d) return;
    setScores((s) => {
      const next = { ...s };
      for (const [qid, v] of Object.entries(d.scores)) next[qid] = String(v);
      return next;
    });
    if (d.comment) setComment(d.comment);
    const qc = Object.entries(d.qComments ?? {}).filter(([, v]) => v);
    if (qc.length) {
      setQComments((c) => ({ ...c, ...Object.fromEntries(qc) }));
      setOpenC((o) => ({ ...o, ...Object.fromEntries(qc.map(([k]) => [k, true])) }));
    }
    setDirty(true);
  };

  const discardDraft = async () => {
    const r = await run(() => api.del(`assignments/${enc(assignmentId)}/submissions/${enc(sid)}/claude-draft`), t('Discarded.'));
    if (r.ok) reload();
  };

  const setScore = (id: string, v: string) => {
    setScores((s) => ({ ...s, [id]: v }));
    setDirty(true);
  };

  const grading = data.assignment.grading;
  const pct = pctOf(total, data.maxScore);
  const grade = gradeOf(grading, pct);
  // Late penalty is a hint: take the percentage off the total, never off the saved marks.
  const penalized = Math.max(0, total * (1 - grading.latePenaltyPct / 100));
  const pctAfter = pctOf(penalized, data.maxScore);
  const gradeAfter = gradeOf(grading, pctAfter);

  return (
    <div style={{ minHeight: '100vh' }}>
      <Keys
        map={{
          back: () => confirmLeave(() => navigate(back)),
          prev: prev ? () => confirmLeave(() => goto(prev)) : undefined,
          next: next ? () => confirmLeave(() => goto(next)) : undefined,
          save: working || saving ? undefined : () => void save('save'),
          markdone: working || saving ? undefined : byQuestion ? () => void saveAndNext() : sub.status === 'marked' ? undefined : () => void save('mark'),
        }}
      />
      <div style={{ background: 'var(--ant-color-bg-container, #fff)', borderBottom: '1px solid var(--ant-color-split)', padding: '8px 16px', display: 'flex', alignItems: 'center', gap: 12, flexWrap: 'wrap', position: 'sticky', top: 0, zIndex: 10 }}>
        <Hint action="back">
          <Button type="text" icon={<ArrowLeftOutlined />} onClick={() => confirmLeave(() => navigate(back))}>
            {t('Results')}
          </Button>
        </Hint>
        <Typography.Text strong style={{ fontSize: 16 }}>{data.assignment.title}</Typography.Text>
        <div style={{ flex: 1 }} />
        <label style={{ display: 'inline-flex', alignItems: 'center', gap: 8, cursor: 'pointer' }} title={t('Mark one question for every student, then the next question.')}>
          <Switch size="small" checked={byQuestion} onChange={(on) => { setByQuestion(on); if (!on) setParams({}, { replace: true }); }} />
          {t('By question')}
        </label>
        {pos != null && <Typography.Text type="secondary">{t('{a} of {b} to mark', { a: pos + 1, b: data.queue.length })}</Typography.Text>}
        <Hint action="prev"><Button disabled={!prev} onClick={() => prev && confirmLeave(() => goto(prev))}>{t('Previous')}</Button></Hint>
        <Hint action="next"><Button disabled={!next} onClick={() => next && confirmLeave(() => goto(next))}>{t('Next')}</Button></Hint>
      </div>
      <div className="mark-layout" style={{ padding: mobile ? 12 : 16 }}>
        {!mobile && (
          <Card styles={{ body: { padding: 0 } }} style={{ position: 'sticky', top: 64, maxHeight: 'calc(100vh - 80px)', overflow: 'auto' }}>
            <div style={{ padding: 12 }}>
              <Select style={{ width: '100%' }} value="queue" options={[{ value: 'queue', label: `${t('To mark')} (${data.queue.length})` }]} />
            </div>
            {data.queue.length === 0 && <div style={{ padding: 16, color: 'var(--ant-color-text-tertiary)' }}>{t('Nothing is waiting to be marked.')}</div>}
            {data.queue.map((q) => (
              <div key={q.id} className={`student-list-item${q.id === sid ? ' active' : ''}`} onClick={() => q.id !== sid && confirmLeave(() => goto(q.id))} style={{ display: 'flex', justifyContent: 'space-between' }}>
                <div>
                  <div style={{ color: q.id === sid ? '#1890ff' : undefined }}>{q.name}</div>
                  <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>{[q.variant, fmtTime(q.submittedAt)].filter(Boolean).join(', ')}</div>
                </div>
                <span>
                  {q.hasDraft && <Tag color="purple" style={{ marginRight: 4 }}>{t('Claude draft')}</Tag>}
                  {q.flagged && <FlagOutlined style={{ color: '#faad14' }} />}
                </span>
              </div>
            ))}
          </Card>
        )}

        <Space direction="vertical" size={16} style={{ width: '100%', minWidth: 0 }}>
          <Card>
            <div style={{ display: 'flex', alignItems: 'center', gap: 12, flexWrap: 'wrap' }}>
              <Typography.Title level={4} style={{ margin: 0, fontWeight: 500 }}>
                {sub.assigned?.class ? <Link to={`/newadmin/classes/${enc(sub.assigned.class)}/students/${enc(sub.assigned.id)}`} className="hover-underline" style={{ color: 'inherit' }}>{name}</Link> : name}
              </Typography.Title>
              <span>
                <span style={{ display: 'inline-block', width: 6, height: 6, borderRadius: '50%', background: working ? '#1890ff' : sub.status === 'marked' ? '#52c41a' : '#faad14', marginRight: 8 }} />
                {working ? t('Still working') : sub.status === 'marked' ? t('Marked') : t('To mark')}
              </span>
              {sub.status === 'marked' && sub.markedBy && <Typography.Text type="secondary">{t('by {name}', { name: sub.markedBy.name })}</Typography.Text>}
              {data.assignment.variantKeys.length > 1 && sub.variant && <Tag>{t('Variant')} {sub.variant}</Tag>}
            </div>
            <div style={{ color: 'var(--ant-color-text-tertiary)', marginTop: 4 }}>
              {t('Started {time}', { time: fmtTime(sub.startedAt) })}
              {!working && ` · ${t('submitted {time}', { time: fmtTime(sub.submittedAt) })} · ${t('took {n}', { n: fmtDuration(sub.durationSec) })}`}
              {sub.late && <span style={{ color: '#ff4d4f' }}> · {(data.assignment.type === 'homework' ? t('Submitted {time} after the due date', { time: fmtClock(sub.overtimeSec ?? 0) }) : t('Submitted {time} after the time limit', { time: fmtClock(sub.overtimeSec ?? 0) }))}</span>}
            </div>
          </Card>

          {working && <Alert type="info" showIcon message={t('The student has not submitted yet; answers appear here once they do.')} />}

          {sub.outdated && (
            <Alert
              type="warning"
              showIcon
              message={working ? t('The recorded marks are outdated: the student is doing additional work.') : t('The recorded marks are outdated: the student did additional work after they were given.')}
              description={t('The earlier marks ({n} points) are kept for reference. Mark the submission again to make them current.', { n: fmtScore(sub.previousTotal) })}
              action={!working && <Button size="small" onClick={loadPrevious}>{t('Load earlier marks')}</Button>}
            />
          )}

          {!working && data.claudeDraft && (
            <Alert
              type="warning"
              showIcon
              message={data.claudeDraft.onMarked ? t('Claude suggested changes to the marks you already recorded') : t('Claude suggested marks for this student')}
              description={data.claudeDraft.onMarked ? t('The recorded marks stay as they are until you load the suggestion into the form, check it, and save it yourself.') : t('Nothing is recorded yet. Load the suggestion into the form, check it, and save it yourself.')}
              action={
                <Space>
                  <Button size="small" type="primary" onClick={loadDraft}>{t('Load into marks')}</Button>
                  <Button size="small" onClick={discardDraft}>{t('Discard')}</Button>
                </Space>
              }
            />
          )}

          {byQuestion && !working && focusQ && (
            <Card size="small">
              <Space direction="vertical" size={8} style={{ width: '100%' }}>
                <Typography.Text type="secondary">{t('Marking one question for every student in the queue. Students whose every question has a score are marked automatically.')}</Typography.Text>
                <Segmented
                  value={focusQ.id as string}
                  onChange={(v) => {
                    const go = () => pickQuestion(String(v));
                    if (!dirty) go();
                    else confirmLeave(go);
                  }}
                  options={data.questions.map((q, i) => ({ value: q.id as string, label: `${t('Q')}${i + 1}` }))}
                />
              </Space>
            </Card>
          )}
          {data.questions.map((q, i) => {
            const id = q.id as string;
            if (working && q.type !== 'code') return null;
            if (byQuestion && !working && q !== focusQ) return null;
            const auto = sub.autoScores[id];
            const hasAuto = Object.prototype.hasOwnProperty.call(sub.autoScores, id);
            return (
              <Card key={id}>
                <div style={{ display: 'flex', gap: 16, alignItems: 'flex-start', flexWrap: 'wrap' }}>
                  <div style={{ flex: 1, minWidth: 220 }}>
                    <div style={{ fontWeight: 500, marginBottom: 8 }}>{i + 1}. {q.text}</div>
                    <Answer q={q} answer={working ? undefined : sub.answers[id]} draft={working ? data.liveDraft[id] : undefined} filesBase={data.filesBase} />
                    {sub.outdated && sub.previousScores?.[id] != null && (
                      <div style={{ marginTop: 8, fontSize: 13, color: 'var(--ant-color-text-secondary)' }}>
                        <Tag color="orange">{t('Earlier mark')}: {fmtScore(sub.previousScores[id])} / {fmtScore(q.points)}</Tag>
                      </div>
                    )}
                    {!working && data.claudeDraft && data.claudeDraft.scores[id] != null && (
                      <div style={{ marginTop: 8, fontSize: 13, color: 'var(--ant-color-text-secondary)' }}>
                        <Tag color="purple">Claude: {fmtScore(data.claudeDraft.scores[id])} / {fmtScore(q.points)}</Tag>
                        {data.claudeDraft.rationale[id]}
                      </div>
                    )}
                  </div>
                  {!working && (
                    <div style={{ textAlign: 'right' }}>
                      <Space>
                        <InputNumber
                          ref={i === 0 ? firstInput : undefined}
                          style={{ width: 80 }}
                          min={0}
                          step={0.5}
                          decimalSeparator=","
                          value={scores[id] === '' || scores[id] == null ? null : Number(String(scores[id]).replace(',', '.'))}
                          onChange={(v) => setScore(id, v == null ? '' : String(v))}
                          aria-label={t('Score')}
                        />
                        <span>/ {fmtScore(q.points)}</span>
                      </Space>
                      <div style={{ marginTop: 8 }}>
                        <Space>
                          <Button size="small" onClick={() => setScore(id, String(q.points))}>{t('Full')}</Button>
                          <Button size="small" onClick={() => setScore(id, '0')}>{t('Zero')}</Button>
                        </Space>
                      </div>
                      {hasAuto && <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12, marginTop: 4 }}>{auto == null ? t('manual') : t('auto: {n}', { n: fmtScore(auto) })}</div>}
                      <Button
                        size="small"
                        type={qComments[id] ? 'primary' : 'default'}
                        ghost={!!qComments[id]}
                        icon={<CommentOutlined />}
                        style={{ marginTop: 8 }}
                        aria-label={t('Task comment')}
                        title={t('Task comment')}
                        onClick={() => setOpenC((o) => ({ ...o, [id]: !o[id] }))}
                      />
                    </div>
                  )}
                </div>
                {!working && openC[id] && (
                  <Input.TextArea
                    autoSize={{ minRows: 2, maxRows: 10 }}
                    style={{ marginTop: 12 }}
                    value={qComments[id] ?? ''}
                    onChange={(e) => { setQComments((c) => ({ ...c, [id]: e.target.value })); setDirty(true); }}
                    placeholder={t('Comment on this task')}
                    maxLength={5000}
                    autoFocus
                  />
                )}
              </Card>
            );
          })}
        </Space>

        {!working && (
          <Space direction="vertical" size={16} style={{ width: '100%' }}>
            <Card>
              <div style={{ fontSize: 24, fontWeight: 500 }}>
                {fmtScore(total)} / {fmtScore(data.maxScore)}
                {pct != null && grading.showPercent && <span style={{ marginLeft: 12, fontSize: 18, color: 'var(--ant-color-text-secondary)' }}>{fmtPct(pct)}</span>}
                {grade != null && <Tag color="blue" style={{ marginLeft: 12, fontSize: 16, padding: '2px 10px' }}>{t('Grade')} {grade}</Tag>}
              </div>
              <div style={{ color: 'var(--ant-color-text-tertiary)', marginBottom: 12 }}>{t('{a} of {b} scored', { a: scored, b: data.questions.length })}</div>
              {sub.late && grading.latePenaltyPct > 0 && (
                <Alert
                  type="warning"
                  showIcon
                  style={{ marginBottom: 12 }}
                  message={t('Late: suggested penalty {p} %', { p: String(grading.latePenaltyPct).replace('.', ',') })}
                  description={t('{a} / {b} after the penalty{pct}. This is only a hint; the marks you save are not changed.', {
                    a: fmtScore(penalized),
                    b: fmtScore(data.maxScore),
                    pct: pctAfter != null ? ` (${fmtPct(pctAfter)}${gradeAfter != null ? `, ${t('Grade')} ${gradeAfter}` : ''})` : '',
                  })}
                />
              )}
              {byQuestion ? (
                <Space direction="vertical" style={{ width: '100%' }}>
                  <Hint action="markdone"><Button type="primary" block loading={saving} onClick={() => void saveAndNext()}>{t('Save and next student')}</Button></Hint>
                  <Hint action="save"><Button block loading={saving} onClick={() => save('save')}>{t('Save')}</Button></Hint>
                  {sub.status === 'marked' && <Button block loading={saving} onClick={() => save('unmark')}>{t('Save and reopen')}</Button>}
                </Space>
              ) : sub.status === 'marked' ? (
                <Space direction="vertical" style={{ width: '100%' }}>
                  <Hint action="save"><Button type="primary" block loading={saving} onClick={() => save('save')}>{t('Save')}</Button></Hint>
                  <Button block loading={saving} onClick={() => save('unmark')}>{t('Save and reopen')}</Button>
                </Space>
              ) : (
                <Space direction="vertical" style={{ width: '100%' }}>
                  <Hint action="markdone"><Button type="primary" block loading={saving} onClick={() => save('mark')}>{t('Save, mark and go to next')}</Button></Hint>
                  <Hint action="save"><Button block loading={saving} onClick={() => save('save')}>{t('Save')}</Button></Hint>
                </Space>
              )}
            </Card>
            <Card title={t('Comment')}>
              <Input.TextArea autoSize={{ minRows: 4, maxRows: Math.max(4, Math.floor(window.innerHeight / 22)) }} style={{ resize: 'vertical' }} value={comment} onChange={(e) => { setComment(e.target.value); setDirty(true); }} placeholder={t('Add a comment')} maxLength={5000} />
              <Typography.Text type="secondary" style={{ fontSize: 12 }}>{t('Only you see scores and comments.')}</Typography.Text>
            </Card>
            <ActivityCard sub={sub} />
            <RecordCard sub={sub} onAssign={() => setAssign(true)} />
          </Space>
        )}
        {working && (
          <Space direction="vertical" size={16} style={{ width: '100%' }}>
            <ActivityCard sub={sub} />
          </Space>
        )}
      </div>
      <AssignModal
        assignmentId={assignmentId}
        row={assign ? { id: sid, name, assigned: sub.assigned } : null}
        options={data.rosterOptions}
        assignmentRosterClass={null}
        onClose={() => setAssign(false)}
        onDone={() => {
          setAssign(false);
          reload();
        }}
      />
      <span hidden>{fmtDate(0)}</span>
    </div>
  );
}

function ActivityCard({ sub }: { sub: MarkData['submission'] }) {
  const { t, fmtTime } = useI18n();
  return (
    <Card title={t('Activity')}>
      {sub.events.length === 0 ? (
        <Typography.Text type="secondary">{t('Nothing was recorded.')}</Typography.Text>
      ) : (
        <>
          {sub.flags.count > 0 && (
            <div style={{ fontWeight: 500, marginBottom: 8 }}>
              {sub.flags.count === 1 ? t('1 flagged event') : t('{n} flagged events', { n: sub.flags.count })}
              {sub.flags.awaySec ? `, ${t('away {n} in total', { n: fmtDuration(sub.flags.awaySec) })}` : ''}
            </div>
          )}
          {sub.events.map((e, i) => (
            <div key={i} style={{ display: 'flex', gap: 12, fontSize: 12, color: e.flagged ? '#ff4d4f' : 'var(--ant-color-text-secondary)', marginBottom: 4 }}>
              <span style={{ color: 'var(--ant-color-text-tertiary)' }}>{fmtTime(e.at)}</span>
              <span>{e.label}</span>
            </div>
          ))}
          <Typography.Paragraph type="secondary" style={{ fontSize: 12, marginTop: 8, marginBottom: 0 }}>
            {t('A connection drop or an accidental click can cause the same events, so weigh them with what you saw.')}
          </Typography.Paragraph>
        </>
      )}
    </Card>
  );
}

function RecordCard({ sub, onAssign }: { sub: MarkData['submission']; onAssign: () => void }) {
  const { t } = useI18n();
  return (
    <Card title={t('Student record')}>
      {sub.assigned ? (
        <>
          <div>{sub.assigned.name}</div>
          <Typography.Paragraph type="secondary" style={{ fontSize: 12 }}>{t('Results go to this student’s record.')}</Typography.Paragraph>
          <Space>
            <a onClick={onAssign}>{t('Re-assign')}</a>
          </Space>
        </>
      ) : (
        <>
          <Typography.Paragraph type="secondary">{t('Not attached to a class student.')}</Typography.Paragraph>
          <a onClick={onAssign}>{t('Assign')}</a>
        </>
      )}
    </Card>
  );
}

function Answer({ q, answer, draft, filesBase }: { q: Question; answer: any; draft?: { code: string; at: number }; filesBase: string }) {
  const { t } = useI18n();
  const none = <i style={{ color: 'var(--ant-color-text-tertiary)' }}>{t('(no answer)')}</i>;
  const opt = (id: string) => q.options?.find((o) => o.id === id)?.text ?? '?';
  const correctOpts = (q.options ?? []).filter((o) => o.correct).map((o) => o.text);
  switch (q.type) {
    case 'radio':
    case 'select':
      return (
        <div>
          {answer == null ? none : <Verdict ok={!!q.options?.find((o) => o.id === answer)?.correct}>{opt(answer)}</Verdict>}
          {correctOpts.length > 0 && <Correct>{correctOpts.join(' / ')}</Correct>}
        </div>
      );
    case 'checkbox':
      return (
        <div>
          {!answer || answer.length === 0 ? none : answer.map((id: string) => <Verdict key={id} ok={!!q.options?.find((o) => o.id === id)?.correct}>{opt(id)}</Verdict>)}
          {correctOpts.length > 0 && <Correct>{correctOpts.join(' / ')}</Correct>}
        </div>
      );
    case 'match':
      return (
        <div>
          {(q.pairs ?? []).map((p) => {
            const given = answer?.[p.id as string];
            const givenPair = (q.pairs ?? []).find((x) => x.id === given);
            const ok = given === p.id;
            return (
              <div key={p.id} style={{ display: 'flex', gap: 12, justifyContent: 'space-between', alignItems: 'center' }}>
                <Verdict ok={ok}>
                  {p.left}: {givenPair ? givenPair.right : <i>{t('(none)')}</i>}
                </Verdict>
                {!ok && <Correct>{p.right}</Correct>}
              </div>
            );
          })}
        </div>
      );
    case 'short_text':
    case 'number':
      return (
        <div>
          {answer == null || String(answer).trim() === '' ? none : <div style={{ whiteSpace: 'pre-wrap' }}>{String(answer)}</div>}
          {(q.accepted?.length ?? 0) > 0 && <Correct>{q.accepted!.join(' / ')}{q.type === 'number' && q.tolerance ? ` (± ${String(q.tolerance).replace('.', ',')})` : ''}</Correct>}
        </div>
      );
    case 'draw':
      return answer?.file ? (
        <div>
          <a href={filesBase + enc(answer.file)} target="_blank" rel="noopener">
            <img src={filesBase + enc(answer.file)} alt={t('Drawing')} style={{ maxWidth: '100%', maxHeight: 360, border: '1px solid var(--ant-color-split)' }} />
          </a>
          <div><a href={filesBase + enc(answer.file)} target="_blank" rel="noopener"><EyeOutlined /> {t('Open full size')}</a></div>
        </div>
      ) : (
        <i style={{ color: 'var(--ant-color-text-tertiary)' }}>{t('(nothing uploaded)')}</i>
      );
    case 'essay':
      // Rebuilt from an allow-list on the server when the student submitted (Assignments::cleanEssayHtml).
      return answer && String(answer).trim() !== '' ? <div className="essay-paper" dangerouslySetInnerHTML={{ __html: String(answer) }} /> : none;
    case 'code': {
      const code = draft ? draft.code : answer;
      return code && String(code).trim() !== '' ? <CodeBlock code={String(code)} /> : none;
    }
    default:
      return answer == null || String(answer).trim() === '' ? none : <div style={{ whiteSpace: 'pre-wrap' }}>{String(answer)}</div>;
  }
}

function CodeBlock({ code }: { code: string }) {
  const { t } = useI18n();
  const [copied, setCopied] = useState(false);
  const html = useMemo(() => highlightPython(code), [code]);
  return (
    <div style={{ position: 'relative' }}>
      <Button
        size="small"
        style={{ position: 'absolute', top: 6, right: 6, zIndex: 1 }}
        icon={copied ? <CheckOutlined /> : <CopyOutlined />}
        aria-label={t('Copy')}
        onClick={async () => {
          try {
            await navigator.clipboard.writeText(code);
            setCopied(true);
            setTimeout(() => setCopied(false), 1500);
          } catch {
            /* clipboard unavailable */
          }
        }}
      >
        {copied ? t('Copied') : t('Copy')}
      </Button>
      <pre className="code-answer" style={{ paddingRight: 90 }}><code dangerouslySetInnerHTML={{ __html: html }} /></pre>
    </div>
  );
}

function Verdict({ ok, children }: { ok: boolean; children: React.ReactNode }) {
  return (
    <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
      {ok ? <CheckCircleOutlined style={{ color: '#52c41a' }} /> : <CloseCircleOutlined style={{ color: '#ff4d4f' }} />}
      <span>{children}</span>
    </div>
  );
}
function Correct({ children }: { children: React.ReactNode }) {
  const { t } = useI18n();
  return <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 13, marginTop: 4 }}>{t('Correct:')} {children}</div>;
}

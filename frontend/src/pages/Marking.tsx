import { Alert, Button, Card, Input, InputNumber, Select, Space, Spin, Tag, Typography } from 'antd';
import { ArrowLeftOutlined, CheckOutlined, CopyOutlined, CheckCircleOutlined, CloseCircleOutlined, EyeOutlined, FlagOutlined } from '@ant-design/icons';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { api, enc, type Question, type RosterOption } from '../api';
import { useApp } from '../app-context';
import { useI18n } from '../i18n';
import { useAction, useBeforeUnload, useIsMobile, useLoad } from '../hooks';
import { highlightPython } from '../highlight';
import { fmtClock, fmtDuration, fmtScore } from '../util';
import { AssignModal } from './Assignment';
import { App as AntApp } from 'antd';
import { Hint, Keys } from '../hotkeys';

interface MarkData {
  assignment: { id: string; title: string; variantKeys: string[]; kind: string; type: string };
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
    events: { at: number; label: string; flagged: boolean }[];
    flags: { count: number; awaySec: number };
    assigned: { id: string; name: string; class: string | null } | null;
    total: number;
  };
  liveDraft: Record<string, { code: string; at: number }>;
  queue: { id: string; name: string; variant: string | null; submittedAt: number | null; flagged: boolean; hasDraft?: boolean }[];
  claudeDraft: { scores: Record<string, number>; comment: string; rationale: Record<string, string>; createdAt: number } | null;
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
  const [dirty, setDirty] = useState(false);
  const [saving, setSaving] = useState(false);
  const [assign, setAssign] = useState(false);
  const firstInput = useRef<any>(null);
  useBeforeUnload(dirty);

  useEffect(() => {
    if (!data) return;
    const s: Record<string, string> = {};
    for (const q of data.questions) {
      const v = data.submission.scores[q.id as string];
      s[q.id as string] = v == null ? '' : String(v);
    }
    setScores(s);
    setComment(data.submission.comment);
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
  const goto = (id: string) => navigate(`/newadmin/assignments/${enc(assignmentId)}/marking/${enc(id)}`);
  const pos = data.queuePosition;
  const prev = pos != null && pos > 0 ? data.queue[pos - 1].id : null;
  const next = pos != null ? (pos + 1 < data.queue.length ? data.queue[pos + 1].id : null) : data.queue[0]?.id ?? null;

  const confirmLeave = (to: () => void) => {
    if (!dirty) return to();
    modal.confirm({ title: t('Leave without saving?'), content: t('Your marks for this student have not been saved.'), okText: t('Leave'), okButtonProps: { danger: true }, cancelText: t('Keep marking'), onOk: to });
  };

  const save = async (action: 'save' | 'mark' | 'unmark') => {
    setSaving(true);
    const r = await run(() => api.put<{ next: string | null }>(`assignments/${enc(assignmentId)}/submissions/${enc(sid)}`, { scores, comment, action }), action === 'mark' ? t('Saved and marked.') : t('Saved.'));
    setSaving(false);
    if (!r.ok) return;
    setDirty(false);
    refreshNav();
    if (action === 'mark') {
      if (r.data.next) goto(r.data.next);
      else {
        message.success(t('All caught up. Nothing left to mark.'));
        navigate(back);
      }
    } else {
      reload();
    }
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

  return (
    <div style={{ minHeight: '100vh' }}>
      <Keys
        map={{
          backspace: () => confirmLeave(() => navigate(back)),
          arrowleft: prev ? () => confirmLeave(() => goto(prev)) : undefined,
          arrowright: next ? () => confirmLeave(() => goto(next)) : undefined,
          'ctrl+s': working || saving ? undefined : () => void save('save'),
          'ctrl+enter': working || saving || sub.status === 'marked' ? undefined : () => void save('mark'),
        }}
      />
      <div style={{ background: 'var(--ant-color-bg-container, #fff)', borderBottom: '1px solid var(--ant-color-split)', padding: '8px 16px', display: 'flex', alignItems: 'center', gap: 12, flexWrap: 'wrap', position: 'sticky', top: 0, zIndex: 10 }}>
        <Hint keys="backspace">
          <Button type="text" icon={<ArrowLeftOutlined />} onClick={() => confirmLeave(() => navigate(back))}>
            {t('Results')}
          </Button>
        </Hint>
        <Typography.Text strong style={{ fontSize: 16 }}>{data.assignment.title}</Typography.Text>
        <div style={{ flex: 1 }} />
        {pos != null && <Typography.Text type="secondary">{t('{a} of {b} to mark', { a: pos + 1, b: data.queue.length })}</Typography.Text>}
        <Hint keys="arrowleft"><Button disabled={!prev} onClick={() => prev && confirmLeave(() => goto(prev))}>{t('Previous')}</Button></Hint>
        <Hint keys="arrowright"><Button disabled={!next} onClick={() => next && confirmLeave(() => goto(next))}>{t('Next')}</Button></Hint>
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
              {data.assignment.variantKeys.length > 1 && sub.variant && <Tag>{t('Variant')} {sub.variant}</Tag>}
            </div>
            <div style={{ color: 'var(--ant-color-text-tertiary)', marginTop: 4 }}>
              {t('Started {time}', { time: fmtTime(sub.startedAt) })}
              {!working && ` · ${t('submitted {time}', { time: fmtTime(sub.submittedAt) })} · ${t('took {n}', { n: fmtDuration(sub.durationSec) })}`}
              {sub.late && <span style={{ color: '#ff4d4f' }}> · {(data.assignment.type === 'homework' ? t('Submitted {time} after the due date', { time: fmtClock(sub.overtimeSec ?? 0) }) : t('Submitted {time} after the time limit', { time: fmtClock(sub.overtimeSec ?? 0) }))}</span>}
            </div>
          </Card>

          {working && <Alert type="info" showIcon message={t('The student has not submitted yet; answers appear here once they do.')} />}

          {!working && data.claudeDraft && (
            <Alert
              type="warning"
              showIcon
              message={t('Claude suggested marks for this student')}
              description={t('Nothing is recorded yet. Load the suggestion into the form, check it, and save it yourself.')}
              action={
                <Space>
                  <Button size="small" type="primary" onClick={loadDraft}>{t('Load into marks')}</Button>
                  <Button size="small" onClick={discardDraft}>{t('Discard')}</Button>
                </Space>
              }
            />
          )}

          {data.questions.map((q, i) => {
            const id = q.id as string;
            if (working && q.type !== 'code') return null;
            const auto = sub.autoScores[id];
            const hasAuto = Object.prototype.hasOwnProperty.call(sub.autoScores, id);
            return (
              <Card key={id}>
                <div style={{ display: 'flex', gap: 16, alignItems: 'flex-start', flexWrap: 'wrap' }}>
                  <div style={{ flex: 1, minWidth: 220 }}>
                    <div style={{ fontWeight: 500, marginBottom: 8 }}>{i + 1}. {q.text}</div>
                    <Answer q={q} answer={working ? undefined : sub.answers[id]} draft={working ? data.liveDraft[id] : undefined} filesBase={data.filesBase} />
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
                    </div>
                  )}
                </div>
              </Card>
            );
          })}
        </Space>

        {!working && (
          <Space direction="vertical" size={16} style={{ width: '100%' }}>
            <Card>
              <div style={{ fontSize: 24, fontWeight: 500 }}>{fmtScore(total)} / {fmtScore(data.maxScore)}</div>
              <div style={{ color: 'var(--ant-color-text-tertiary)', marginBottom: 12 }}>{t('{a} of {b} scored', { a: scored, b: data.questions.length })}</div>
              {sub.status === 'marked' ? (
                <Space direction="vertical" style={{ width: '100%' }}>
                  <Hint keys="ctrl+s" placement="left"><Button type="primary" block loading={saving} onClick={() => save('save')}>{t('Save')}</Button></Hint>
                  <Button block loading={saving} onClick={() => save('unmark')}>{t('Save and reopen')}</Button>
                </Space>
              ) : (
                <Space direction="vertical" style={{ width: '100%' }}>
                  <Hint keys="ctrl+enter" placement="left"><Button type="primary" block loading={saving} onClick={() => save('mark')}>{t('Save, mark and go to next')}</Button></Hint>
                  <Hint keys="ctrl+s" placement="left"><Button block loading={saving} onClick={() => save('save')}>{t('Save')}</Button></Hint>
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

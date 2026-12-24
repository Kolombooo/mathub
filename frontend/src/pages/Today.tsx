import { Alert, Badge, Button, Card, Empty, Skeleton, Space } from 'antd';
import { PlusOutlined } from '@ant-design/icons';
import { useNavigate } from 'react-router-dom';
import { enc } from '../api';
import { useI18n } from '../i18n';
import { useLoad } from '../hooks';
import { Page, PageHeader } from '../components/PageHeader';
import { NewAssignmentModal } from './Assignments';
import { useState } from 'react';
import { useApp } from '../app-context';
import { Hint, Keys } from '../hotkeys';

interface TodayData {
  now: number;
  running: { id: string; title: string; codes: { variant: string; code: string }[]; working: number; submitted: number; flagged: number }[];
  toMark: { id: string; title: string; waiting: number; oldestAt: number | null }[];
  toMarkTotal: number;
  toFinish: { id: string; title: string; state: 'ready' | 'needs_paper' }[];
  backup: { lastAt: number | null; days: number; due: boolean; ageDays: number | null };
  published: { id: string; title: string; type: string; dueAt: number | null; createdAt: number | null; submitted: number; total: number; toMark: number }[];
}

export function Today() {
  const { t, fmtDate, fmtTime, lang } = useI18n();
  const navigate = useNavigate();
  const { nav } = useApp();
  const { data, error, reload } = useLoad<TodayData>('today', { pollMs: 15000 });
  const [newAssignment, setNewAssignment] = useState(false);

  const since = (ts: number | null) => {
    if (!ts || !data) return '';
    const days = (data.now - ts) / 86400;
    if (days < 1 && new Date(ts * 1000).getDate() === new Date(data.now * 1000).getDate()) return fmtTime(ts);
    return fmtDate(ts, { weekday: 'long' });
  };

  return (
    <>
      <Keys map={{ new: () => setNewAssignment(true) }} />
      <PageHeader
        title={t('Today')}
        subtitle={new Date().toLocaleDateString(lang === 'cs' ? 'cs-CZ' : 'en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}
        extra={
          <Space wrap>
            <Button icon={<PlusOutlined />} onClick={() => navigate('/newadmin/classes')}>
              {t('New material')}
            </Button>
            <Hint action="new">
              <Button type="primary" icon={<PlusOutlined />} onClick={() => setNewAssignment(true)}>
                {t('New assignment')}
              </Button>
            </Hint>
          </Space>
        }
      />
      <Page>
        {error && <Alert type="error" showIcon message={error.message} style={{ marginBottom: 16 }} />}
        {!data && !error && <Skeleton active />}
        {data && (
          <Space direction="vertical" size={16} style={{ width: '100%' }}>
            {data.backup.due && (
              <Alert
                type="warning"
                showIcon
                message={data.backup.lastAt ? t('Your last backup is {n} days old.', { n: data.backup.ageDays ?? 0 }) : t('You have not downloaded a backup yet.')}
                action={<Button size="small" onClick={() => navigate('/newadmin/storage')}>{t('Back up now')}</Button>}
              />
            )}
            {data.running.length > 0 && (
              <Card
                title={t('Running now')}
                extra={
                  <span>
                    <span className="live-dot" />
                    {t('Live')}
                  </span>
                }
                styles={{ body: { padding: 0 } }}
              >
                {data.running.map((e) => (
                  <div key={e.id} className="card-row" style={{ gap: 32, flexWrap: 'wrap' }}>
                    <div style={{ flex: 1, minWidth: 200 }}>
                      <div style={{ fontSize: 20, fontWeight: 500 }}>{e.title}</div>
                      <div style={{ color: 'var(--ant-color-text-tertiary)', whiteSpace: 'pre-wrap' }}>{e.codes.map((c) => `${t('Variant')} ${c.variant}: ${c.code}`).join('    ')}</div>
                    </div>
                    <Stat n={e.working} label={t('still working')} />
                    <Stat n={e.submitted} label={t('submitted')} />
                    <Stat n={e.flagged} label={t('with flags')} />
                    <Button type="primary" onClick={() => navigate(`/newadmin/assignments/${enc(e.id)}?tab=results`)}>
                      {t('Watch live')}
                    </Button>
                  </div>
                ))}
              </Card>
            )}
            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(340px, 1fr))', gap: 16, alignItems: 'start' }}>
              <Card title={`${t('To mark')} (${data.toMarkTotal})`} styles={{ body: { padding: 0 } }}>
                {data.toMark.length === 0 && <Empty style={{ padding: 24 }} description={t('Nothing is waiting to be marked.')} />}
                {data.toMark.map((e) => (
                  <div key={e.id} className="card-row">
                    <div style={{ flex: 1 }}>
                      <div>{e.title}</div>
                      <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>{t('{n} waiting, the oldest since {when}', { n: e.waiting, when: since(e.oldestAt) })}</div>
                    </div>
                    <Button onClick={() => navigate(`/newadmin/assignments/${enc(e.id)}?tab=results&mark=next`)}>{t('Mark next')}</Button>
                  </div>
                ))}
              </Card>
              <Card title={t('Assignments to finish')} styles={{ body: { padding: 0 } }}>
                {data.toFinish.length === 0 && <Empty style={{ padding: 24 }} description={t('No drafts waiting.')} />}
                {data.toFinish.map((e) => (
                  <div key={e.id} className="card-row">
                    <div style={{ flex: 1 }}>
                      <div>{e.title}</div>
                      <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>{e.state === 'ready' ? t('Ready, not published yet') : t('Needs a paper')}</div>
                    </div>
                    <Button onClick={() => navigate(`/newadmin/assignments/${enc(e.id)}?tab=setup`)}>{e.state === 'ready' ? t('Review') : t('Choose paper')}</Button>
                  </div>
                ))}
              </Card>
            </div>
            {data.published.length > 0 && (
              <div>
                <div style={{ fontWeight: 500, marginBottom: 8 }}>{t('Published assignments')}</div>
                <div style={{ display: 'flex', gap: 12, overflowX: 'auto', paddingBottom: 8 }}>
                  {data.published.map((e) => (
                    <Card
                      key={e.id}
                      hoverable
                      size="small"
                      style={{ flex: '0 0 220px' }}
                      onClick={() => navigate(`/newadmin/assignments/${enc(e.id)}?tab=results`)}
                    >
                      <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>{e.type === 'exam' ? t('Exam') : e.type === 'homework' ? t('Homework') : t('Classwork')}</div>
                      <div style={{ fontWeight: 500, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }} title={e.title}>{e.title}</div>
                      <div style={{ color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>
                        {t('{n} submitted', { n: `${e.submitted}/${e.total}` })}
                        {e.dueAt ? ` · ${fmtDate(e.dueAt)}` : ''}
                      </div>
                    </Card>
                  ))}
                </div>
              </div>
            )}
            {data.running.length === 0 && data.toMark.length === 0 && data.toFinish.length === 0 && (
              <Card>
                <Empty description={t('Nothing needs your attention. Start with a new assignment or a new material.')} />
              </Card>
            )}
          </Space>
        )}
      </Page>
      <NewAssignmentModal open={newAssignment} onClose={() => setNewAssignment(false)} onCreated={(id) => navigate(`/newadmin/assignments/${enc(id)}?tab=setup`)} />
      <span hidden>
        <Badge count={nav.toMark} />
        {reload.length}
      </span>
    </>
  );
}

function Stat({ n, label }: { n: number; label: string }) {
  return (
    <div>
      <div className="stat-num">{n}</div>
      <div style={{ color: 'var(--ant-color-text-tertiary)' }}>{label}</div>
    </div>
  );
}

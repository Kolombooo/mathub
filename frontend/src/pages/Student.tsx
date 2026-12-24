import { Alert, Button, Card, Empty, Form, Input, List, Modal, Space, Tag, Typography } from 'antd';
import { useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { api, enc } from '../api';
import { useApp } from '../app-context';
import { useI18n } from '../i18n';
import { useAction, useLoad } from '../hooks';
import { Page, PageHeader } from '../components/PageHeader';
import { Markdown, renderMarkdown } from '../components/Markdown';
import { FilePdfOutlined, FileDoneOutlined, EditOutlined } from '@ant-design/icons';
import { Hint, HintCaps, Keys } from '../hotkeys';

interface StudentData {
  student: { id: string; name: string };
  class: { slug: string; title: string };
  records: { id: string; text: string; ts: number; src?: string; comment?: string }[];
}

function RecordComment({ text }: { text: string }) {
  const [open, setOpen] = useState(false);
  return (
    <div
      className={open ? 'record-comment' : 'record-comment record-comment-clamped'}
      title={open ? undefined : text}
      onClick={() => setOpen((o) => !o)}
    >
      {text}
    </div>
  );
}

export function StudentPage() {
  const { classSlug = '', studentId = '' } = useParams();
    const { t, fmtDate, fmtTime } = useI18n();
  const navigate = useNavigate();
  const run = useAction();
  const { session } = useApp();
  const base = `classes/${enc(classSlug)}/students/${enc(studentId)}`;
  const { data, error, loading, reload } = useLoad<StudentData>(session.sprUnlocked ? base : null);
  const [adding, setAdding] = useState('');
  const [editing, setEditing] = useState<{ id: string; text: string } | null>(null);
  const [removing, setRemoving] = useState<string | null>(null);
  const [rename, setRename] = useState(false);
  const [del, setDel] = useState(false);
  const [form] = Form.useForm();
  const area = useRef<any>(null);

  if (!session.sprUnlocked || error?.locked)
    return (
      <Page>
        <Empty description={t('Student records are locked. Log out and log in again to unlock them.')} />
      </Page>
    );
  if (error) return <Page><Alert type="error" showIcon message={error.message} /></Page>;

  const esc = (x: string) => x.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  // Opens a print-ready page; "Save as PDF" in the print dialog produces the file.
  const exportPdf = () => {
    if (!data) return;
    const recs = [...data.records].sort((a, b) => a.ts - b.ts);
    const title = data.student.name;
    const body = recs.map((r) => `<section><div class="d">${esc(fmtDate(r.ts))} ${esc(fmtTime(r.ts))}</div>${renderMarkdown(r.text)}</section>`).join('');
    const w = window.open('', '_blank');
    if (!w) return;
    w.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>${esc(title)}</title><style>
body{font:14px/1.6 -apple-system,Segoe UI,Roboto,sans-serif;color:#000;max-width:760px;margin:24px auto;padding:0 16px}
h1{font-size:22px;margin:0 0 4px}.sub{color:#555;margin-bottom:20px}section{padding:10px 0;border-top:1px solid #ddd;break-inside:avoid}
.d{color:#666;font-size:12px;margin-bottom:4px}pre{background:#f5f5f5;padding:8px;overflow:auto}code{background:#f5f5f5}
table{border-collapse:collapse}th,td{border:1px solid #ccc;padding:3px 6px}img{max-width:100%}
</style></head><body><h1>${esc(data.student.name)}</h1><div class="sub">${esc(data.class.title)}</div>${body || '<p>' + esc(t('No records yet.')) + '</p>'}</body></html>`);
    w.document.close();
    w.focus();
    setTimeout(() => w.print(), 300);
  };
  const addRecord = async () => {
    if (!adding.trim()) return;
    const r = await run(() => api.post(`${base}/records`, { text: adding }), t('Record added.'));
    if (r.ok) {
      setAdding('');
      reload();
    }
  };
  return (
    <>
      <Keys map={{ new: () => area.current?.focus(), save: addRecord }} />
      <PageHeader
        crumbs={[
          { title: t('Classes'), to: '/newadmin/classes' },
          { title: data?.class.title ?? '…', to: `/newadmin/classes/${enc(classSlug)}?tab=students` },
          { title: data?.student.name ?? '…' },
        ]}
        title={data?.student.name ?? '…'}
        extra={
          <Space>
            <Button onClick={() => { form.setFieldsValue({ name: data?.student.name }); setRename(true); }}>{t('Rename')}</Button>
            <Button danger onClick={() => setDel(true)}>{t('Delete student…')}</Button>
          </Space>
        }
      />
      <Page>
        <div style={{ maxWidth: 860 }}>
          <Card title={t('Records')} extra={<Button icon={<FilePdfOutlined />} onClick={exportPdf} disabled={!data?.records.length}>{t('Export PDF')}</Button>} loading={loading && !data}>
              <>
                <div style={{ position: 'relative' }}>
                  <Input.TextArea ref={area} rows={3} value={adding} onChange={(e) => setAdding(e.target.value)} placeholder={t('Write a record (Markdown is fine)…')} />
                  <HintCaps action="new" style={{ position: 'absolute', right: 8, bottom: 6 }} />
                </div>
                <Hint action="save">
                  <Button type="primary" style={{ marginTop: 8 }} disabled={!adding.trim()} onClick={addRecord}>
                    {t('Add record')}
                  </Button>
                </Hint>
                <List
                  itemLayout="vertical"
                  style={{ marginTop: 16 }}
                  locale={{ emptyText: t('No records yet.') }}
                  dataSource={data?.records ?? []}
                  renderItem={(rec) => (
                    <List.Item
                      actions={[
                        <a key="e" onClick={() => setEditing({ id: rec.id, text: rec.text })}>{t('Edit')}</a>,
                        <a key="d" style={{ color: '#ff4d4f' }} onClick={() => setRemoving(rec.id)}>{t('Delete')}</a>,
                      ]}
                    >
                      <div className={rec.src ? 'record-box record-submission' : 'record-box record-note'}>
                        <Space size={6} style={{ marginBottom: 2 }}>
                          <Tag icon={rec.src ? <FileDoneOutlined /> : <EditOutlined />} color={rec.src ? 'blue' : 'default'} style={{ marginInlineEnd: 0 }}>
                            {rec.src ? t('Submission') : t('Note')}
                          </Tag>
                          <Typography.Text type="secondary" className="record-date">{fmtDate(rec.ts)} {fmtTime(rec.ts)}</Typography.Text>
                        </Space>
                        <div className="record-text" style={{ marginTop: 4 }}>
                          {rec.src && rec.src.includes('/') ? (
                            <Link to={`/newadmin/assignments/${enc(rec.src.split('/')[0])}/marking/${enc(rec.src.split('/')[1])}`}><Markdown text={rec.text} /></Link>
                          ) : (
                            <Markdown text={rec.text} />
                          )}
                        </div>
                        {rec.comment && <RecordComment text={rec.comment} />}
                      </div>
                    </List.Item>
                  )}
                />
              </>
          </Card>
        </div>
      </Page>

      <Modal
        open={!!editing}
        title={t('Edit record')}
        okText={t('Save')}
        cancelText={t('Cancel')}
        onCancel={() => setEditing(null)}
        okButtonProps={{ disabled: !editing?.text.trim() }}
        onOk={async () => {
          if (!editing) return;
          const r = await run(() => api.put(`${base}/records/${enc(editing.id)}`, { text: editing.text }), t('Record saved.'));
          if (r.ok) {
            setEditing(null);
            reload();
          }
        }}
      >
        <Input.TextArea rows={6} value={editing?.text} onChange={(e) => editing && setEditing({ ...editing, text: e.target.value })} />
        <Typography.Paragraph type="secondary" style={{ marginTop: 8 }}>{t('Saving updates the record’s date to now.')}</Typography.Paragraph>
      </Modal>
      <Modal
        open={!!removing}
        title={t('Delete this record?')}
        okText={t('Delete record')}
        okButtonProps={{ danger: true }}
        cancelText={t('Cancel')}
        onCancel={() => setRemoving(null)}
        onOk={async () => {
          if (!removing) return;
          const r = await run(() => api.del(`${base}/records/${enc(removing)}`), t('Record deleted.'));
          setRemoving(null);
          if (r.ok) reload();
        }}
      >
        {t('This cannot be undone.')}
      </Modal>
      <Modal
        open={rename}
        title={t('Rename student')}
        okText={t('Save')}
        cancelText={t('Cancel')}
        onCancel={() => setRename(false)}
        onOk={() => form.submit()}
      >
        <Form
          form={form}
          layout="vertical"
          onFinish={async (v) => {
            const r = await run(() => api.put(base, { name: v.name }), t('Student renamed.'));
            if (r.ok) {
              setRename(false);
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
        open={del}
        title={t('Delete {name}?', { name: data?.student.name ?? '' })}
        okText={t('Delete student')}
        okButtonProps={{ danger: true }}
        cancelText={t('Cancel')}
        onCancel={() => setDel(false)}
        onOk={async () => {
          const r = await run(() => api.del(base), t('Student deleted.'));
          if (r.ok) navigate(`/newadmin/classes/${enc(classSlug)}?tab=students`);
        }}
      >
        {t('This also deletes all of their records. It cannot be undone.')}
      </Modal>
      <span hidden><Link to="/newadmin" /></span>
    </>
  );
}

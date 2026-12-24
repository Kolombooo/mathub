import { Alert, Button, Card, Checkbox, Dropdown, Form, Input, InputNumber, Modal, Radio, Select, Space, Tag, Typography, Upload, Spin } from 'antd';
import { CopyOutlined, DeleteOutlined, DownOutlined, HolderOutlined, PlusOutlined, CloseOutlined, SaveOutlined } from '@ant-design/icons';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { api, enc, getCsrf, type Question } from '../api';
import { useI18n } from '../i18n';
import { useAction, useBeforeUnload } from '../hooks';
import { Page, PageHeader } from '../components/PageHeader';
import { KIND_COLOR } from './Papers';
import { App as AntApp } from 'antd';
import { Hint, Keys } from '../hotkeys';

interface PaperData {
  id: string;
  title: string;
  kind: 'written' | 'code' | 'essay';
  variantKeys: string[];
  variant: string;
  questions: Question[];
  types: string[];
  usedBy: { id: string; title: string }[];
  submissionCount: number;
}

type QItem = Question & { __k: string };
let keySeq = 0;
const withKeys = (qs: Question[]): QItem[] => qs.map((q) => ({ ...q, __k: `k${++keySeq}` }));
const stripKeys = (qs: QItem[]): Question[] => qs.map(({ __k, ...rest }) => rest);

const AUTO_TYPES = ['radio', 'checkbox', 'select', 'short_text', 'number', 'match'];

export function PaperBuilder() {
  const { paperId = '' } = useParams();
  const [params, setParams] = useSearchParams();
  const variantParam = params.get('v') ?? '';
  const { t } = useI18n();
  const navigate = useNavigate();
  const run = useAction();
  const { message } = AntApp.useApp();

  const [paper, setPaper] = useState<PaperData | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [title, setTitle] = useState('');
  const [qs, setQs] = useState<QItem[]>([]);
  const [dirty, setDirty] = useState(false);
  const [saving, setSaving] = useState(false);
  const [active, setActive] = useState<string | null>(null);
  const [pendingVariant, setPendingVariant] = useState<string | null>(null);
  const [removeQ, setRemoveQ] = useState<QItem | null>(null);
  const [deleteVariant, setDeleteVariant] = useState(false);
  const [deletePaper, setDeletePaper] = useState(false);
  const [addVariant, setAddVariant] = useState(false);
  const [importOpen, setImportOpen] = useState(false);
  const [importMode, setImportMode] = useState<'replace' | 'append'>('replace');
  const [copyFrom, setCopyFrom] = useState('');
  const refs = useRef<Record<string, HTMLDivElement | null>>({});
  const dragKey = useRef<string | null>(null);
  useBeforeUnload(dirty);

  const load = useCallback(
    async (variant: string) => {
      try {
        const d = await api.get<PaperData>(`papers/${enc(paperId)}?variant=${enc(variant)}`);
        setPaper(d);
        setTitle(d.title);
        setQs(withKeys(d.questions));
        setActive(null);
        setDirty(false);
        setError(null);
      } catch (e) {
        setError((e as Error).message);
      }
    },
    [paperId],
  );
  useEffect(() => {
    load(variantParam);
  }, [load, variantParam]);

  const update = (key: string, patch: Partial<Question>) => {
    setQs((cur) => cur.map((q) => (q.__k === key ? { ...q, ...patch } : q)));
    setDirty(true);
  };

  const typeLabel = (type: string) =>
    ({ radio: t('Radio (one choice)'), checkbox: t('Checkbox (several)'), select: t('Select'), short_text: t('Short text'), number: t('Number'), long_text: t('Long text'), match: t('Connect A to B'), draw: t('Draw'), code: t('Code'), essay: t('Essay') } as Record<string, string>)[type] ?? type;
  const typeShort = (type: string) =>
    ({ radio: t('Radio'), checkbox: t('Checkbox'), select: t('Select'), short_text: t('Short text'), number: t('Number'), long_text: t('Long text'), match: t('Connect'), draw: t('Draw'), code: t('Code'), essay: t('Essay') } as Record<string, string>)[type] ?? type;

  const blank = (type: string): Question => {
    const base: Question = { type, text: '', points: 1 };
    if (['radio', 'checkbox', 'select'].includes(type)) base.options = [{ text: '', correct: false }, { text: '', correct: false }];
    if (type === 'short_text' || type === 'number') {
      base.accepted = [];
      if (type === 'number') base.tolerance = 0;
    }
    if (type === 'match') base.pairs = [{ left: '', right: '' }, { left: '', right: '' }];
    if (type === 'code') Object.assign(base, { description: '', language: 'python', starter: '', chat: false });
    return base;
  };

  const add = (type: string) => {
    const item = withKeys([blank(type)])[0];
    setQs((cur) => [...cur, item]);
    setDirty(true);
    setActive(item.__k);
    setTimeout(() => refs.current[item.__k]?.scrollIntoView({ behavior: 'smooth', block: 'center' }), 50);
  };

  const save = async (): Promise<boolean> => {
    if (!paper) return false;
    if (!title.trim()) {
      message.error(t('Paper title cannot be empty.'));
      return false;
    }
    setSaving(true);
    const r = await run(() => api.put(`papers/${enc(paperId)}`, { title, variant: paper.variant, questions: stripKeys(qs), allowEmpty: qs.length === 0 && dirty }), t('Paper saved.'));
    setSaving(false);
    if (r.ok) {
      await load(paper.variant);
      return true;
    }
    return false;
  };

  const switchVariant = (key: string) => {
    if (key === paper?.variant) return;
    if (dirty) setPendingVariant(key);
    else setParams(key ? { v: key } : {});
  };

  const totalPoints = qs.reduce((s, q) => s + (Number(q.points) || 0), 0);
  const kindLabel = paper?.kind === 'code' ? t('Code') : paper?.kind === 'essay' ? t('Essay') : t('Written');

  if (error) return <Page><Alert type="error" showIcon message={error} /></Page>;
  if (!paper) return <Page><Spin /></Page>;

  const addTypes = paper.types;
  const canAddMore = paper.kind !== 'essay' || qs.length === 0;

  return (
    <>
      <Keys
        map={{
          save: saving ? undefined : () => void save(),
          new: canAddMore && addTypes[0] ? () => add(addTypes[0]) : undefined,
          variant: () => { setCopyFrom(''); setAddVariant(true); },
        }}
      />
      <PageHeader
        backDisabled={dirty}
        crumbs={[{ title: t('Papers'), to: '/newadmin/papers' }, { title: title || paper.title }]}
        title={
          <Input
            variant="borderless"
            value={title}
            onChange={(e) => {
              setTitle(e.target.value);
              setDirty(true);
            }}
            style={{ fontSize: 20, fontWeight: 500, padding: 0, width: 'min(520px, 70vw)' }}
            aria-label={t('Title')}
          />
        }
        tag={<Tag color={KIND_COLOR[paper.kind]}>{kindLabel}</Tag>}
        extra={
          <Space wrap>
            {dirty && <span style={{ color: '#faad14' }}>{t('Unsaved changes')}</span>}
            <Dropdown
              trigger={['click']}
              menu={{
                items: [
                  { key: 'dup', label: t('Duplicate paper'), onClick: async () => { const r = await run(() => api.post<{ id: string }>(`papers/${enc(paperId)}/duplicate`, {}), t('Paper duplicated.')); if (r.ok) navigate(`/newadmin/papers/${enc(r.data.id)}`); } },
                  { key: 'exp', label: t('Export this variant (JSON)'), onClick: () => (window.location.href = `/newadmin/api/papers/${enc(paperId)}/variants/${enc(paper.variant)}/export`) },
                  { key: 'imp', label: t('Import questions…'), onClick: () => setImportOpen(true) },
                  { type: 'divider' },
                  { key: 'dv', label: t('Delete this variant…'), danger: true, disabled: paper.variantKeys.length < 2, onClick: () => setDeleteVariant(true) },
                  { key: 'dp', label: t('Delete paper…'), danger: true, onClick: () => setDeletePaper(true) },
                ],
              }}
            >
              <Button>
                {t('More')} <DownOutlined />
              </Button>
            </Dropdown>
            <Hint action="save">
              <Button type="primary" icon={<SaveOutlined />} loading={saving} onClick={save}>
                {t('Save all')}
              </Button>
            </Hint>
          </Space>
        }
        tabs={paper.variantKeys.map((k) => ({ key: k, label: `${t('Variant')} ${k}` }))}
        activeTab={paper.variant}
        onTab={switchVariant}
      />
      <Page>
        <div style={{ display: 'flex', alignItems: 'center', marginBottom: 12, gap: 12, flexWrap: 'wrap' }}>
          <div style={{ flex: 1, color: 'var(--ant-color-text-tertiary)' }}>
            {paper.usedBy.length > 0 ? (
              <>
                {t('Shared paper. Used by:')}{' '}
                {paper.usedBy.map((e, i) => (
                  <span key={e.id}>
                    {i > 0 && ' · '}
                    <Link to={`/newadmin/assignments/${enc(e.id)}`}>{e.title}</Link>
                  </span>
                ))}
              </>
            ) : (
              t('Not used by any assignment yet.')
            )}
          </div>
          <Hint action="variant">
            <Button icon={<PlusOutlined />} onClick={() => { setCopyFrom(''); setAddVariant(true); }}>
              {t('Add variant')}
            </Button>
          </Hint>
        </div>
        {paper.submissionCount > 0 && (
          <Alert
            type="warning"
            showIcon
            style={{ marginBottom: 16 }}
            message={t('{n} students have already submitted this paper', { n: paper.submissionCount })}
            description={t('Fixing wording or adding questions is safe. Removing a question or changing its type disconnects their answers to it.')}
          />
        )}
        {qs.length === 0 && (
          <Card style={{ marginBottom: 16 }}>
            <Typography.Paragraph type="secondary" style={{ margin: 0 }}>
              {t('This variant has no questions yet. Add the first one below.')}
            </Typography.Paragraph>
          </Card>
        )}
        <div style={{ display: 'grid', gridTemplateColumns: 'minmax(240px, 320px) minmax(0, 1fr)', gap: 16, alignItems: 'start' }} className="builder-grid">
          <Card
            title={
              <span style={{ display: 'flex', justifyContent: 'space-between' }}>
                <span>{t('{n} questions', { n: qs.length })}</span>
                <Typography.Text type="secondary" style={{ fontWeight: 400 }}>{t('{n} points', { n: String(totalPoints).replace('.', ',') })}</Typography.Text>
              </span>
            }
            styles={{ body: { padding: 0 } }}
            style={{ position: 'sticky', top: 8 }}
          >
            {qs.map((q, i) => (
              <div
                key={q.__k}
                className={`q-list-item${active === q.__k ? ' active' : ''}`}
                draggable
                onDragStart={() => (dragKey.current = q.__k)}
                onDragOver={(e) => e.preventDefault()}
                onDrop={() => {
                  const from = qs.findIndex((x) => x.__k === dragKey.current);
                  if (from < 0 || from === i) return;
                  const next = [...qs];
                  next.splice(i, 0, next.splice(from, 1)[0]);
                  setQs(next);
                  setDirty(true);
                }}
                onClick={() => {
                  setActive(q.__k);
                  refs.current[q.__k]?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }}
              >
                <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
                  <HolderOutlined style={{ color: 'var(--ant-color-text-quaternary)' }} />
                  <span style={{ flex: 1, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
                    {i + 1}. {q.text || <i>{t('(no text yet)')}</i>}
                  </span>
                  <Tag color={AUTO_TYPES.includes(q.type) ? 'success' : 'default'} style={{ marginInlineEnd: 0 }}>
                    {AUTO_TYPES.includes(q.type) ? t('Auto') : t('Manual')}
                  </Tag>
                </div>
                <div style={{ paddingLeft: 22, color: 'var(--ant-color-text-tertiary)', fontSize: 12 }}>
                  {typeShort(q.type)}, {t('{n} pts', { n: String(q.points).replace('.', ',') })}
                </div>
              </div>
            ))}
            {canAddMore && (
              <div style={{ padding: 16, borderTop: qs.length ? '1px solid var(--ant-color-split)' : undefined }}>
                <div style={{ fontWeight: 500, marginBottom: 8 }}>{t('Add a question')}</div>
                <Space wrap size={[8, 8]}>
                  {addTypes.map((ty, i) => (
                    <Hint key={ty} action={i === 0 ? 'new' : null}>
                      <Button size="small" onClick={() => add(ty)}>
                        {typeShort(ty)}
                      </Button>
                    </Hint>
                  ))}
                </Space>
              </div>
            )}
          </Card>
          <Space direction="vertical" size={16} style={{ width: '100%' }}>
            {qs.map((q, i) => (
              <div key={q.__k} ref={(el) => (refs.current[q.__k] = el)}>
                <QuestionCard
                  q={q}
                  index={i}
                  types={addTypes}
                  typeLabel={typeLabel}
                  active={active === q.__k}
                  onActive={() => setActive(q.__k)}
                  onChange={(patch) => update(q.__k, patch)}
                  onChangeType={(type) => {
                    const fresh = blank(type);
                    update(q.__k, { ...fresh, text: q.text, points: q.points, type, options: fresh.options, accepted: fresh.accepted, pairs: fresh.pairs, tolerance: fresh.tolerance, description: fresh.description, language: fresh.language, starter: fresh.starter });
                  }}
                  onDuplicate={() => {
                    const { id, ...rest } = q;
                    void id;
                    const copy = withKeys([{ ...rest, options: rest.options?.map(({ id: _o, ...o }) => o), pairs: rest.pairs?.map(({ id: _p, ...p }) => p) } as Question])[0];
                    setQs((cur) => [...cur.slice(0, i + 1), copy, ...cur.slice(i + 1)]);
                    setDirty(true);
                  }}
                  onRemove={() => setRemoveQ(q)}
                />
              </div>
            ))}
          </Space>
        </div>
      </Page>

      <Modal
        open={!!removeQ}
        title={t('Remove question {n}?', { n: removeQ ? qs.findIndex((x) => x.__k === removeQ.__k) + 1 : 0 })}
        okText={t('Remove question')}
        okButtonProps={{ danger: true }}
        cancelText={t('Cancel')}
        onCancel={() => setRemoveQ(null)}
        onOk={() => {
          setQs((cur) => cur.filter((x) => x.__k !== removeQ?.__k));
          setDirty(true);
          setRemoveQ(null);
        }}
      >
        {paper.submissionCount > 0 ? t('Students who already submitted lose their answers to this question once you save.') : t('The question is removed when you save.')}
      </Modal>

      <Modal
        open={!!pendingVariant}
        title={t('Leave without saving?')}
        onCancel={() => setPendingVariant(null)}
        footer={
          <Space>
            <Button onClick={() => setPendingVariant(null)}>{t('Keep editing')}</Button>
            <Button danger onClick={() => { const v = pendingVariant!; setPendingVariant(null); setDirty(false); setParams({ v }); }}>{t('Discard changes')}</Button>
            <Button type="primary" onClick={async () => { const v = pendingVariant!; if (await save()) { setPendingVariant(null); setParams({ v }); } }}>{t('Save and continue')}</Button>
          </Space>
        }
      >
        {t('This variant has unsaved changes.')}
      </Modal>

      <Modal
        open={addVariant}
        title={t('Add variant')}
        okText={t('Add variant')}
        cancelText={t('Cancel')}
        onCancel={() => setAddVariant(false)}
        onOk={async () => {
          const r = await run(() => api.post<{ variant: string }>(`papers/${enc(paperId)}/variants`, { copyFrom }), t('Variant added.'));
          if (r.ok) {
            setAddVariant(false);
            setParams({ v: r.data.variant });
          }
        }}
      >
        <p>{t('Every assignment that uses this paper gets a new code for the variant.')}</p>
        <Select
          style={{ width: '100%' }}
          value={copyFrom}
          onChange={setCopyFrom}
          options={[{ value: '', label: t('Start empty') }, ...paper.variantKeys.map((k) => ({ value: k, label: `${t('Copy of variant')} ${k}` }))]}
        />
        {dirty && <Alert style={{ marginTop: 12 }} type="info" showIcon message={t('Unsaved changes are not copied. Save first if you want them in the copy.')} />}
      </Modal>

      <Modal
        open={deleteVariant}
        title={t('Delete variant {v}?', { v: paper.variant })}
        okText={t('Delete variant')}
        okButtonProps={{ danger: true }}
        cancelText={t('Cancel')}
        onCancel={() => setDeleteVariant(false)}
        onOk={async () => {
          const r = await run(() => api.del(`papers/${enc(paperId)}/variants/${enc(paper.variant)}`), t('Variant deleted.'));
          setDeleteVariant(false);
          if (r.ok) setParams({});
        }}
      >
        {t('Its questions are deleted. Variants students already submitted cannot be deleted.')}
      </Modal>

      <Modal
        open={deletePaper}
        title={t('Delete paper {name}?', { name: paper.title })}
        okText={t('Delete paper')}
        okButtonProps={{ danger: true, disabled: paper.usedBy.length > 0 }}
        cancelText={t('Cancel')}
        onCancel={() => setDeletePaper(false)}
        onOk={async () => {
          const r = await run(() => api.del(`papers/${enc(paperId)}`), t('Paper deleted.'));
          setDeletePaper(false);
          if (r.ok) {
            setDirty(false);
            navigate('/newadmin/papers');
          }
        }}
      >
        {paper.usedBy.length > 0 ? t('This paper is used by an assignment. Delete those assignments or switch them to another paper first.') : t('All its variants and questions are deleted. This cannot be undone.')}
      </Modal>

      <Modal open={importOpen} title={t('Import questions into variant {v}', { v: paper.variant })} footer={null} onCancel={() => setImportOpen(false)}>
        <Radio.Group value={importMode} onChange={(e) => setImportMode(e.target.value)} style={{ marginBottom: 12 }}>
          <Space direction="vertical">
            <Radio value="replace">{t('Replace the questions in this variant')}</Radio>
            <Radio value="append">{t('Add them after the existing questions')}</Radio>
          </Space>
        </Radio.Group>
        <Upload.Dragger
          accept=".json,application/json"
          maxCount={1}
          showUploadList={false}
          customRequest={async ({ file, onSuccess, onError }) => {
            const fd = new FormData();
            fd.append('file', file as Blob);
            fd.append('mode', importMode);
            try {
              const res = await fetch(`/newadmin/api/papers/${enc(paperId)}/variants/${enc(paper.variant)}/import`, { method: 'POST', body: fd, headers: { 'X-CSRF-Token': getCsrf() }, credentials: 'same-origin' });
              const body = await res.json();
              if (!res.ok) throw new Error(body.error);
              message.success(t('{n} question(s) imported into variant {v}.', { n: body.imported, v: paper.variant }));
              onSuccess?.(body);
              setImportOpen(false);
              load(paper.variant);
            } catch (e) {
              message.error((e as Error).message);
              onError?.(e as Error);
            }
          }}
        >
          <p>{t('Drop a JSON file here, or click to choose one (up to 5 MB).')}</p>
        </Upload.Dragger>
      </Modal>
    </>
  );
}

function QuestionCard({
  q,
  index,
  types,
  typeLabel,
  active,
  onActive,
  onChange,
  onChangeType,
  onDuplicate,
  onRemove,
}: {
  q: QItem;
  index: number;
  types: string[];
  typeLabel: (t: string) => string;
  active: boolean;
  onActive: () => void;
  onChange: (patch: Partial<Question>) => void;
  onChangeType: (type: string) => void;
  onDuplicate: () => void;
  onRemove: () => void;
}) {
  const { t } = useI18n();
  const auto = AUTO_TYPES.includes(q.type);
  const isChoice = ['radio', 'checkbox', 'select'].includes(q.type);
  return (
    <Card
      onClick={onActive}
      style={active ? { boxShadow: '0 0 0 1px #1890ff' } : undefined}
      title={
        <span style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
          <b style={{ fontWeight: 500 }}>
            {t('Question')} {index + 1}
          </b>
          <Select size="small" value={q.type} onChange={onChangeType} style={{ minWidth: 150 }} options={types.map((ty) => ({ value: ty, label: typeLabel(ty) }))} disabled={types.length < 2} />
          <Tag color={auto ? 'success' : 'default'}>{auto ? t('Scored automatically') : t('Scored by hand')}</Tag>
        </span>
      }
      extra={
        <Space>
          <span style={{ color: 'var(--ant-color-text-tertiary)' }}>{t('Points')}</span>
          <InputNumber size="small" min={0} step={0.5} value={q.points} onChange={(v) => onChange({ points: v ?? 0 })} style={{ width: 64 }} />
          <Button type="text" size="small" icon={<CopyOutlined />} onClick={onDuplicate} aria-label={t('Duplicate question')} />
          <Button type="text" size="small" danger icon={<DeleteOutlined />} onClick={onRemove} aria-label={t('Remove question')} />
        </Space>
      }
    >
      {q.type === 'code' ? (
        <>
          <Form layout="vertical">
            <Form.Item label={t('Task title')}>
              <Input value={q.text} onChange={(e) => onChange({ text: e.target.value })} />
            </Form.Item>
            <Form.Item label={t('Description (Markdown)')}>
              <Input.TextArea rows={5} value={q.description} onChange={(e) => onChange({ description: e.target.value })} />
            </Form.Item>
            <Form.Item label={t('Language')}>
              <Select value={q.language ?? 'python'} onChange={(v) => onChange({ language: v })} options={[{ value: 'python', label: 'Python' }, { value: 'javascript', label: 'JavaScript' }]} style={{ width: 200 }} />
            </Form.Item>
            <Form.Item label={t('Starter code')}>
              <Input.TextArea rows={6} value={q.starter} onChange={(e) => onChange({ starter: e.target.value })} style={{ fontFamily: 'ui-monospace, Menlo, monospace' }} />
            </Form.Item>
          </Form>
        </>
      ) : (
        <>
          <Input.TextArea autoSize={{ minRows: 1, maxRows: 8 }} value={q.text} onChange={(e) => onChange({ text: e.target.value })} placeholder={q.type === 'essay' ? t('The essay prompt students see above their document') : t('Question text')} />
          {isChoice && (
            <div style={{ marginTop: 12 }}>
              <Typography.Text type="secondary">{q.type === 'checkbox' ? t('Options. Tick every correct one.') : t('Options. Tick the correct one; tick several to accept any of them.')}</Typography.Text>
              {(q.options ?? []).map((o, i) => (
                <div key={o.id ?? i} style={{ display: 'flex', gap: 8, alignItems: 'center', marginTop: 8 }}>
                  <Checkbox checked={o.correct} onChange={(e) => onChange({ options: q.options!.map((x, j) => (j === i ? { ...x, correct: e.target.checked } : x)) })} />
                  <Input value={o.text} onChange={(e) => onChange({ options: q.options!.map((x, j) => (j === i ? { ...x, text: e.target.value } : x)) })} />
                  <Button type="text" size="small" icon={<CloseOutlined />} aria-label={t('Remove option')} onClick={() => onChange({ options: q.options!.filter((_, j) => j !== i) })} />
                </div>
              ))}
              <Button type="link" icon={<PlusOutlined />} style={{ paddingLeft: 0 }} onClick={() => onChange({ options: [...(q.options ?? []), { text: '', correct: false }] })}>
                {t('Add option')}
              </Button>
            </div>
          )}
          {(q.type === 'short_text' || q.type === 'number') && (
            <div style={{ marginTop: 12, display: 'grid', gridTemplateColumns: q.type === 'number' ? 'minmax(0,1fr) 160px' : '1fr', gap: 16 }}>
              <div>
                <div style={{ marginBottom: 4 }}>{t('Accepted answers')}</div>
                <Select mode="tags" style={{ width: '100%' }} tokenSeparators={[';']} value={q.accepted ?? []} onChange={(v) => onChange({ accepted: v })} open={false} placeholder={t('Type an answer and press Enter')} />
              </div>
              {q.type === 'number' && (
                <div>
                  <div style={{ marginBottom: 4 }}>{t('Tolerance (±)')}</div>
                  <InputNumber style={{ width: '100%' }} min={0} step={0.01} value={q.tolerance ?? 0} onChange={(v) => onChange({ tolerance: v ?? 0 })} />
                </div>
              )}
              <Typography.Text type="secondary" style={{ gridColumn: '1 / -1' }}>{t('Leave empty to score by hand.')}</Typography.Text>
            </div>
          )}
          {q.type === 'match' && (
            <div style={{ marginTop: 12 }}>
              <Typography.Text type="secondary">{t('Pairs. Students see both columns shuffled. Each correct pair earns 1 point.')}</Typography.Text>
              {(q.pairs ?? []).map((p, i) => (
                <div key={p.id ?? i} style={{ display: 'flex', gap: 8, alignItems: 'center', marginTop: 8 }}>
                  <Input value={p.left} onChange={(e) => onChange({ pairs: q.pairs!.map((x, j) => (j === i ? { ...x, left: e.target.value } : x)) })} />
                  <span>→</span>
                  <Input value={p.right} onChange={(e) => onChange({ pairs: q.pairs!.map((x, j) => (j === i ? { ...x, right: e.target.value } : x)) })} />
                  <Button type="text" size="small" icon={<CloseOutlined />} aria-label={t('Remove pair')} onClick={() => onChange({ pairs: q.pairs!.filter((_, j) => j !== i) })} />
                </div>
              ))}
              <Button type="link" icon={<PlusOutlined />} style={{ paddingLeft: 0 }} onClick={() => onChange({ pairs: [...(q.pairs ?? []), { left: '', right: '' }] })}>
                {t('Add pair')}
              </Button>
            </div>
          )}
          {q.type === 'long_text' && <Typography.Paragraph type="secondary" style={{ marginTop: 12, marginBottom: 0 }}>{t('Students type a longer answer. You score it by hand.')}</Typography.Paragraph>}
          {q.type === 'draw' && <Typography.Paragraph type="secondary" style={{ marginTop: 12, marginBottom: 0 }}>{t('Students upload a drawing or photo. You score it by hand.')}</Typography.Paragraph>}
          {q.type === 'essay' && <Typography.Paragraph type="secondary" style={{ marginTop: 12, marginBottom: 0 }}>{t('Students write one long document. You score it by hand.')}</Typography.Paragraph>}
        </>
      )}
    </Card>
  );
}

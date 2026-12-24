import { Alert, Button, Input, Modal, Select, Space, Tag, Upload, Card, Spin } from 'antd';
import { PaperClipOutlined, SaveOutlined } from '@ant-design/icons';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { api, enc, getCsrf } from '../api';
import { useI18n } from '../i18n';
import { useAction, useBeforeUnload, useLoad } from '../hooks';
import { Page, PageHeader } from '../components/PageHeader';
import { App as AntApp } from 'antd';
import { Hint, Keys } from '../hotkeys';

// The WYSIWYG Markdown editor (Toast UI, the same one the classic admin uses) is loaded from its
// CDN. If it cannot be loaded the page falls back to a plain Markdown text area (Figma 2.6), so
// saving always works.
const TUI_JS = 'https://uicdn.toast.com/editor/latest/toastui-editor-all.min.js';
const TUI_CSS = 'https://uicdn.toast.com/editor/latest/toastui-editor.min.css';
const TUI_CS = 'https://uicdn.toast.com/editor/latest/i18n/cs-cz.js';

function loadScript(src: string): Promise<void> {
  return new Promise((resolve, reject) => {
    if (document.querySelector(`script[src="${src}"]`)) return resolve();
    const s = document.createElement('script');
    s.src = src;
    s.onload = () => resolve();
    s.onerror = () => reject(new Error('load failed'));
    document.head.appendChild(s);
  });
}
function loadCss(href: string) {
  if (document.querySelector(`link[href="${href}"]`)) return;
  const l = document.createElement('link');
  l.rel = 'stylesheet';
  l.href = href;
  document.head.appendChild(l);
}

interface MaterialData {
  slug: string;
  title: string;
  body: string;
  class: { slug: string; title: string };
  topic: { slug: string; title: string };
}

export function MaterialEditor() {
  const { classSlug = '', topicSlug = '', materialSlug } = useParams();
  const { t, lang } = useI18n();
  const navigate = useNavigate();
  const run = useAction();
  const { message, modal } = AntApp.useApp();
  const isNew = !materialSlug;
  const base = `classes/${enc(classSlug)}/topics/${enc(topicSlug)}`;
  const topicUrl = `/newadmin/classes/${enc(classSlug)}/topics/${enc(topicSlug)}`;
  const material = useLoad<MaterialData>(isNew ? null : `${base}/materials/${enc(materialSlug!)}`);
  const ctx = useLoad<{ class: { title: string }; topic: { title: string } }>(isNew ? base : null);

  const [title, setTitle] = useState('');
  const [initialBody, setInitialBody] = useState<string | null>(isNew ? '' : null);
  const [fallback, setFallback] = useState(false);
  const [fallbackBody, setFallbackBody] = useState('');
  const [dirty, setDirty] = useState(false);
  const [saving, setSaving] = useState(false);
  const [leave, setLeave] = useState(false);
  const host = useRef<HTMLDivElement>(null);
  const editor = useRef<any>(null);
  const baseline = useRef({ title: '', body: '' });
  useBeforeUnload(dirty);

  useEffect(() => {
    if (material.data) {
      setTitle(material.data.title);
      setInitialBody(material.data.body);
      baseline.current = { title: material.data.title, body: material.data.body };
    }
  }, [material.data]);

  const getBody = useCallback(() => (editor.current ? (editor.current.getMarkdown() as string) : fallbackBody), [fallbackBody]);

  const uploadFile = useCallback(
    async (file: Blob & { name?: string }) => {
      const fd = new FormData();
      fd.append('file', file, (file as File).name || 'image.png');
      const res = await fetch(`/newadmin/api/${base}/uploads`, { method: 'POST', body: fd, headers: { 'X-CSRF-Token': getCsrf() }, credentials: 'same-origin' });
      const body = await res.json();
      if (!res.ok) throw new Error(body.error || 'Upload failed');
      return body as { filename: string; url: string };
    },
    [base],
  );

  // Boot the editor once the initial text is known.
  useEffect(() => {
    if (initialBody === null || !host.current) return;
    let cancelled = false;
    (async () => {
      try {
        loadCss(TUI_CSS);
        await loadScript(TUI_JS);
        if (lang === 'cs') await loadScript(TUI_CS).catch(() => {});
        if (cancelled || !host.current) return;
        const toastui = (window as any).toastui;
        editor.current = new toastui.Editor({
          el: host.current,
          height: '560px',
          initialEditType: 'wysiwyg',
          previewStyle: 'tab',
          usageStatistics: false,
          language: lang === 'cs' ? 'cs-CZ' : 'en-US',
          initialValue: initialBody,
          hooks: {
            addImageBlobHook: async (blob: Blob, callback: (url: string, alt: string) => void) => {
              try {
                const up = await uploadFile(blob as any);
                callback(up.url, up.filename);
              } catch (e) {
                message.error((e as Error).message);
              }
            },
          },
        });
        editor.current.on('change', () => setDirty(true));
      } catch {
        if (!cancelled) {
          setFallback(true);
          setFallbackBody(initialBody);
        }
      }
    })();
    return () => {
      cancelled = true;
      editor.current?.destroy?.();
      editor.current = null;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [initialBody]);

  const attach = async (file: File) => {
    try {
      const up = await uploadFile(file);
      const isImg = /\.(png|jpe?g|gif|webp|svg)$/i.test(up.filename);
      const md = isImg ? `![${up.filename}](${up.url})` : `[${up.filename}](${up.url})`;
      if (editor.current) editor.current.insertText(md);
      else setFallbackBody((b) => b + (b.endsWith('\n') || !b ? '' : '\n') + md + '\n');
      setDirty(true);
    } catch (e) {
      message.error((e as Error).message);
    }
    return false;
  };

  const save = async () => {
    if (!title.trim()) {
      message.error(t('Title cannot be empty.'));
      return;
    }
    setSaving(true);
    const body = getBody();
    const r = await run(() =>
      isNew ? api.post<{ slug: string }>(`${base}/materials`, { title, body }) : api.put<{ slug: string }>(`${base}/materials/${enc(materialSlug!)}`, { title, body }),
      t('Material saved.'),
    );
    setSaving(false);
    if (r.ok) {
      setDirty(false);
      if (isNew) navigate(`${topicUrl}/materials/${enc(r.data.slug)}`, { replace: true });
    }
  };

  const cancel = () => {
    if (dirty) setLeave(true);
    else navigate(topicUrl);
  };

  const classTitle = material.data?.class.title ?? ctx.data?.class.title ?? '…';
  const topicTitle = material.data?.topic.title ?? ctx.data?.topic.title ?? '…';
  if (material.error) return <Page><Alert type="error" showIcon message={material.error.message} /></Page>;

  return (
    <>
      <Keys map={{ 'ctrl+s': saving ? undefined : save }} />
      <PageHeader
        onBack={cancel}
        crumbs={[
          { title: t('Classes'), to: '/newadmin/classes' },
          { title: classTitle, to: `/newadmin/classes/${enc(classSlug)}` },
          { title: topicTitle, to: topicUrl },
          { title: title || t('New material') },
        ]}
        title={isNew ? t('New material') : t('Edit material')}
        extra={
          <Space>
            {dirty && <span style={{ color: '#faad14' }}>{t('Unsaved changes')}</span>}
            <Hint keys="backspace"><Button onClick={cancel}>{t('Cancel')}</Button></Hint>
            <Hint keys="ctrl+s">
              <Button type="primary" icon={<SaveOutlined />} loading={saving} onClick={save}>
                {t('Save')}
              </Button>
            </Hint>
          </Space>
        }
      />
      <Page>
        {(!isNew && !material.data) ? (
          <Spin />
        ) : (
          <Card styles={{ body: { padding: 0 } }}>
            <div style={{ padding: 16 }}>
              <div style={{ marginBottom: 4 }}>{t('Title')}</div>
              <Input
                value={title}
                onChange={(e) => {
                  setTitle(e.target.value);
                  setDirty(true);
                }}
                placeholder={t('Untitled material')}
              />
            </div>
            <div style={{ display: 'flex', justifyContent: 'flex-end', padding: '0 16px 8px' }}>
              <Upload showUploadList={false} beforeUpload={attach} accept=".png,.jpg,.jpeg,.gif,.webp,.svg,.pdf">
                <Button icon={<PaperClipOutlined />}>{t('Attach file')}</Button>
              </Upload>
            </div>
            {fallback ? (
              <div style={{ padding: '0 16px 16px' }}>
                <Alert type="warning" showIcon style={{ marginBottom: 8 }} message={t('The visual editor could not be loaded, so you are editing the Markdown text directly. Saving works as usual.')} />
                <Input.TextArea
                  value={fallbackBody}
                  onChange={(e) => {
                    setFallbackBody(e.target.value);
                    setDirty(true);
                  }}
                  autoSize={{ minRows: 18 }}
                  style={{ fontFamily: 'ui-monospace, Menlo, monospace' }}
                  aria-label={t('Material text (Markdown)')}
                />
              </div>
            ) : (
              <div ref={host} />
            )}
            <div style={{ padding: '12px 16px', color: 'var(--ant-color-text-tertiary)', borderTop: '1px solid var(--ant-color-split)' }}>{t('Drop or paste images straight into the text. Students see this material as soon as you save.')}</div>
          </Card>
        )}
      </Page>
      <Modal
        open={leave}
        title={t('Leave without saving?')}
        okText={t('Leave')}
        okButtonProps={{ danger: true }}
        cancelText={t('Keep editing')}
        onCancel={() => setLeave(false)}
        onOk={() => {
          setDirty(false);
          setLeave(false);
          navigate(topicUrl);
        }}
      >
        {t('Your changes to this material have not been saved.')}
      </Modal>
      <span hidden>
        <Tag />
        <Select />
        {modal ? '' : ''}
      </span>
    </>
  );
}

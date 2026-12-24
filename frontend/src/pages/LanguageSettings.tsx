import { Alert, Button, Card, Input, Select, Space, Typography } from 'antd';
import { useEffect, useState } from 'react';
import { api, enc } from '../api';
import { useAction, useLoad } from '../hooks';
import { useI18n } from '../i18n';

interface LangFile {
  code: string;
  json: string;
  customized: boolean;
}

/** Settings → Language: pick a language and edit its server-side strings (lang/<code>.json) as JSON. */
export function LanguageSettings() {
  const { t } = useI18n();
  const run = useAction();
  const { data: list } = useLoad<{ languages: { code: string; name: string }[] }>('languages');
  const [code, setCode] = useState<string | null>(null);
  const active = code ?? list?.languages[0]?.code ?? null;
  const { data: file, reload } = useLoad<LangFile>(active ? `languages/${enc(active)}` : null);
  const [text, setText] = useState('');
  const [error, setError] = useState('');

  useEffect(() => {
    if (file) {
      setText(file.json);
      setError('');
    }
  }, [file]);

  const check = (v: string) => {
    try {
      const d = JSON.parse(v);
      if (!d || typeof d !== 'object' || Array.isArray(d)) throw new Error();
      setError('');
    } catch {
      setError(t('The text is not valid JSON (an object is expected).'));
    }
  };
  const save = async () => {
    if (!active) return;
    const r = await run(() => api.put<LangFile>(`languages/${enc(active)}`, { json: text }), t('Saved.'));
    if (r.ok) reload();
    else if (r.error.field) setError(r.error.message);
  };
  const reset = async () => {
    if (!active) return;
    const r = await run(() => api.del<LangFile>(`languages/${enc(active)}`), t('Restored the original.'));
    if (r.ok) reload();
  };

  return (
    <Card title={t('Language')} style={{ maxWidth: 900 }}>
      <Typography.Paragraph type="secondary">
        {t('Texts shown to students and in server messages. Each key maps to its translation; keep the keys and any {placeholders} unchanged.')}
      </Typography.Paragraph>
      <Space direction="vertical" size={12} style={{ width: '100%' }}>
        <Select
          style={{ width: 240 }}
          value={active ?? undefined}
          loading={!list}
          onChange={setCode}
          options={list?.languages.map((l) => ({ value: l.code, label: `${l.name} (${l.code})` }))}
        />
        {file?.customized && <Alert type="info" showIcon message={t('This language has been edited. Reset restores the original file.')} />}
        <Input.TextArea
          value={text}
          rows={24}
          spellCheck={false}
          onChange={(e) => {
            setText(e.target.value);
            check(e.target.value);
          }}
          status={error ? 'error' : undefined}
          style={{ fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace', fontSize: 13 }}
        />
        {error && <Typography.Text type="danger">{error}</Typography.Text>}
        <Space>
          <Button type="primary" onClick={save} disabled={!file || !!error || text === file.json}>
            {t('Save')}
          </Button>
          <Button onClick={() => file && (setText(file.json), setError(''))} disabled={!file || text === file.json}>
            {t('Discard changes')}
          </Button>
          <Button danger onClick={reset} disabled={!file?.customized}>
            {t('Reset to original')}
          </Button>
        </Space>
      </Space>
    </Card>
  );
}

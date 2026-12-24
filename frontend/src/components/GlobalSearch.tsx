import { Input, Modal, Tag, Typography, type InputRef } from 'antd';
import { SearchOutlined } from '@ant-design/icons';
import { useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { api } from '../api';
import { useI18n } from '../i18n';
import { HintCaps, Keys } from '../hotkeys';

interface Hit {
  type: 'class' | 'topic' | 'material' | 'paper' | 'assignment' | 'student';
  title: string;
  sub: string;
  path: string;
}

/**
 * Site-wide search. Ctrl+F (⌘F) opens it and replaces the browser's find bar on purpose.
 * Mounted once in App, so it also works on the marking screen.
 */
export function GlobalSearch() {
  const { t } = useI18n();
  const navigate = useNavigate();
  const [open, setOpen] = useState(false);
  const [q, setQ] = useState('');
  const [hits, setHits] = useState<Hit[]>([]);
  const [busy, setBusy] = useState(false);
  const [active, setActive] = useState(0);
  const seq = useRef(0);
  const listRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<InputRef>(null);

  const label: Record<Hit['type'], string> = {
    class: t('Class'),
    topic: t('Topic'),
    material: t('Material'),
    paper: t('Paper'),
    assignment: t('Assignment'),
    student: t('Student'),
  };

  useEffect(() => {
    if (!open) return;
    const query = q.trim();
    if (!query) {
      setHits([]);
      return;
    }
    const mine = ++seq.current;
    setBusy(true);
    const id = window.setTimeout(() => {
      api
        .get<{ results: Hit[] }>(`search?q=${encodeURIComponent(query)}`)
        .then((r) => {
          if (mine !== seq.current) return;
          setHits(r.results);
          setActive(0);
        })
        .catch(() => mine === seq.current && setHits([]))
        .finally(() => mine === seq.current && setBusy(false));
    }, 150);
    return () => window.clearTimeout(id);
  }, [q, open]);

  // The dialog takes focus when it opens; keep handing it to the input for a moment so the first keys typed are not lost.
  useEffect(() => {
    if (!open) return;
    const timers = [0, 40, 120, 260, 450].map((ms) => window.setTimeout(() => inputRef.current?.focus(), ms));
    return () => timers.forEach((id) => window.clearTimeout(id));
  }, [open]);

  useEffect(() => {
    listRef.current?.querySelector<HTMLElement>('[data-active="true"]')?.scrollIntoView({ block: 'nearest' });
  }, [active]);

  const close = () => {
    setOpen(false);
    setQ('');
    setHits([]);
  };
  const go = (h?: Hit) => {
    if (!h) return;
    close();
    navigate(h.path);
  };

  return (
    <>
      <Keys map={{ search: () => setOpen(true) }} />
      <Modal open={open} onCancel={close} afterOpenChange={(o) => o && inputRef.current?.focus()} footer={null} closable={false} destroyOnClose width={560} styles={{ body: { padding: 0 } }} style={{ top: 80 }}>
        <Input
          ref={inputRef}
          autoFocus
          size="large"
          variant="borderless"
          prefix={<SearchOutlined />}
          value={q}
          placeholder={t('Search classes, topics, materials, papers, assignments, students')}
          onChange={(e) => setQ(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === 'ArrowDown') {
              e.preventDefault();
              setActive((a) => Math.min(a + 1, hits.length - 1));
            } else if (e.key === 'ArrowUp') {
              e.preventDefault();
              setActive((a) => Math.max(a - 1, 0));
            } else if (e.key === 'Enter') {
              e.preventDefault();
              go(hits[active]);
            }
          }}
          style={{ padding: '14px 16px', borderBottom: '1px solid var(--ant-color-split)' }}
          suffix={<HintCaps action="search" />}
        />
        <div ref={listRef} style={{ maxHeight: 360, overflowY: 'auto' }}>
          {hits.map((h, i) => (
            <div
              key={h.type + h.path}
              data-active={i === active}
              onMouseEnter={() => setActive(i)}
              onClick={() => go(h)}
              style={{ display: 'flex', gap: 12, alignItems: 'center', padding: '10px 16px', cursor: 'pointer', background: i === active ? 'var(--ant-color-fill-tertiary)' : undefined }}
            >
              <Tag style={{ margin: 0, minWidth: 84, textAlign: 'center' }}>{label[h.type]}</Tag>
              <div style={{ minWidth: 0 }}>
                <div style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{h.title}</div>
                {h.sub && (
                  <Typography.Text type="secondary" style={{ fontSize: 12 }}>
                    {h.sub}
                  </Typography.Text>
                )}
              </div>
            </div>
          ))}
          {q.trim() !== '' && !busy && hits.length === 0 && <div style={{ padding: 20, textAlign: 'center' }}><Typography.Text type="secondary">{t('Nothing found.')}</Typography.Text></div>}
        </div>
      </Modal>
    </>
  );
}

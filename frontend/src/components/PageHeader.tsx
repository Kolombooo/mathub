import { Breadcrumb, Tabs, Typography } from 'antd';
import type { ReactNode } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useIsMobile } from '../hooks';
import { Hint, Keys, TAB_KEYS, type KeyMap } from '../hotkeys';

export interface Crumb {
  title: string;
  to?: string;
}

/** White band under the top edge: breadcrumb, title row with actions, subtitle and optional tabs. */
export function PageHeader({
  crumbs,
  title,
  tag,
  extra,
  subtitle,
  tabs,
  activeTab,
  onTab,
  onBack,
  backDisabled,
}: {
  crumbs?: Crumb[];
  title: ReactNode;
  tag?: ReactNode;
  extra?: ReactNode;
  subtitle?: ReactNode;
  tabs?: { key: string; label: ReactNode }[];
  activeTab?: string;
  onTab?: (key: string) => void;
  /** Backspace goes here; defaults to the last breadcrumb that links somewhere. */
  onBack?: () => void;
  /** Turns Backspace off (e.g. while there are unsaved changes). */
  backDisabled?: boolean;
}) {
  const mobile = useIsMobile();
  const navigate = useNavigate();
  const parent = [...(crumbs ?? [])].reverse().find((c) => c.to);
  const goBack = backDisabled ? undefined : onBack ?? (parent?.to ? () => navigate(parent.to as string) : undefined);
  const keyMap: KeyMap = { back: goBack };
  tabs?.slice(0, TAB_KEYS.length).forEach((tb, i) => {
    keyMap[`tab.${i + 1}`] = tb.key === activeTab ? undefined : () => onTab?.(tb.key);
  });
  return (
    <div className="page-header" style={{ padding: mobile ? '12px 16px 0' : '12px 24px 0' }}>
      <Keys map={keyMap} />
      {crumbs && crumbs.length > 0 && (
        <Breadcrumb
          style={{ fontSize: 14 }}
          items={crumbs.map((c) => ({ title: c.to ? (c === parent && goBack ? <Hint action="back"><Link to={c.to}>{c.title}</Link></Hint> : <Link to={c.to}>{c.title}</Link>) : c.title }))}
        />
      )}
      <div className="page-header-row" style={{ flexWrap: 'wrap', paddingBottom: tabs ? 0 : 12, paddingTop: crumbs?.length ? 4 : 4 }}>
        <Typography.Title level={4} style={{ margin: 0, fontWeight: 500 }}>
          {title}
        </Typography.Title>
        {tag}
        <div style={{ flex: 1 }} />
        <div className="page-header-actions">{extra}</div>
      </div>
      {subtitle && <div style={{ color: 'var(--ant-color-text-tertiary)', paddingBottom: tabs ? 4 : 12 }}>{subtitle}</div>}
      {tabs && <Tabs activeKey={activeTab} onChange={onTab} items={tabs.map((tb, i) => ({ key: tb.key, label: i < TAB_KEYS.length ? <Hint action={`tab.${i + 1}`}><span>{tb.label}</span></Hint> : tb.label }))} style={{ marginBottom: 0 }} tabBarStyle={{ marginBottom: 0 }} />}
    </div>
  );
}

export function Page({ children, narrow }: { children: ReactNode; narrow?: boolean }) {
  const mobile = useIsMobile();
  return <div style={{ padding: mobile ? 12 : 24, maxWidth: narrow ? 1100 : undefined }}>{children}</div>;
}

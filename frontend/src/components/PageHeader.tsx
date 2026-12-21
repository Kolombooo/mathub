import { Breadcrumb, Tabs, Typography } from 'antd';
import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { useIsMobile } from '../hooks';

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
}: {
  crumbs?: Crumb[];
  title: ReactNode;
  tag?: ReactNode;
  extra?: ReactNode;
  subtitle?: ReactNode;
  tabs?: { key: string; label: ReactNode }[];
  activeTab?: string;
  onTab?: (key: string) => void;
}) {
  const mobile = useIsMobile();
  return (
    <div className="page-header" style={{ padding: mobile ? '12px 16px 0' : '12px 24px 0' }}>
      {crumbs && crumbs.length > 0 && (
        <Breadcrumb
          style={{ fontSize: 14 }}
          items={crumbs.map((c) => ({ title: c.to ? <Link to={c.to}>{c.title}</Link> : c.title }))}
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
      {tabs && <Tabs activeKey={activeTab} onChange={onTab} items={tabs.map((t) => ({ key: t.key, label: t.label }))} style={{ marginBottom: 0 }} tabBarStyle={{ marginBottom: 0 }} />}
    </div>
  );
}

export function Page({ children, narrow }: { children: ReactNode; narrow?: boolean }) {
  const mobile = useIsMobile();
  return <div style={{ padding: mobile ? 12 : 24, maxWidth: narrow ? 1100 : undefined }}>{children}</div>;
}

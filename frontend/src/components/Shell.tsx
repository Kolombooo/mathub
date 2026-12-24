import { Badge, Button, Drawer, Layout, Menu, Modal, Typography } from 'antd';
import {
  BookOutlined,
  ClockCircleOutlined,
  FileTextOutlined,
  DatabaseOutlined,
  HomeOutlined,
  IdcardOutlined,
  LogoutOutlined,
  MenuOutlined,
  UserOutlined,
} from '@ant-design/icons';
import { useState, type ReactNode } from 'react';
import { Link, Outlet, useLocation, useNavigate } from 'react-router-dom';
import { api } from '../api';
import { useApp } from '../app-context';
import { useI18n } from '../i18n';
import { useIsMobile } from '../hooks';
import { Hint, Keys, type KeyMap } from '../hotkeys';

function NavMenu({ onNavigate }: { onNavigate?: () => void }) {
  const { t } = useI18n();
  const { nav, session, setSession } = useApp();
  const loc = useLocation();
  const navigate = useNavigate();
  const [confirmOut, setConfirmOut] = useState(false);

  const p = loc.pathname;
  const classMatch = p.match(/^\/newadmin\/classes\/([^/]+)/);
  const selected = p === '/newadmin' ? 'today' : classMatch ? `class:${decodeURIComponent(classMatch[1])}` : p.startsWith('/newadmin/classes') ? 'classes' : p.startsWith('/newadmin/assignments') ? 'assignments' : p.startsWith('/newadmin/papers') ? 'papers' : p.startsWith('/newadmin/accounts') ? 'accounts' : p.startsWith('/newadmin/storage') ? 'storage' : p.startsWith('/newadmin/settings') ? 'settings' : '';

  const go = (to: string) => {
    navigate(to);
    onNavigate?.();
  };

  // Top links, in order; the number keys 1-9 (and 0 for the tenth) open them.
  const entries = [
    { key: 'today', to: '/newadmin', icon: <HomeOutlined />, label: <>{t('Today')}</> },
    { key: 'classes', to: '/newadmin/classes', icon: <BookOutlined />, label: <>{t('Classes')}</> },
    ...nav.classes.map((c) => ({
      key: `class:${c.slug}`,
      to: `/newadmin/classes/${encodeURIComponent(c.slug)}`,
      icon: undefined,
      label: <span style={{ paddingLeft: 24 }}>{c.title}</span>,
    })),
    {
      key: 'assignments',
      to: '/newadmin/assignments',
      icon: <ClockCircleOutlined />,
      label: (
        <span style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between' }}>
          {t('Assignments')}
          {nav.toMark > 0 && <Badge count={nav.toMark} overflowCount={999} />}
        </span>
      ),
    },
    { key: 'papers', to: '/newadmin/papers', icon: <FileTextOutlined />, label: <>{t('Papers')}</> },
    ...(nav.accountsEnabled ? [{ key: 'accounts', to: '/newadmin/accounts', icon: <IdcardOutlined />, label: <>{t('Accounts')}</> }] : []),
  ];
  const numberKey = (i: number) => (i < 10 ? `nav.${i + 1}` : null);
  const keyMap: KeyMap = {};
  entries.forEach((en, i) => {
    const k = numberKey(i);
    if (k) keyMap[k] = () => go(en.to);
  });
  const mainItems = entries.map((en, i) => ({
    key: en.key,
    icon: en.icon,
    label: (
      <Hint action={numberKey(i)}>
        <span style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 8 }}>{en.label}</span>
      </Hint>
    ),
    onClick: () => go(en.to),
  }));

  const bottomItems = [
    { key: 'storage', icon: <DatabaseOutlined />, label: t('Storage'), onClick: () => go('/newadmin/storage') },
    { key: 'settings', icon: <UserOutlined />, label: t('Settings'), onClick: () => go('/newadmin/settings') },
    { key: 'logout', icon: <LogoutOutlined />, label: t('Log out'), onClick: () => setConfirmOut(true) },
  ];

  return (
    <div style={{ display: 'flex', flexDirection: 'column', height: '100%' }}>
      <div style={{ padding: '18px 24px' }}>
        <Typography.Title level={4} style={{ margin: 0, fontWeight: 500 }}>
          <Link to="/newadmin" style={{ color: 'inherit' }} onClick={onNavigate}>
            MatHub
          </Link>
        </Typography.Title>
      </div>
      <Keys map={keyMap} />
      <Menu mode="inline" selectedKeys={[selected]} items={mainItems} style={{ borderInlineEnd: 0 }} />
      <div style={{ flex: 1 }} />
      <Menu mode="inline" selectable={false} items={bottomItems} style={{ borderInlineEnd: 0 }} />
      <Modal
        open={confirmOut}
        title={t('Log out?')}
        okText={t('Log out')}
        cancelText={t('Cancel')}
        onCancel={() => setConfirmOut(false)}
        onOk={async () => {
          const s = await api.post('logout');
          setConfirmOut(false);
          setSession(s);
        }}
      >
        {t('Your student records are locked again until you log in.')}
      </Modal>
      <span hidden>{session.username}</span>
    </div>
  );
}

export function Shell(): ReactNode {
  const mobile = useIsMobile();
  const [open, setOpen] = useState(false);
  return (
    <Layout style={{ minHeight: '100vh' }}>
      {mobile ? (
        <>
          <div className="mobile-bar">
            <Button type="text" icon={<MenuOutlined />} aria-label="Menu" onClick={() => setOpen(true)} />
            <Typography.Text strong style={{ fontSize: 16 }}>
              MatHub
            </Typography.Text>
          </div>
          <Drawer placement="left" open={open} onClose={() => setOpen(false)} width={240} styles={{ body: { padding: 0 } }} closable={false}>
            <NavMenu onNavigate={() => setOpen(false)} />
          </Drawer>
        </>
      ) : (
        <Layout.Sider width={208} theme="light" className="app-sider" style={{ position: 'sticky', top: 0, height: '100vh', overflow: 'auto' }}>
          <NavMenu />
        </Layout.Sider>
      )}
      <Layout.Content style={{ minWidth: 0 }}>
        <Outlet />
      </Layout.Content>
    </Layout>
  );
}

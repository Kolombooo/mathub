import { Badge, Button, Drawer, Dropdown, Layout, Menu, Modal, Typography } from 'antd';
import {
  BookOutlined,
  ClockCircleOutlined,
  FileTextOutlined,
  GlobalOutlined,
  DatabaseOutlined,
  HomeOutlined,
  LogoutOutlined,
  MenuOutlined,
  BulbOutlined,
  UserOutlined,
} from '@ant-design/icons';
import { useState, type ReactNode } from 'react';
import { Link, Outlet, useLocation, useNavigate } from 'react-router-dom';
import { api } from '../api';
import { useApp } from '../app-context';
import { useI18n } from '../i18n';
import { useTheme } from '../theme';
import { useIsMobile } from '../hooks';

function NavMenu({ onNavigate }: { onNavigate?: () => void }) {
  const { t, lang, setLang } = useI18n();
  const { mode, setMode } = useTheme();
  const { nav, session, setSession } = useApp();
  const loc = useLocation();
  const navigate = useNavigate();
  const [confirmOut, setConfirmOut] = useState(false);

  const p = loc.pathname;
  const classMatch = p.match(/^\/newadmin\/classes\/([^/]+)/);
  const selected = p === '/newadmin' ? 'today' : classMatch ? `class:${decodeURIComponent(classMatch[1])}` : p.startsWith('/newadmin/classes') ? 'classes' : p.startsWith('/newadmin/assignments') ? 'assignments' : p.startsWith('/newadmin/papers') ? 'papers' : p.startsWith('/newadmin/storage') ? 'storage' : p.startsWith('/newadmin/settings') ? 'settings' : '';

  const go = (to: string) => {
    navigate(to);
    onNavigate?.();
  };

  const themeLabel = mode === 'system' ? t('System theme') : mode === 'dark' ? t('Dark theme') : t('Light theme');
  const nextMode = mode === 'system' ? 'light' : mode === 'light' ? 'dark' : 'system';

  const mainItems = [
    { key: 'today', icon: <HomeOutlined />, label: t('Today'), onClick: () => go('/newadmin') },
    { key: 'classes', icon: <BookOutlined />, label: t('Classes'), onClick: () => go('/newadmin/classes') },
    ...nav.classes.map((c) => ({
      key: `class:${c.slug}`,
      label: <span style={{ paddingLeft: 24 }}>{c.title}</span>,
      onClick: () => go(`/newadmin/classes/${encodeURIComponent(c.slug)}`),
    })),
    {
      key: 'assignments',
      icon: <ClockCircleOutlined />,
      label: (
        <span style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between' }}>
          {t('Assignments')}
          {nav.toMark > 0 && <Badge count={nav.toMark} overflowCount={999} />}
        </span>
      ),
      onClick: () => go('/newadmin/assignments'),
    },
    { key: 'papers', icon: <FileTextOutlined />, label: t('Papers'), onClick: () => go('/newadmin/papers') },
  ];

  const bottomItems = [
    {
      key: 'lang',
      icon: <GlobalOutlined />,
      label: (
        <Dropdown
          trigger={['click']}
          menu={{
            selectedKeys: [lang],
            items: [
              { key: 'en', label: 'English', onClick: () => setLang('en') },
              { key: 'cs', label: 'Čeština', onClick: () => setLang('cs') },
            ],
          }}
        >
          <span style={{ display: 'block' }}>{lang === 'cs' ? 'Čeština' : 'English'}</span>
        </Dropdown>
      ),
    },
    { key: 'theme', icon: <BulbOutlined />, label: themeLabel, onClick: () => setMode(nextMode) },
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

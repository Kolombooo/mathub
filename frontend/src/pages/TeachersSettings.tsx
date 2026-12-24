import { Button, Card, Form, Input, Modal, Popconfirm, Space, Table, Tag, Typography } from 'antd';
import { useState } from 'react';
import { api, enc, type Session } from '../api';
import { useApp } from '../app-context';
import { useAction, useLoad } from '../hooks';
import { useI18n } from '../i18n';

interface Teacher {
  username: string;
  name: string;
  superuser: boolean;
}

/** Settings → Teachers (superuser only): add, rename and remove teacher accounts, reset their passwords. */
export function TeachersSettings() {
  const { t } = useI18n();
  const run = useAction();
  const { session, setSession } = useApp();
  const { data, reload } = useLoad<{ teachers: Teacher[] }>('teachers');
  const [editing, setEditing] = useState<Teacher | 'new' | null>(null);
  const [form] = Form.useForm();

  const open = (v: Teacher | 'new') => {
    form.resetFields();
    if (v !== 'new') form.setFieldsValue({ username: v.username, name: v.name });
    setEditing(v);
  };
  const submit = async () => {
    const v = await form.validateFields();
    const isNew = editing === 'new';
    const r = isNew
      ? await run(() => api.post('teachers', v), t('Teacher added.'))
      : await run(() => api.put(`teachers/${enc((editing as Teacher).username)}`, { name: v.name, password: v.password ?? '' }), t('Changes saved.'));
    if (!r.ok) {
      if (r.error.field) form.setFields([{ name: r.error.field, errors: [r.error.message] }]);
      return;
    }
    setEditing(null);
    reload();
    // The superuser may have renamed themselves.
    if (!isNew && (editing as Teacher).username === session.username) {
      const s = await api.get<Session>('session');
      setSession(s);
    }
  };

  return (
    <Card title={t('Teachers')} style={{ maxWidth: 720 }} extra={<Button type="primary" onClick={() => open('new')}>{t('Add teacher')}</Button>}>
      <Typography.Paragraph type="secondary">
        {t('Teacher accounts can sign in, mark work and see student records. Only the superuser manages accounts. Marked work is signed with the name of the teacher who marked it.')}
      </Typography.Paragraph>
      <Table<Teacher>
        rowKey="username"
        loading={!data}
        dataSource={data?.teachers ?? []}
        pagination={false}
        columns={[
          { title: t('Name'), render: (_: unknown, r) => <>{r.name} {r.superuser && <Tag color="blue">{t('Superuser')}</Tag>}</> },
          { title: t('Username'), dataIndex: 'username' },
          {
            align: 'right',
            render: (_: unknown, r) => (
              <Space>
                <Button size="small" onClick={() => open(r)}>{t('Edit')}</Button>
                {!r.superuser && (
                  <Popconfirm
                    title={t('Remove this teacher account?')}
                    description={t('Their marks stay and keep their name.')}
                    okButtonProps={{ danger: true }}
                    onConfirm={async () => {
                      if ((await run(() => api.del(`teachers/${enc(r.username)}`))).ok) reload();
                    }}
                  >
                    <Button size="small" danger>{t('Remove')}</Button>
                  </Popconfirm>
                )}
              </Space>
            ),
          },
        ]}
      />
      <Modal
        open={editing !== null}
        title={editing === 'new' ? t('Add teacher') : t('Edit teacher')}
        okText={t('Save')}
        cancelText={t('Cancel')}
        onCancel={() => setEditing(null)}
        onOk={submit}
        destroyOnClose
      >
        <Form form={form} layout="vertical" autoComplete="off">
          <Form.Item name="username" label={t('Username')} extra={editing === 'new' ? undefined : t('Username cannot be changed.')} rules={[{ required: true }]}>
            <Input disabled={editing !== 'new'} autoComplete="off" />
          </Form.Item>
          <Form.Item name="name" label={t('Name')} rules={[{ required: true, message: t('Name is required.') }]}>
            <Input />
          </Form.Item>
          <Form.Item
            name="password"
            label={editing === 'new' ? t('Password') : t('New password (leave empty to keep)')}
            extra={t('At least 8 characters.')}
            rules={editing === 'new' ? [{ required: true, min: 8, message: t('New password must be at least 8 characters.') }] : [{ min: 8, message: t('New password must be at least 8 characters.') }]}
          >
            <Input.Password autoComplete="new-password" />
          </Form.Item>
        </Form>
      </Modal>
    </Card>
  );
}

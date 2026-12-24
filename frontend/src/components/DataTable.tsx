import { ColumnsType } from 'antd/es/table';
import { Button, Checkbox, DatePicker, Divider, Empty, Input, InputNumber, Modal, Popover, Select, Space, Table, Typography } from 'antd';
import { FilterOutlined, TableOutlined, HolderOutlined, DeleteOutlined, PlusOutlined } from '@ant-design/icons';
import dayjs from 'dayjs';
import { useMemo, useState, type ReactNode } from 'react';
import { useI18n } from '../i18n';
import { useIsMobile } from '../hooks';
import { Hint, Keys } from '../hotkeys';

/**
 * One filter system for every table (Figma section 7): a search box, a Filter panel that offers
 * a control suited to each column's kind, a Columns picker, and a "view" select.
 */
export type ColKind = 'text' | 'number' | 'select' | 'date' | 'none';

export interface Col<T> {
  key: string;
  title: ReactNode;
  /** Plain-text title for the filter panel (defaults to `title` when it is a string). */
  label?: string;
  kind?: ColKind;
  /** Value used for filtering, sorting and search. */
  value?: (row: T) => string | number | null | undefined;
  render?: (row: T) => ReactNode;
  /** For `select` columns: options (defaults to the distinct values). */
  options?: { value: string; label: string }[];
  width?: number | string;
  align?: 'left' | 'right' | 'center';
  sortable?: boolean;
  hidden?: boolean; // hidden by default in the Columns picker
  fixed?: 'right';
}

export interface View<T> {
  value: string;
  label: string;
  /** Narrow and/or order rows; the default view keeps the data as it is. */
  apply?: (rows: T[]) => T[];
}

type Op = 'is' | 'unset' | 'above' | 'below';
/** One filter condition: `column operator value`. All conditions are combined with AND. */
interface Condition {
  id: number;
  col?: string;
  op: Op;
  value?: any;
}

const opsFor = (kind?: ColKind): Op[] => (kind === 'number' || kind === 'date' ? ['is', 'unset', 'above', 'below'] : ['is', 'unset']);

const isActive = (c: Condition) => !!c.col && (c.op === 'unset' || (c.value != null && c.value !== ''));

let conditionId = 0;

export function DataTable<T extends object>({
  rows,
  rowKey,
  columns,
  searchPlaceholder,
  views,
  countLabel,
  loading,
  empty,
  footer,
  draggable,
  onReorder,
  rowSelection,
  pageSize,
  extraToolbar,
  onRowClick,
  searchValue,
}: {
  rows: T[];
  rowKey: (row: T) => string;
  columns: Col<T>[];
  searchPlaceholder: string;
  views?: View<T>[];
  countLabel: (n: number) => string;
  loading?: boolean;
  /** Shown when there is nothing at all (not when filters hide everything). */
  empty?: ReactNode;
  footer?: ReactNode;
  draggable?: boolean;
  onReorder?: (orderedKeys: string[]) => void;
  rowSelection?: { selected: string[]; onChange: (keys: string[]) => void };
  pageSize?: number;
  extraToolbar?: ReactNode;
  onRowClick?: (row: T) => void;
  searchValue?: (row: T) => string;
}) {
  const { t, lang } = useI18n();
  const mobile = useIsMobile();
  const [search, setSearch] = useState('');
  const [conditions, setConditions] = useState<Condition[]>([]);
  const [filterOpen, setFilterOpen] = useState(false);
  const [viewKey, setViewKey] = useState(views?.[0]?.value ?? '');
  const [shown, setShown] = useState<Record<string, boolean>>(() => Object.fromEntries(columns.map((c) => [c.key, !c.hidden])));
  const [dragKey, setDragKey] = useState<string | null>(null);

  const valueOf = (c: Col<T>, r: T) => (c.value ? c.value(r) : ((r as any)[c.key] as any));

  const filtered = useMemo(() => {
    let out = rows;
    const view = views?.find((v) => v.value === viewKey);
    if (view?.apply) out = view.apply(out);
    const q = search.trim().toLowerCase();
    if (q) {
      out = out.filter((r) => (searchValue ? searchValue(r) : columns.map((c) => String(valueOf(c, r) ?? '')).join(' ')).toLowerCase().includes(q));
    }
    for (const cond of conditions) {
      if (!isActive(cond)) continue;
      const c = columns.find((x) => x.key === cond.col);
      if (!c) continue;
      out = out.filter((r) => {
        const v = valueOf(c, r);
        const empty = v == null || v === '';
        if (cond.op === 'unset') return empty;
        if (empty) return false;
        const f = cond.value;
        switch (c.kind) {
          case 'text':
            return String(v).toLowerCase().includes(String(f).toLowerCase());
          case 'select':
            return String(v) === String(f);
          case 'number': {
            const n = Number(v);
            return cond.op === 'is' ? n === f : cond.op === 'above' ? n > f : n < f;
          }
          case 'date': {
            const d = dayjs.unix(Number(v));
            if (cond.op === 'is') return d.isSame(f, 'day');
            return cond.op === 'above' ? d.isAfter(f.endOf('day')) : d.isBefore(f.startOf('day'));
          }
          default:
            return true;
        }
      });
    }
    return out;
  }, [rows, views, viewKey, search, conditions, columns, searchValue]);

  const activeFilters = conditions.filter(isActive).length;

  const filterable = columns.filter((c) => c.kind && c.kind !== 'none');
  const labelOf = (c: Col<T>) => c.label ?? (typeof c.title === 'string' ? c.title : c.key);
  const opLabel: Record<Op, string> = { is: t('is'), unset: t('is not set'), above: t('is above'), below: t('is below') };
  const update = (id: number, patch: Partial<Condition>) => setConditions((cs) => cs.map((c) => (c.id === id ? { ...c, ...patch } : c)));

  const valueControl = (cond: Condition, c: Col<T> | undefined) => {
    if (!c || cond.op === 'unset') return <Input disabled style={{ flex: 1, minWidth: 0 }} />;
    const style = { flex: 1, minWidth: 0 };
    if (c.kind === 'select') {
      const options = c.options ?? [...new Set(rows.map((r) => String(valueOf(c, r) ?? '')))].filter(Boolean).map((v) => ({ value: v, label: v }));
      return <Select showSearch optionFilterProp="label" style={style} options={options} value={cond.value} onChange={(v) => update(cond.id, { value: v })} />;
    }
    if (c.kind === 'number') return <InputNumber style={style} value={cond.value} onChange={(v) => update(cond.id, { value: v })} />;
    if (c.kind === 'date') return <DatePicker style={style} value={cond.value ?? null} onChange={(v) => update(cond.id, { value: v })} />;
    return <Input allowClear style={style} value={cond.value ?? ''} onChange={(e) => update(cond.id, { value: e.target.value })} />;
  };

  const filterPanel = (
    <div>
      {conditions.length === 0 && <Typography.Paragraph type="secondary">{t('No filter conditions yet.')}</Typography.Paragraph>}
      {conditions.map((cond, i) => {
        const c = filterable.find((x) => x.key === cond.col);
        return (
          <div key={cond.id}>
            {i > 0 && (
              <Typography.Text type="secondary" style={{ display: 'block', fontSize: 12, margin: '2px 0 2px 4px' }}>
                {t('AND')}
              </Typography.Text>
            )}
            <div style={{ display: 'flex', flexWrap: mobile ? 'wrap' : 'nowrap', gap: 8, alignItems: 'center', marginBottom: 6 }}>
              <Select
                style={{ width: mobile ? '100%' : 170 }}
                placeholder={t('Column')}
                value={cond.col}
                options={filterable.map((x) => ({ value: x.key, label: labelOf(x) }))}
                onChange={(key) => {
                  const next = filterable.find((x) => x.key === key);
                  update(cond.id, { col: key, op: opsFor(next?.kind).includes(cond.op) ? cond.op : 'is', value: undefined });
                }}
              />
              <Select
                style={{ width: mobile ? 130 : 140 }}
                value={cond.op}
                options={opsFor(c?.kind).map((o) => ({ value: o, label: opLabel[o] }))}
                onChange={(op) => update(cond.id, { op })}
              />
              {valueControl(cond, c)}
              <Button type="text" danger icon={<DeleteOutlined />} aria-label={t('Delete')} onClick={() => setConditions((cs) => cs.filter((x) => x.id !== cond.id))} />
            </div>
          </div>
        );
      })}
      <Button type="dashed" icon={<PlusOutlined />} style={{ marginTop: 4 }} onClick={() => setConditions((cs) => [...cs, { id: ++conditionId, op: 'is' }])}>
        {t('Add condition')}
      </Button>
    </div>
  );

  const columnsPanel = (
    <div style={{ minWidth: 160 }}>
      {columns.map((c) => (
        <div key={c.key}>
          <Checkbox checked={shown[c.key]} onChange={(e) => setShown({ ...shown, [c.key]: e.target.checked })}>
            {c.label ?? (typeof c.title === 'string' ? c.title : c.key)}
          </Checkbox>
        </div>
      ))}
    </div>
  );

  const antColumns: ColumnsType<T> = columns
    .filter((c) => shown[c.key])
    .map((c) => ({
      key: c.key,
      title: c.title,
      width: c.width,
      align: c.align,
      fixed: c.fixed,
      sorter: c.sortable === false || c.kind === 'none' ? undefined : (a: T, b: T) => {
        const x = valueOf(c, a);
        const y = valueOf(c, b);
        if (typeof x === 'number' && typeof y === 'number') return x - y;
        return String(x ?? '').localeCompare(String(y ?? ''), lang);
      },
      render: (_: unknown, r: T) => (c.render ? c.render(r) : String(valueOf(c, r) ?? '—')),
    }));

  if (draggable) {
    antColumns.unshift({
      key: '__drag',
      title: '',
      width: 32,
      render: () => <HolderOutlined style={{ cursor: 'grab', color: 'var(--ant-color-text-tertiary)' }} />,
    });
  }

  const nothingAtAll = rows.length === 0 && !loading;
  const nothingMatches = !nothingAtAll && filtered.length === 0 && !loading;

  const move = (fromKey: string, toKey: string) => {
    if (fromKey === toKey || !onReorder) return;
    const keys = rows.map(rowKey);
    const from = keys.indexOf(fromKey);
    const to = keys.indexOf(toKey);
    if (from < 0 || to < 0) return;
    keys.splice(to, 0, keys.splice(from, 1)[0]);
    onReorder(keys);
  };

  return (
    <div className="data-table">
      {!nothingAtAll && (
        <div className="data-toolbar">
          <Input.Search allowClear placeholder={searchPlaceholder} value={search} onChange={(e) => setSearch(e.target.value)} style={{ width: mobile ? '100%' : 240 }} />
          <Keys map={{ filter: () => setFilterOpen(true) }} />
          <Hint action="filter">
            <Button icon={<FilterOutlined />} type={activeFilters ? 'primary' : 'default'} ghost={!!activeFilters} onClick={() => setFilterOpen(true)}>
              {t('Filter')}
              {activeFilters ? ` (${activeFilters})` : ''}
            </Button>
          </Hint>
          <Modal
            open={filterOpen}
            title={t('Filter')}
            width={680}
            onCancel={() => setFilterOpen(false)}
            footer={[
              <Button key="clear" className="no-key-cap" onClick={() => setConditions([])} disabled={conditions.length === 0}>
                {t('Clear filters')}
              </Button>,
              <Button key="close" type="primary" onClick={() => setFilterOpen(false)}>
                {t('Close')}
              </Button>,
            ]}
          >
            {filterPanel}
          </Modal>
          <Popover trigger="click" placement="bottomLeft" content={columnsPanel} title={t('Columns')}>
            <Button icon={<TableOutlined />}>{t('Columns')}</Button>
          </Popover>
          {views && views.length > 0 && <Select value={viewKey} onChange={setViewKey} options={views.map((v) => ({ value: v.value, label: v.label }))} style={{ minWidth: 160 }} />}
          {extraToolbar}
          <div style={{ flex: 1 }} />
          <Typography.Text type="secondary">{countLabel(filtered.length)}</Typography.Text>
        </div>
      )}
      {nothingAtAll ? (
        <div style={{ padding: '48px 0' }}>{empty ?? <Empty description={t('Nothing here yet')} />}</div>
      ) : (
        <Table<T>
          size="middle"
          loading={loading}
          rowKey={rowKey}
          columns={antColumns}
          dataSource={filtered}
          scroll={{ x: 'max-content' }}
          pagination={pageSize && filtered.length > pageSize ? { pageSize, showSizeChanger: false, hideOnSinglePage: true } : false}
          rowSelection={
            rowSelection
              ? { selectedRowKeys: rowSelection.selected, onChange: (keys) => rowSelection.onChange(keys as string[]) }
              : undefined
          }
          onRow={(r) => ({
            onClick: onRowClick ? () => onRowClick(r) : undefined,
            draggable: draggable || undefined,
            onDragStart: draggable ? () => setDragKey(rowKey(r)) : undefined,
            onDragOver: draggable ? (e) => e.preventDefault() : undefined,
            onDrop: draggable ? () => dragKey && move(dragKey, rowKey(r)) : undefined,
            onDragEnd: draggable ? () => setDragKey(null) : undefined,
          })}
          locale={{
            emptyText: nothingMatches ? (
              <Empty description={t('Nothing matches the filters')}>
                <Button
                  onClick={() => {
                    setConditions([]);
                    setSearch('');
                    setViewKey(views?.[0]?.value ?? '');
                  }}
                >
                  {t('Clear filters')}
                </Button>
              </Empty>
            ) : undefined,
          }}
        />
      )}
      {footer && !nothingAtAll && (
        <>
          <Divider style={{ margin: 0 }} />
          <div style={{ padding: '12px 16px', color: 'var(--ant-color-text-tertiary)' }}>{footer}</div>
        </>
      )}
    </div>
  );
}

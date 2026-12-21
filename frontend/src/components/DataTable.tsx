import { ColumnsType } from 'antd/es/table';
import { Button, Checkbox, DatePicker, Divider, Empty, Input, InputNumber, Popover, Select, Space, Table, Typography } from 'antd';
import { FilterOutlined, TableOutlined, HolderOutlined } from '@ant-design/icons';
import dayjs from 'dayjs';
import { useMemo, useState, type ReactNode } from 'react';
import { useI18n } from '../i18n';
import { useIsMobile } from '../hooks';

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

type FilterState = Record<string, any>;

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
  const [filters, setFilters] = useState<FilterState>({});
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
    for (const c of columns) {
      const f = filters[c.key];
      if (f == null || f === '' || (Array.isArray(f) && f.length === 0)) continue;
      out = out.filter((r) => {
        const v = valueOf(c, r);
        switch (c.kind) {
          case 'text':
            return String(v ?? '').toLowerCase().includes(String(f).toLowerCase());
          case 'select':
            return (f as string[]).includes(String(v ?? ''));
          case 'number': {
            const n = typeof v === 'number' ? v : Number(v);
            if (f.min != null && !(n >= f.min)) return false;
            if (f.max != null && !(n <= f.max)) return false;
            return true;
          }
          case 'date': {
            if (v == null) return false;
            const d = dayjs.unix(Number(v));
            return (!f[0] || !d.isBefore(f[0].startOf('day'))) && (!f[1] || !d.isAfter(f[1].endOf('day')));
          }
          default:
            return true;
        }
      });
    }
    return out;
  }, [rows, views, viewKey, search, filters, columns, searchValue]);

  const activeFilters = Object.values(filters).filter((f) => f != null && f !== '' && !(Array.isArray(f) && f.length === 0) && !(typeof f === 'object' && !Array.isArray(f) && f.min == null && f.max == null && !('0' in f))).length;

  const filterable = columns.filter((c) => c.kind && c.kind !== 'none');
  const filterPanel = (
    <div style={{ width: mobile ? 260 : 320, maxHeight: 420, overflow: 'auto' }}>
      {filterable.map((c) => {
        const label = c.label ?? (typeof c.title === 'string' ? c.title : c.key);
        let control: ReactNode = null;
        if (c.kind === 'text') control = <Input allowClear value={filters[c.key] ?? ''} onChange={(e) => setFilters({ ...filters, [c.key]: e.target.value })} />;
        if (c.kind === 'select') {
          const options = c.options ?? [...new Set(rows.map((r) => String(valueOf(c, r) ?? '')))].filter(Boolean).map((v) => ({ value: v, label: v }));
          control = <Select mode="multiple" allowClear style={{ width: '100%' }} options={options} value={filters[c.key] ?? []} onChange={(v) => setFilters({ ...filters, [c.key]: v })} />;
        }
        if (c.kind === 'number')
          control = (
            <Space.Compact style={{ width: '100%' }}>
              <InputNumber style={{ width: '50%' }} placeholder={t('From')} value={filters[c.key]?.min} onChange={(v) => setFilters({ ...filters, [c.key]: { ...filters[c.key], min: v } })} />
              <InputNumber style={{ width: '50%' }} placeholder={t('To')} value={filters[c.key]?.max} onChange={(v) => setFilters({ ...filters, [c.key]: { ...filters[c.key], max: v } })} />
            </Space.Compact>
          );
        if (c.kind === 'date') control = <DatePicker.RangePicker style={{ width: '100%' }} value={filters[c.key] ?? null} onChange={(v) => setFilters({ ...filters, [c.key]: v })} />;
        return (
          <div key={c.key} style={{ marginBottom: 12 }}>
            <Typography.Text type="secondary" style={{ fontSize: 12 }}>
              {label}
            </Typography.Text>
            {control}
          </div>
        );
      })}
      <Button size="small" onClick={() => setFilters({})} disabled={!activeFilters}>
        {t('Clear filters')}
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
          <Popover trigger="click" placement="bottomLeft" content={filterPanel} title={t('Filter')}>
            <Button icon={<FilterOutlined />} type={activeFilters ? 'primary' : 'default'} ghost={!!activeFilters}>
              {t('Filter')}
              {activeFilters ? ` (${activeFilters})` : ''}
            </Button>
          </Popover>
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
                    setFilters({});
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

import { CalendarClock, ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Checkbox } from '@/components/ui/input';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { TemperatureTag } from '@/features/leads/TemperatureTag';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatRelative } from '@/lib/format';
import type { ContactListRow } from '../api';
import type { Business } from '../business';
import { rfmTone } from '../labels';
import { type ColumnKey, defaultColumns } from './columns';
import { ConsentIcons } from './ConsentIcons';
import { shortDateTime } from './dates';
import { lastMessageSummary } from './lastMessage';

interface RowsProps {
    rows: ContactListRow[];
    business: Business;
    /** null: sin casillas (el rol no tiene acciones masivas). */
    selected: ReadonlySet<string> | null;
    onToggle: (id: string) => void;
    onTogglePage: () => void;
    /** Las columnas elegidas (0.61.0); sin ellas, las de fábrica. */
    columns?: ColumnKey[];
}

/**
 * Las filas de la lista de personas: tabla desde la tableta y tarjetas en el celular (el mismo dato, sin desbordar).
 * Tienda: grupo según sus compras, cuántas compras, total y última compra. Servicios: en qué va su lead, la temperatura,
 * el valor y la próxima cita. Las dos: por qué canales se le puede escribir.
 */
export function ContactRows(props: RowsProps) {
    return (
        <>
            <div className="igr:hidden igr:md:block">
                <ContactTable {...props} />
            </div>
            <ul className="igr:divide-y igr:md:hidden">
                {props.rows.map((c) => (
                    <MobileRow key={c.id} row={c} business={props.business} selected={props.selected} onToggle={props.onToggle} />
                ))}
            </ul>
        </>
    );
}

function ContactTable({ rows, business, selected, onToggle, onTogglePage, columns }: RowsProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const pageIds = rows.map((r) => r.id);
    const chosen = selected === null ? 0 : pageIds.filter((id) => selected.has(id)).length;
    const shown = columns ?? defaultColumns(business);
    // En la tableta, las tres primeras; el resto desde el escritorio (la tabla igual desplaza de lado). La ciudad, desde 1536 px: en
    // 1280 la lista se cortaba. A quien eligió sus columnas se le muestran todas.
    const factory = shown.join() === defaultColumns(business).join();
    const reach = (key: ColumnKey, i: number) => (i < 3 ? undefined : factory && key === 'city' ? 'igr:hidden igr:2xl:table-cell' : 'igr:hidden igr:lg:table-cell');

    return (
        <Table>
            <THead>
                <TR>
                    {selected !== null ? (
                        <TH className="igr:w-10 igr:pr-0">
                            <Checkbox
                                aria-label={t('contacts.bulk.selectPage')}
                                checked={chosen > 0 && chosen === pageIds.length}
                                indeterminate={chosen > 0 && chosen < pageIds.length}
                                onChange={onTogglePage}
                            />
                        </TH>
                    ) : null}
                    <TH className={FLEXIBLE.person}>{t('contacts.columns.person')}</TH>
                    {shown.map((key, i) => (
                        <TH key={key} className={cn(NUMERIC.has(key) && 'igr:text-right', 'igr:whitespace-nowrap', key === 'lastMessage' && FLEXIBLE.lastMessage, reach(key, i))}>
                            {t(`contacts.columns.${key}`)}
                        </TH>
                    ))}
                </TR>
            </THead>
            <TBody>
                {rows.map((c) => {
                    const isSelected = selected?.has(c.id) ?? false;
                    return (
                        <TR
                            key={c.id}
                            className={cn('igr:cursor-pointer', isSelected && 'igr:bg-brand-soft/50 igr:hover:bg-brand-soft/70')}
                            onClick={() => void navigate(`/w/${workspace.id}/contactos/${c.id}`)}
                        >
                            {selected !== null ? (
                                <TD className="igr:w-10 igr:pr-0" onClick={(e) => e.stopPropagation()}>
                                    <Checkbox aria-label={t('contacts.bulk.selectRow', { name: c.name || t('contacts.noName') })} checked={isSelected} onChange={() => onToggle(c.id)} />
                                </TD>
                            ) : null}
                            <TD className={FLEXIBLE.person}>
                                <PersonCell row={c} />
                            </TD>
                            {shown.map((key, i) => (
                                <TD key={key} className={cn(CELL[key], reach(key, i))}>
                                    <Cell column={key} row={c} />
                                </TD>
                            ))}
                        </TR>
                    );
                })}
            </TBody>
        </Table>
    );
}

const NUMERIC = new Set<ColumnKey>(['orders', 'revenue', 'value']);

/**
 * Las dos columnas con texto largo se reparten el ancho que sobra; las demás miden lo suyo (0.84.0). Con `max-w-0` el texto no empuja la
 * tabla y se corta donde termina la celda; el mínimo manda cuando hay muchas columnas a la vista.
 */
const FLEXIBLE = { person: 'igr:w-1/2 igr:max-w-0 igr:min-w-52', lastMessage: 'igr:w-2/5 igr:max-w-0 igr:min-w-36' };

const CELL: Record<ColumnKey, string> = {
    group: '',
    orders: 'igr:text-right igr:tabular-nums',
    revenue: 'igr:text-right igr:font-medium igr:whitespace-nowrap igr:tabular-nums',
    lastOrder: 'igr:whitespace-nowrap igr:text-muted-foreground',
    lead: 'igr:whitespace-nowrap',
    temperature: '',
    value: 'igr:text-right igr:whitespace-nowrap igr:tabular-nums',
    nextAppointment: 'igr:whitespace-nowrap',
    lastMessage: FLEXIBLE.lastMessage,
    lastSeen: 'igr:whitespace-nowrap igr:text-muted-foreground',
    channels: '',
    tags: 'igr:max-w-48',
    city: 'igr:max-w-40 igr:truncate igr:text-muted-foreground',
};

/** El contenido de una celda según la columna. */
function Cell({ column, row: c }: { column: ColumnKey; row: ContactListRow }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (v: string | null | undefined) => formatMoney(v ?? '0', workspace.currency, workspace.locale);
    switch (column) {
        case 'group':
            return c.rfm_segment ? (
                <Badge variant={rfmTone(c.rfm_segment)} title={t(`contacts.rfmHelp.${c.rfm_segment}`, { defaultValue: '' })}>
                    {t(`contacts.rfm.${c.rfm_segment}`, { defaultValue: c.rfm_segment })}
                </Badge>
            ) : (
                <span className="igr:text-muted-foreground">{c.orders_count > 0 ? '—' : t('contacts.list.noPurchases')}</span>
            );
        case 'orders':
            return <>{formatNumber(c.orders_count, workspace.locale)}</>;
        case 'revenue':
            return <>{money(c.revenue_total_ws)}</>;
        case 'lastOrder':
            return c.last_order_at ? <>{formatRelative(c.last_order_at, workspace.locale)}</> : <Muted>—</Muted>;
        case 'lead':
            return c.lead ? <>{c.lead.stage_label}</> : <Muted title={t('contacts.list.noLead')}>—</Muted>;
        case 'temperature':
            return c.lead ? <TemperatureTag value={c.lead.temperature}>{t(`contacts.temperature.${c.lead.temperature}`)}</TemperatureTag> : <Muted>—</Muted>;
        case 'value':
            return c.lead?.value ? <>{money(c.lead.value)}</> : <Muted>—</Muted>;
        case 'nextAppointment':
            return c.next_appointment_at ? <>{shortDateTime(c.next_appointment_at, workspace.locale, workspace.timezone)}</> : <Muted>—</Muted>;
        case 'lastMessage':
            return <LastMessageCell row={c} />;
        case 'lastSeen':
            return c.last_seen_at ? <>{formatRelative(c.last_seen_at, workspace.locale)}</> : <Muted>—</Muted>;
        case 'channels':
            return <ConsentIcons granted={c.consents ?? []} className="igr:flex" />;
        case 'tags':
            return c.tags.length > 0 ? (
                <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-1" title={c.tags.join(', ')}>
                    {c.tags.slice(0, 2).map((tag) => (
                        <Badge key={tag} variant="secondary" className="igr:max-w-24 igr:truncate">
                            {tag}
                        </Badge>
                    ))}
                    {c.tags.length > 2 ? <span className="igr:text-caption igr:text-muted-foreground">+{c.tags.length - 2}</span> : null}
                </span>
            ) : (
                <Muted>—</Muted>
            );
        case 'city':
            return c.city ? <>{c.city}</> : <Muted>—</Muted>;
    }
}

/** Lo último que escribió y cuándo (K13): el texto en una línea, o qué mandó; sin mensajes, una raya. */
function LastMessageCell({ row }: { row: ContactListRow }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const last = lastMessageSummary(row.last_message);
    if (!last) return <Muted>—</Muted>;
    const what = last.text !== undefined ? `«${last.text}»` : last.media !== undefined ? t(`contacts.lastMessage.media.${last.media}`) : null;
    // Como la persona, en dos líneas: lo que escribió se lleva el ancho y debajo va cuándo (0.84.0; en una se cortaba a las pocas letras).
    return (
        <div className="igr:min-w-0" title={what ?? undefined}>
            {what !== null ? <p className="igr:truncate igr:text-support">{what}</p> : null}
            <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{formatRelative(last.at, workspace.locale)}</p>
        </div>
    );
}

function PersonCell({ row }: { row: ContactListRow }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const contact = [row.email, row.phone].filter(Boolean).join(' · ');
    return (
        <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
            <Avatar name={row.name} seed={row.id} size="sm" />
            <div className="igr:min-w-0">
                <Link
                    to={`/w/${workspace.id}/contactos/${row.id}`}
                    className="igr:block igr:truncate igr:font-medium igr:outline-none igr:hover:underline igr:focus-visible:underline"
                    onClick={(e) => e.stopPropagation()}
                >
                    {row.name !== '' ? row.name : t('contacts.noName')}
                </Link>
                <p className="igr:truncate igr:text-caption igr:text-muted-foreground" title={contact}>
                    {contact || '—'}
                </p>
            </div>
        </div>
    );
}

function MobileRow({ row, business, selected, onToggle }: { row: ContactListRow; business: Business; selected: ReadonlySet<string> | null; onToggle: (id: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const isSelected = selected?.has(row.id) ?? false;
    let summary: ReactNode;
    if (business.servicesOnly) {
        summary = row.lead ? (
            <>
                <span className="igr:truncate">{row.lead.stage_label}</span>
                <TemperatureTag value={row.lead.temperature}>{t(`contacts.temperature.${row.lead.temperature}`)}</TemperatureTag>
            </>
        ) : (
            <span>{t('contacts.list.noLead')}</span>
        );
    } else {
        summary = (
            <>
                {row.rfm_segment ? <Badge variant={rfmTone(row.rfm_segment)}>{t(`contacts.rfm.${row.rfm_segment}`, { defaultValue: row.rfm_segment })}</Badge> : null}
                <span className="igr:truncate igr:tabular-nums">
                    {row.orders_count > 0
                        ? t('contacts.list.purchasesSummary', { count: row.orders_count, total: formatMoney(row.revenue_total_ws, workspace.currency, workspace.locale) })
                        : t('contacts.list.noPurchases')}
                </span>
            </>
        );
    }
    return (
        // La fila entera abre a la persona, y la casilla se toca en todo su alto.
        <li className={cn('igr:flex igr:items-stretch', isSelected && 'igr:bg-brand-soft/50')}>
            {selected !== null ? (
                <label className="igr:flex igr:items-center igr:px-3">
                    <Checkbox aria-label={t('contacts.bulk.selectRow', { name: row.name || t('contacts.noName') })} checked={isSelected} onChange={() => onToggle(row.id)} />
                </label>
            ) : null}
            <Link to={`/w/${workspace.id}/contactos/${row.id}`} className={cn('igr:flex igr:min-w-0 igr:flex-1 igr:items-center igr:gap-3 igr:py-2.5 igr:pr-3 igr:outline-none igr:focus-visible:underline', selected === null && 'igr:pl-3')}>
                <Avatar name={row.name} seed={row.id} size="md" />
                <span className="igr:min-w-0 igr:flex-1">
                    <span className="igr:block igr:truncate igr:font-medium">{row.name !== '' ? row.name : t('contacts.noName')}</span>
                    <span className="igr:mt-0.5 igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">{summary}</span>
                    {lastMessageSummary(row.last_message) ? (
                        <span className="igr:mt-0.5 igr:block igr:truncate igr:text-caption igr:text-muted-foreground">
                            {t('contacts.lastMessage.wrote', { when: formatRelative(row.last_message?.at ?? '', workspace.locale) })}
                        </span>
                    ) : null}
                    {business.services && row.next_appointment_at ? (
                        <span className="igr:mt-0.5 igr:flex igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                            <CalendarClock className="igr:size-3.5" aria-hidden />
                            {shortDateTime(row.next_appointment_at, workspace.locale, workspace.timezone)}
                        </span>
                    ) : null}
                </span>
                <ConsentIcons granted={row.consents ?? []} onlyGranted className="igr:shrink-0" />
                <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            </Link>
        </li>
    );
}

/** Lo que no hay: una raya tenue, para que en la tabla se lea lo que sí hay. */
function Muted({ title, children }: { title?: string; children: ReactNode }) {
    return (
        <span className="igr:text-muted-foreground/50" title={title}>
            {children}
        </span>
    );
}

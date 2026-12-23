import { ArrowDownRight, ArrowUpRight, ChevronRight, Loader2, Mail, Megaphone, MessageCircle, MessagesSquare, Minus, Workflow } from 'lucide-react';
import { Fragment, type KeyboardEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { IconTile } from '@/components/ui/icon-tile';
import { MoreMenu } from '@/components/ui/more-menu';
import { Sparkline } from '@/components/ui/stat-card';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatRelative } from '@/lib/format';
import { isComputing, isSlow } from './computing';
import { explain, lookOf, trendTone, type GroupFamily } from './look';
import type { SegmentSummary } from './types';

export type UseMode = 'campaign' | 'flow' | 'oneByOne';

interface ListProps {
    sections: { family: GroupFamily; items: SegmentSummary[] }[];
    /** Con más de una familia a la vista, una fila de título por familia. */
    titled: boolean;
    showValue: boolean;
    selected: string | null;
    /** null: la fila lleva al detalle (sin panel al lado). */
    onSelect: ((id: string) => void) | null;
    /** null: el rol no puede usar el grupo (ni campañas ni escribir uno por uno). */
    onUse: ((segment: SegmentSummary, mode: UseMode) => void) | null;
    /** Campañas y automatizaciones (manageMarketing). */
    canManage: boolean;
    canOneByOne: boolean;
    now: number;
}

/**
 * Grupos de clientes como tabla (0.61.0, a lo Klaviyo): el grupo con su explicación, cuántos son con su variación y la
 * minigráfica de 30 días, a cuántos se les puede escribir y, en pantallas anchas, su valor y cuándo se calculó. En el
 * escritorio ancho la fila elige el grupo para el panel de al lado; si no, abre el detalle. En el celular, una lista.
 */
export function SegmentList(props: ListProps) {
    return (
        <>
            <div className="igr:hidden igr:md:block">
                <SegmentTable {...props} />
            </div>
            <ul className="igr:divide-y igr:md:hidden">
                {props.sections.map(({ family, items }) => (
                    <Fragment key={family}>
                        {props.titled ? <FamilyRowMobile family={family} count={items.length} /> : null}
                        {items.map((s) => (
                            <MobileRow key={s.id} segment={s} now={props.now} />
                        ))}
                    </Fragment>
                ))}
            </ul>
        </>
    );
}

/** Hay con qué dibujar la minigráfica: al menos dos días calculados. */
const hasTrend = (s: SegmentSummary) => !isComputing(s) && (s.trend?.points.length ?? 0) > 1;

function SegmentTable({ sections, titled, showValue, selected, onSelect, onUse, canManage, canOneByOne, now }: ListProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const open = (s: SegmentSummary) => (onSelect ? onSelect(s.id) : void navigate(`/w/${workspace.id}/segmentos/${s.id}`));
    // La gráfica del mes sale cuando algún grupo ya tiene historia: una columna entera de «sin datos» no dice nada (0.84.0).
    const showTrend = sections.some(({ items }) => items.some(hasTrend));
    const columns = 4 + (showTrend ? 1 : 0) + (showValue ? 1 : 0) + (onUse ? 1 : 0);

    return (
        <Table>
            <THead>
                <TR>
                    <TH className="igr:pl-4">{t('segments.table.group')}</TH>
                    <TH className="igr:text-right">{t('segments.table.people')}</TH>
                    {showTrend ? <TH className="igr:hidden igr:lg:table-cell">{t('segments.table.trend')}</TH> : null}
                    <TH className="igr:hidden igr:lg:table-cell">{t('segments.table.reach')}</TH>
                    {showValue ? <TH className="igr:hidden igr:text-right igr:2xl:table-cell">{t('segments.table.value')}</TH> : null}
                    <TH className="igr:hidden igr:2xl:table-cell">{t('segments.table.updated')}</TH>
                    {onUse ? (
                        <TH className="igr:w-0">
                            <span className="igr:sr-only">{t('segments.table.actions')}</span>
                        </TH>
                    ) : null}
                </TR>
            </THead>
            <TBody>
                {sections.map(({ family, items }) => (
                    <Fragment key={family}>
                        {titled ? (
                            <tr className="igr:border-b igr:bg-muted/30">
                                <th colSpan={columns} scope="colgroup" className="igr:px-4 igr:pt-4 igr:pb-2 igr:text-left igr:font-normal">
                                    <span className="igr:flex igr:items-baseline igr:gap-2">
                                        <span className="igr:text-support igr:font-semibold igr:text-foreground">{t(`segments.families.${family}.title`)}</span>
                                        <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{formatNumber(items.length, workspace.locale)}</span>
                                    </span>
                                    <span className="igr:mt-0.5 igr:block igr:max-w-3xl igr:text-caption igr:text-muted-foreground">{t(`segments.families.${family}.description`)}</span>
                                </th>
                            </tr>
                        ) : null}
                        {items.map((s) => (
                            <Row
                                key={s.id}
                                segment={s}
                                showValue={showValue}
                                showTrend={showTrend}
                                active={selected === s.id}
                                onOpen={() => open(s)}
                                onUse={onUse ? (mode) => onUse(s, mode) : null}
                                canManage={canManage}
                                canOneByOne={canOneByOne}
                                now={now}
                            />
                        ))}
                    </Fragment>
                ))}
            </TBody>
        </Table>
    );
}

function Row({
    segment: s,
    showValue,
    showTrend,
    active,
    onOpen,
    onUse,
    canManage,
    canOneByOne,
    now,
}: {
    segment: SegmentSummary;
    showValue: boolean;
    showTrend: boolean;
    active: boolean;
    onOpen: () => void;
    onUse: ((mode: UseMode) => void) | null;
    canManage: boolean;
    canOneByOne: boolean;
    now: number;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const look = lookOf(s);
    const { what } = explain(t, s);
    const pending = isComputing(s);
    const empty = !pending && s.member_count === 0;
    const onKey = (e: KeyboardEvent<HTMLTableRowElement>) => {
        if ((e.key === 'Enter' || e.key === ' ') && e.target === e.currentTarget) {
            e.preventDefault();
            onOpen();
        }
    };

    return (
        <TR
            tabIndex={0}
            aria-selected={active || undefined}
            onClick={onOpen}
            onKeyDown={onKey}
            className={cn(
                'igr:cursor-pointer igr:outline-none igr:focus-visible:bg-accent/60',
                active && 'igr:bg-brand-soft/60 igr:hover:bg-brand-soft/80 igr:shadow-[inset_3px_0_0_var(--primary)]',
            )}
        >
            <TD className="igr:max-w-0 igr:min-w-64 igr:pl-4">
                <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
                    <IconTile icon={look.icon} tone={look.tone} size="sm" />
                    <div className="igr:min-w-0">
                        <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5">
                            <Link
                                to={`/w/${workspace.id}/segmentos/${s.id}`}
                                onClick={(e) => e.stopPropagation()}
                                className="igr:line-clamp-2 igr:font-medium igr:text-foreground igr:outline-none igr:hover:underline igr:focus-visible:underline"
                            >
                                {s.name}
                            </Link>
                            {s.kind === 'static' ? <Badge variant="outline">{t('segments.badges.static')}</Badge> : null}
                        </div>
                        {what ? (
                            <p className="igr:line-clamp-2 igr:text-caption igr:text-muted-foreground" title={what}>
                                {what}
                            </p>
                        ) : null}
                    </div>
                </div>
            </TD>
            <TD className="igr:text-right igr:whitespace-nowrap">
                {pending ? (
                    <ComputingLabel slow={isSlow(s, now)} />
                ) : (
                    <span className="igr:inline-flex igr:flex-col igr:items-end">
                        <span className={cn('igr:text-body igr:font-semibold igr:tabular-nums', empty && 'igr:text-muted-foreground')}>{formatNumber(s.member_count, workspace.locale)}</span>
                        <TrendChange segment={s} />
                    </span>
                )}
            </TD>
            {showTrend ? (
                <TD className="igr:hidden igr:lg:table-cell">
                    {pending ? null : hasTrend(s) ? (
                        <Sparkline values={s.trend?.points ?? []} className="igr:h-7 igr:w-24" />
                    ) : (
                        <span className="igr:text-caption igr:text-muted-foreground">{t('segments.table.noTrend')}</span>
                    )}
                </TD>
            ) : null}
            <TD className="igr:hidden igr:lg:table-cell">
                {pending ? null : (
                    <span className="igr:flex igr:items-center igr:gap-3 igr:text-support igr:tabular-nums igr:text-muted-foreground">
                        <span className="igr:inline-flex igr:items-center igr:gap-1" title={t('segments.list.reachWhatsapp')}>
                            <MessageCircle className="igr:size-3.5 igr:text-success-icon" aria-hidden />
                            <span className="igr:sr-only">{t('segments.list.reachWhatsapp')}:</span>
                            {formatNumber(s.channel_counts.whatsapp ?? 0, workspace.locale)}
                        </span>
                        <span className="igr:inline-flex igr:items-center igr:gap-1" title={t('segments.list.reachEmail')}>
                            <Mail className="igr:size-3.5 igr:text-info-icon" aria-hidden />
                            <span className="igr:sr-only">{t('segments.list.reachEmail')}:</span>
                            {formatNumber(s.channel_counts.email ?? 0, workspace.locale)}
                        </span>
                    </span>
                )}
            </TD>
            {showValue ? (
                <TD className="igr:hidden igr:text-right igr:whitespace-nowrap igr:tabular-nums igr:2xl:table-cell">
                    {pending ? null : formatMoney(s.revenue_ws, workspace.currency, workspace.locale)}
                </TD>
            ) : null}
            <TD className="igr:hidden igr:text-caption igr:whitespace-nowrap igr:text-muted-foreground igr:2xl:table-cell">
                {s.last_computed_at ? formatRelative(s.last_computed_at, workspace.locale) : null}
            </TD>
            {onUse ? (
                <TD className="igr:pr-3 igr:text-right" onClick={(e) => e.stopPropagation()}>
                    <MoreMenu label={t('segments.table.use', { name: s.name })} size="sm" className="igr:border-transparent igr:bg-transparent igr:shadow-none">
                        {canManage ? (
                            <>
                                <DropdownMenuItem onSelect={() => onUse('campaign')} disabled={pending || empty}>
                                    <Megaphone />
                                    {t('segments.list.sendCampaign')}
                                </DropdownMenuItem>
                                <DropdownMenuItem onSelect={() => onUse('flow')}>
                                    <Workflow />
                                    {t('segments.list.automate')}
                                </DropdownMenuItem>
                            </>
                        ) : null}
                        {canOneByOne ? (
                            <DropdownMenuItem onSelect={() => onUse('oneByOne')} disabled={pending || empty}>
                                <MessagesSquare />
                                {t('segments.oneByOne.open')}
                            </DropdownMenuItem>
                        ) : null}
                    </MoreMenu>
                </TD>
            ) : null}
        </TR>
    );
}

/** «+12» o «−3» en 30 días, con flecha y color (el color nunca solo). */
export function TrendChange({ segment, className }: { segment: Pick<SegmentSummary, 'trend'>; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const change = segment.trend?.change;
    const tone = trendTone(change);
    if (tone === null) {
        return null;
    }
    const Arrow = tone === 'up' ? ArrowUpRight : tone === 'down' ? ArrowDownRight : Minus;
    const label = t(tone === 'flat' ? 'segments.list.trendFlat' : 'segments.list.trend', {
        change: `${(change ?? 0) > 0 ? '+' : '−'}${formatNumber(Math.abs(change ?? 0), workspace.locale)}`,
        days: segment.trend?.days ?? 30,
    });
    return (
        <span
            className={cn(
                'igr:inline-flex igr:items-center igr:gap-0.5 igr:text-caption igr:font-medium igr:whitespace-nowrap igr:tabular-nums',
                tone === 'up' ? 'igr:text-success' : tone === 'down' ? 'igr:text-destructive' : 'igr:text-muted-foreground',
                className,
            )}
            title={label}
        >
            <Arrow className="igr:size-3.5" aria-hidden />
            {tone === 'flat' ? t('segments.table.flat') : `${(change ?? 0) > 0 ? '+' : '−'}${formatNumber(Math.abs(change ?? 0), workspace.locale)}`}
            <span className="igr:sr-only">{label}</span>
        </span>
    );
}

export function ComputingLabel({ slow, className }: { slow: boolean; className?: string }) {
    const { t } = useTranslation();
    return (
        <span className={cn('igr:inline-flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground', className)} title={slow ? t('segments.computingSlow') : undefined}>
            <Loader2 className="igr:size-3.5 igr:animate-spin igr:motion-reduce:animate-none" aria-hidden />
            {t('segments.computing')}
        </span>
    );
}

function FamilyRowMobile({ family, count }: { family: GroupFamily; count: number }) {
    const { t } = useTranslation();
    return (
        <li className="igr:bg-muted/40 igr:px-3 igr:pt-3 igr:pb-2">
            <p className="igr:flex igr:items-baseline igr:gap-2 igr:text-support igr:font-semibold">
                {t(`segments.families.${family}.title`)}
                <span className="igr:text-caption igr:font-normal igr:text-muted-foreground igr:tabular-nums">{count}</span>
            </p>
        </li>
    );
}

function MobileRow({ segment: s, now }: { segment: SegmentSummary; now: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const look = lookOf(s);
    const { what } = explain(t, s);
    const pending = isComputing(s);
    return (
        <li>
            <Link to={`/w/${workspace.id}/segmentos/${s.id}`} className="igr:flex igr:items-center igr:gap-3 igr:px-3 igr:py-3 igr:outline-none igr:focus-visible:bg-accent/60">
                <IconTile icon={look.icon} tone={look.tone} size="sm" />
                <span className="igr:min-w-0 igr:flex-1">
                    <span className="igr:block igr:truncate igr:font-medium">{s.name}</span>
                    {what ? <span className="igr:line-clamp-2 igr:text-caption igr:text-muted-foreground">{what}</span> : null}
                </span>
                <span className="igr:flex igr:shrink-0 igr:flex-col igr:items-end">
                    {pending ? (
                        <ComputingLabel slow={isSlow(s, now)} />
                    ) : (
                        <>
                            <span className="igr:font-semibold igr:tabular-nums">{formatNumber(s.member_count, workspace.locale)}</span>
                            <TrendChange segment={s} />
                        </>
                    )}
                </span>
                <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            </Link>
        </li>
    );
}

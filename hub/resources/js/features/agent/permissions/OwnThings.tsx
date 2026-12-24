import { CalendarClock, CalendarX, FileText, HandCoins, LifeBuoy, type LucideIcon, TicketPercent } from 'lucide-react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { StudioCard } from '../Studio';
import { CaseSummary } from './CaseSetup';
import { PermissionControl } from './PermissionControl';
import { blocked, caseDetail, listOf, needLink, type OwnKey, type OwnThing, shownMode, whatItDoes } from './permissions';
import { usePermissions } from './permissionsApi';

const LOOK: Record<OwnKey, { icon: LucideIcon; tone: IconTone }> = {
    coupon: { icon: TicketPercent, tone: 'amber' },
    charge: { icon: HandCoins, tone: 'emerald' },
    quote: { icon: FileText, tone: 'violet' },
    open_case: { icon: LifeBuoy, tone: 'orange' },
    cancel_appointment: { icon: CalendarX, tone: 'rose' },
    reschedule_appointment: { icon: CalendarClock, tone: 'sky' },
};

/**
 * Lo que el agente ya sabía hacer y compromete al negocio (0.90.0): dar un cupón, cobrar, cotizar, abrir un caso, cancelar o mover una cita. Cada una dice con
 * qué la hace y qué pasa hoy, y se cambia ahí mismo: es el mismo ajuste de Habilidades y de Cobros, no otro.
 */
export function OwnThings({ assist = false }: { assist?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const list = usePermissions(workspace.id);
    return (
        <StudioCard title={t('actionPermission.own.title')} description={t('actionPermission.own.help')}>
            <StaleLine query={list} />
            {assist ? <p className="igr:text-support igr:text-muted-foreground">{t('actionPermission.own.assist')}</p> : null}
            {blockedByError(list) ? (
                <ErrorState error={list.error} onRetry={() => void list.refetch()} />
            ) : list.isPending ? (
                <div className="igr:space-y-4" aria-hidden>
                    <Skeleton className="igr:h-16 igr:rounded-lg" />
                    <Skeleton className="igr:h-16 igr:rounded-lg" />
                </div>
            ) : (
                <ul className="igr:divide-y">
                    {list.data.items.map((row) => (
                        <OwnRow key={row.key} row={row} canManage={list.data.can_manage} understood={list.data.alone_understood} />
                    ))}
                </ul>
            )}
        </StudioCard>
    );
}

function OwnRow({ row, canManage, understood }: { row: OwnThing; canManage: boolean; understood: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const look = LOOK[row.key];
    const link = needLink(row, workspace.id);
    const stop = blocked(row);
    const need = needText(row);
    const cases = caseDetail(row);
    return (
        <li className="igr:grid igr:gap-3 igr:py-4 igr:first:pt-0 igr:last:pb-0 igr:md:grid-cols-[minmax(0,1fr)_18rem] igr:md:gap-6">
            <div className="igr:flex igr:min-w-0 igr:gap-3">
                <IconTile icon={look.icon} tone={look.tone} />
                <div className="igr:min-w-0 igr:space-y-1">
                    <h4 id={id} className="igr:text-body igr:font-semibold">
                        {row.name}
                    </h4>
                    <p className="igr:text-support igr:break-words igr:text-muted-foreground">{whatItDoes(t, row, workspace.locale, workspace.currency)}</p>
                    {row.given_by.length > 0 ? <p className="igr:text-caption igr:text-muted-foreground">{t('actionPermission.own.givenBy', { list: listOf(row.given_by, workspace.locale) })}</p> : null}
                    <CaseSummary row={row} />
                    {need !== null ? <p className="igr:text-support igr:text-warning">{t(need)}</p> : null}
                    {row.next !== null && row.needs !== 'publish' ? <p className="igr:text-support igr:text-warning">{t('actionPermission.own.next', { mode: t(`actionPermission.modes.${row.mode}.name`) })}</p> : null}
                    {link !== null && !stop ? (
                        <Link className="igr:inline-block igr:text-support igr:font-medium igr:text-primary igr:hover:underline" to={link.to}>
                            {t(link.label)}
                        </Link>
                    ) : null}
                </div>
            </div>
            <div className="igr:min-w-0">
                {stop && link !== null ? (
                    <Button asChild variant="outline" className="igr:w-full">
                        <Link to={link.to}>{t(link.label)}</Link>
                    </Button>
                ) : (
                    <PermissionControl what={row.key} name={row.name} labelledBy={id} about="own" mode={shownMode(row)} disabled={!canManage} {...(row.key === 'quote' ? { limit: { value: row.detail.limit ?? null, currency: row.detail.currency ?? workspace.currency, understood } } : {})} {...(cases !== null ? { cases: { detail: cases, understood } } : {})} />
                )}
            </div>
        </li>
    );
}

/** Lo que le falta, en palabras de esa fila. */
function needText(row: OwnThing): string | null {
    switch (row.needs) {
        case 'skill':
            return row.key === 'coupon' ? 'actionPermission.needs.skillCart' : row.key === 'quote' ? 'actionPermission.needs.skillQuote' : 'actionPermission.needs.skillAgenda';
        case 'setup':
            return row.key === 'charge' ? 'actionPermission.needs.setupCharge' : 'actionPermission.needs.setupCoupon';
        case 'publish':
        case 'account':
        case 'currency':
        case 'limit':
            return `actionPermission.needs.${row.needs}`;
        default:
            return null;
    }
}

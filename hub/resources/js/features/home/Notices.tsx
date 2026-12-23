import { ArrowRight, CircleAlert, Inbox, Info, TriangleAlert, type LucideIcon } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import type { SiteHealthCause } from '@/api/types';
import { Button } from '@/components/ui/button';
import { AlertAction } from '@/features/connections/AlertsNotice';
import { alertBody, alertTitle, isUrgent } from '@/features/connections/alerts';
import { causeTitle } from '@/features/sites/SiteHealth';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { type HomeNotice, visibleNotices } from './noticeRules';
import type { HealthNotice, HomeAlert } from './types';

type Tone = 'danger' | 'warning' | 'info';

const BOX: Record<Tone, string> = {
    danger: 'igr:border-destructive-line igr:bg-destructive-soft',
    warning: 'igr:border-warning-line igr:bg-warning-soft',
    info: 'igr:border-info-line igr:bg-info-soft',
};
const MARK: Record<Tone, { className: string; Icon: LucideIcon }> = {
    danger: { className: 'igr:text-destructive-icon', Icon: CircleAlert },
    warning: { className: 'igr:text-warning-icon', Icon: TriangleAlert },
    info: { className: 'igr:text-info-icon', Icon: Info },
};

const toneOf = (notice: HomeNotice): Tone =>
    notice.kind === 'home' ? 'danger' : notice.kind === 'connection' ? (isUrgent(notice.alert) ? 'danger' : 'warning') : notice.notice.state === 'no_data' ? 'warning' : 'info';

const keyOf = (notice: HomeNotice): string => (notice.kind === 'home' ? notice.alert.key : notice.kind === 'connection' ? notice.alert.id : notice.notice.site_id);

/** La misma fila para todos: qué pasa, qué significa y el botón que lo resuelve (o a quién pedírselo). */
function Row({ tone, title, children, action }: { tone: Tone; title: string; children: ReactNode; action: ReactNode }) {
    const { className, Icon } = MARK[tone];
    return (
        <li className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2.5 igr:px-4 igr:py-3">
            <span aria-hidden className="igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:self-start igr:rounded-full igr:bg-card igr:shadow-xs igr:sm:self-center">
                <Icon className={cn('igr:size-4', className)} strokeWidth={2.1} />
            </span>
            <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                <p className="igr:text-support igr:font-semibold igr:text-foreground">{title}</p>
                {children ? <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{children}</p> : null}
            </div>
            {action ? <div className="igr:flex igr:shrink-0 igr:items-center igr:max-sm:w-full igr:max-sm:pl-11">{action}</div> : null}
        </li>
    );
}

/** Lo que frena las ventas ahora: el WhatsApp caído, las plantillas rechazadas o el agente sin IA. */
function SalesRow({ alert, base }: { alert: HomeAlert; base: string }) {
    const { t } = useTranslation();
    const { me, workspace } = useWorkspace();
    // La IA apagada en la plataforma (0.26.1): solo su administrador la arregla; los demás leen a quién pedírselo. La clave
    // de IA del negocio, quien lo administra (0.81.0).
    const admin = me.user.is_platform_admin;
    const ownKey = alert.key.startsWith('ai_own_');
    const canKey = workspace.abilities.includes('manageWorkspace');
    const mine = alert.key === 'ai_off' ? admin : ownKey ? canKey : true;
    return (
        <Row
            tone="danger"
            title={t(`home.alerts.${alert.key}.title`, { count: alert.count ?? 0 })}
            action={
                mine ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`${base}/${alert.to}`}>
                            {alert.key === 'whatsapp_down' ? <Inbox aria-hidden /> : null}
                            {t(`home.alerts.${alert.key}.cta`)}
                        </Link>
                    </Button>
                ) : null
            }
        >
            {t(alert.key === 'ai_off' && admin ? 'home.alerts.ai_off.bodyAdmin' : `home.alerts.${alert.key}.body`)}
            {ownKey && !canKey ? ` ${t('agent.aiUnavailable.askOwner')}` : null}
        </Row>
    );
}

/** Un sitio que no manda datos o va con retraso, con su causa principal y adónde ir a resolverla. */
function SiteRow({ notice, base, tone }: { notice: HealthNotice; base: string; tone: Tone }) {
    const { t } = useTranslation();
    const cause = notice.causes[0];
    return (
        <Row
            tone={tone}
            title={t(`home.health.${notice.state}`, { host: notice.host })}
            action={
                <Button asChild size="sm" variant="outline">
                    <Link to={`${base}/sitios/${notice.site_id}`}>
                        {t('sites.health.whatToDo')}
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
            }
        >
            {cause ? causeTitle(t, cause as unknown as SiteHealthCause) : null}
        </Row>
    );
}

/**
 * Los avisos del Inicio en una sola tarjeta (0.84.0): lo que frena las ventas, los sitios y las conexiones, con la misma fila.
 * Antes eran recuadros sueltos, uno encima del otro y cada uno con su forma. Con uno solo queda como un aviso normal.
 */
export function HomeNotices({ notices, base, label, className }: { notices: HomeNotice[]; base: string; label: string; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [all, setAll] = useState(false);
    if (notices.length === 0) return null;
    const tones = notices.map(toneOf);
    const tone: Tone = tones.includes('danger') ? 'danger' : tones.includes('warning') ? 'warning' : 'info';
    const shown = visibleNotices(notices, all);
    return (
        <section aria-label={label} className={className}>
            <div role={tone === 'danger' ? 'alert' : 'status'} className={cn('igr:overflow-hidden igr:rounded-xl igr:border', BOX[tone])}>
                <ul className="igr:divide-y igr:divide-foreground/8">
                    {shown.map((notice) =>
                        notice.kind === 'home' ? (
                            <SalesRow key={keyOf(notice)} alert={notice.alert} base={base} />
                        ) : notice.kind === 'site' ? (
                            <SiteRow key={keyOf(notice)} notice={notice.notice} base={base} tone={toneOf(notice)} />
                        ) : (
                            <Row key={keyOf(notice)} tone={toneOf(notice)} title={alertTitle(t, notice.alert, workspace.locale, workspace.timezone)} action={<AlertAction alert={notice.alert} />}>
                                {alertBody(t, notice.alert)}
                            </Row>
                        ),
                    )}
                </ul>
                {shown.length < notices.length ? (
                    <div className="igr:border-t igr:border-foreground/8 igr:px-2 igr:py-1.5">
                        <Button variant="ghost" size="sm" onClick={() => setAll(true)}>
                            {t('home.health.more', { count: notices.length - shown.length })}
                        </Button>
                    </div>
                ) : null}
            </div>
        </section>
    );
}

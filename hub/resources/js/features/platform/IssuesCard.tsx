import { CalendarClock, MessageSquareOff, Server, Sparkles, Unplug, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatRelative } from '@/lib/format';
import { ClientSheet } from './ClientSheet';
import { doctorLinkParams, type PlatformIssue } from './doctor-api';
import { ServerText } from './ServerText';

const ICONS: Record<PlatformIssue['kind'], LucideIcon> = { server: Server, task: CalendarClock, channel: MessageSquareOff, connection: Unplug, ai: Sparkles };

/** Cuántos se ven sin tocar «Ver todos». */
const SHORT = 6;

/**
 * «Por resolver» (0.84.0): qué está fallando ahora en la plataforma y en sus clientes, desde cuándo y dónde se arregla. Lo del
 * servidor va primero. Lo de un cliente abre su ficha, desde donde se entra a ayudarlo. Sin nada que resolver, no aparece.
 */
export function IssuesCard({ issues }: { issues: PlatformIssue[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const [client, setClient] = useState<string | null>(null);
    const [all, setAll] = useState(false);
    if (issues.length === 0) return null;
    const shown = all ? issues : issues.slice(0, SHORT);

    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('platform.issues.title')} description={t('platform.issues.description')} />
            <ul className={CARD_ROWS}>
                {shown.map((issue) => {
                    const Icon = ICONS[issue.kind];
                    const { workspace: business, link } = issue;
                    return (
                        <li key={issue.key} className={cn(CARD_ROW, 'igr:flex-wrap igr:items-start igr:gap-y-2')}>
                            <Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', issue.kind === 'server' ? 'igr:text-destructive-icon' : 'igr:text-muted-foreground')} aria-hidden />
                            <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                                <p className="igr:text-body igr:font-medium">
                                    {issue.title}
                                    {business ? <span className="igr:font-normal igr:text-muted-foreground"> · {business.name}</span> : null}
                                </p>
                                <ServerText text={issue.detail} />
                                {issue.since ? (
                                    <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground" title={formatDateTime(issue.since, workspace.locale)}>
                                        {t('platform.issues.since', { time: formatRelative(issue.since, workspace.locale) })}
                                    </p>
                                ) : null}
                            </div>
                            {business ? (
                                <Button variant="outline" size="sm" className="igr:max-lg:h-10 igr:max-sm:ml-7" onClick={() => setClient(business.account)}>
                                    {t('platform.issues.client')}
                                </Button>
                            ) : link ? (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    className="igr:max-lg:h-10 igr:max-sm:ml-7"
                                    onClick={() => {
                                        const next = doctorLinkParams(link, params);
                                        if (next) setParams(next, { replace: true });
                                    }}
                                >
                                    {t('platform.doctor.fix')}
                                </Button>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            {shown.length < issues.length ? (
                <div className="igr:border-t igr:p-2 igr:text-center">
                    <Button variant="ghost" size="sm" className="igr:max-lg:h-10" onClick={() => setAll(true)}>
                        {t('platform.issues.all', { count: issues.length })}
                    </Button>
                </div>
            ) : null}
            {client !== null ? <ClientSheet id={client} onClose={() => setClient(null)} /> : null}
        </Card>
    );
}

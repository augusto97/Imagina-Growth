import { CircleCheck, MessagesSquare, X } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { TOUCH_AROUND } from '@/components/ui/touch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { LoadFailed } from '../LoadFailed';
import { type Incident, useIncident } from './api';
import { IncidentActions, useKnown } from './IncidentActions';

/**
 * Encima de los chats de un problema (0.93.0, docs/diseno/reglas-y-ritmo.md §4): cuántas personas, desde cuándo, qué es lo normal y qué se puede
 * hacer. Se llega desde la franja, desde «Ahora», desde «Para hoy» y desde el aviso, también cuando ya terminó.
 */
export function IncidentHead({ id, onClose }: { id: string; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useIncident(workspace.id, id);
    const incident = query.data?.data;
    if (blockedByError(query)) {
        const gone = isApiError(query.error) && query.error.status === 404;
        return (
            <Box over onClose={onClose}>
                {gone ? <p className="igr:text-support igr:text-muted-foreground">{t('inboxIncidents.gone')}</p> : <LoadFailed text={t('inboxIncidents.failed')} onRetry={() => void query.refetch()} />}
            </Box>
        );
    }
    if (incident === undefined) {
        return (
            <Box over onClose={onClose}>
                <Skeleton className="igr:h-4 igr:w-4/5" />
                <Skeleton className="igr:mt-2 igr:h-3 igr:w-3/5" />
            </Box>
        );
    }
    return <Head incident={incident} onClose={onClose} />;
}

function Head({ incident: i, onClose }: { incident: Incident; onClose: () => void }) {
    const { t } = useTranslation();
    const { know, pending } = useKnown();
    const over = i.ended_at !== null;
    const Icon = over ? CircleCheck : MessagesSquare;
    const lines = [
        t('inboxIncidents.started', { when: i.started }),
        over ? t('inboxIncidents.ended', { when: i.ended ?? '' }) : i.usual === 0 ? t('inboxIncidents.usualNone') : t('inboxIncidents.usual', { count: i.usual }),
        i.chats === 0 ? t('inboxIncidents.mineNone') : i.chats < i.people ? t('inboxIncidents.mine', { count: i.chats }) : '',
    ];
    return (
        <Box over={over} onClose={onClose} icon={<Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', over ? 'igr:text-success-icon' : 'igr:text-warning-icon')} aria-hidden />}>
            {over ? <p className="igr:text-caption igr:font-medium igr:text-success">{t('inboxIncidents.overTitle')}</p> : null}
            <h2 className="igr:text-support igr:font-semibold igr:text-pretty igr:break-words igr:text-foreground">{i.title}</h2>
            <p className="igr:mt-0.5 igr:text-caption igr:text-pretty igr:text-muted-foreground">{lines.filter(Boolean).join(' · ')}</p>
            {i.moment !== null ? (
                <p className="igr:mt-1 igr:text-caption igr:text-pretty igr:break-words igr:text-foreground">{t(over ? 'inboxIncidents.stillSays' : 'inboxIncidents.says', { text: i.moment.text, until: i.moment.until })}</p>
            ) : null}
            <div className="igr:mt-2 igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:empty:hidden">
                <IncidentActions incident={i} lead={!over}>
                    {over || i.known ? null : (
                        <Button size="sm" variant="ghost" loading={pending} onClick={() => know(i)}>
                            {t('inboxIncidents.known')}
                        </Button>
                    )}
                </IncidentActions>
            </div>
        </Box>
    );
}

function Box({ over = false, icon, onClose, children }: { over?: boolean; icon?: ReactNode; onClose: () => void; children: ReactNode }) {
    const { t } = useTranslation();
    return (
        <section aria-label={t('inboxIncidents.title')} className={cn('igr:flex igr:items-start igr:gap-2 igr:border-b igr:py-2.5 igr:pr-2 igr:pl-3', over ? 'igr:bg-muted/40' : 'igr:border-warning-line igr:bg-warning-soft')}>
            {icon}
            <div className="igr:min-w-0 igr:flex-1">{children}</div>
            <button
                type="button"
                onClick={onClose}
                aria-label={t('inboxIncidents.close')}
                title={t('inboxIncidents.close')}
                className={cn('igr:rounded-md igr:p-1 igr:text-muted-foreground igr:outline-none igr:hover:bg-accent igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring', TOUCH_AROUND)}
            >
                <X className="igr:size-3.5" aria-hidden />
            </button>
        </section>
    );
}

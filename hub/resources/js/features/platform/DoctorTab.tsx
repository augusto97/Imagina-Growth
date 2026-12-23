import { RefreshCw } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Fold } from '@/components/ui/fold';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { type DoctorCheck, type DoctorReport, doctorLinkParams, sortChecks, statusTone, usePlatformDoctor } from './doctor-api';
import { ServerText } from './ServerText';
import { IssuesCard } from './IssuesCard';

/**
 * Plataforma → Instalación: lo que está fallando ahora (`IssuesCard`, 0.84.0) y, debajo, la revisión de la instalación (lo mismo
 * que `igr:doctor`): primero lo que falta, con un botón a donde se arregla; lo que está bien, plegado.
 */
export function DoctorTab() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const doctor = usePlatformDoctor(true);
    if (blockedByError(doctor)) return <ErrorState error={doctor.error} onRetry={() => void doctor.refetch()} />;
    if (doctor.isPending) return <Skeleton className="igr:h-64" />;
    const report = doctor.data;
    const all = sortChecks(report.groups.flatMap((group) => group.checks));
    const pending = all.filter((c) => c.status === 'error' || c.status === 'warning');
    const notes = all.filter((c) => c.status === 'info');

    return (
        <div className="igr:space-y-4">
            <StaleLine query={doctor} />
            <IssuesCard issues={report.issues ?? []} />
            <Card className="igr:overflow-hidden">
                <CardHeading
                    title={t('platform.doctor.title')}
                    description={
                        <>
                            {pending.length === 0 ? t('platform.doctor.allGood') : t('platform.doctor.description')}{' '}
                            {t('platform.doctor.checkedAt', { date: formatDateTime(report.checked_at, workspace.locale) })}
                        </>
                    }
                    action={
                        <Button variant="outline" size="sm" className="igr:max-lg:h-10" loading={doctor.isFetching} onClick={() => void doctor.refetch()}>
                            <RefreshCw />
                            {t('platform.doctor.recheck')}
                        </Button>
                    }
                />
                {pending.length > 0 ? <CheckList checks={pending} /> : null}
                {notes.length > 0 ? (
                    <Fold className="igr:border-t" label={t('platform.doctor.count.info', { count: notes.length })}>
                        <CheckList checks={notes} />
                    </Fold>
                ) : null}
                {report.counts.ok ? (
                    <Fold className="igr:border-t" label={t('platform.doctor.count.ok', { count: report.counts.ok })}>
                        <GoodList groups={report.groups} />
                    </Fold>
                ) : null}
            </Card>
        </div>
    );
}

function CheckList({ checks }: { checks: DoctorCheck[] }) {
    const { t } = useTranslation();
    const [params, setParams] = useSearchParams();
    return (
        <ul className={CARD_ROWS}>
            {checks.map((check) => (
                <li key={check.key} className={cn(CARD_ROW, 'igr:flex-wrap igr:items-start igr:gap-y-2')}>
                    <span className="igr:flex igr:h-[22px] igr:items-center">
                        <StatusDot tone={statusTone(check.status)} />
                    </span>
                    <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                        <p className="igr:text-body igr:font-medium">
                            <span className="igr:sr-only">{t(`platform.doctor.status.${check.status}`)}: </span>
                            {check.title}
                        </p>
                        {check.detail !== '' ? <ServerText text={check.detail} /> : null}
                        {check.items.length > 0 ? (
                            <ul className="igr:mt-1 igr:list-disc igr:space-y-0.5 igr:pl-4 igr:text-support igr:text-muted-foreground">
                                {check.items.map((item) => (
                                    <li key={item} className="igr:break-words">
                                        {item}
                                    </li>
                                ))}
                            </ul>
                        ) : null}
                    </div>
                    {check.link ? (
                        <Button
                            variant="outline"
                            size="sm"
                            className="igr:max-lg:h-10 igr:max-sm:ml-5"
                            onClick={() => {
                                const next = doctorLinkParams(check.link, params);
                                if (next) setParams(next, { replace: true });
                            }}
                        >
                            {t(check.status === 'info' ? 'platform.doctor.open' : 'platform.doctor.fix')}
                        </Button>
                    ) : null}
                </li>
            ))}
        </ul>
    );
}

/** Lo que está bien no pide atención: una línea por grupo, sin colores. */
function GoodList({ groups }: { groups: DoctorReport['groups'] }) {
    return (
        <dl className={CARD_ROWS}>
            {groups.map((group) => {
                const good = group.checks.filter((c) => c.status === 'ok');
                return good.length === 0 ? null : (
                    <div key={group.key} className={cn(CARD_ROW, 'igr:items-start igr:max-sm:flex-col igr:max-sm:gap-1')}>
                        <dt className="igr:text-support igr:font-medium igr:sm:w-44 igr:sm:shrink-0">{group.name}</dt>
                        <dd className="igr:min-w-0 igr:text-support igr:text-muted-foreground">
                            <ul className="igr:space-y-0.5">
                                {good.map((c) => (
                                    <li key={c.key} className="igr:break-words">
                                        {c.title}
                                    </li>
                                ))}
                            </ul>
                        </dd>
                    </div>
                );
            })}
        </dl>
    );
}

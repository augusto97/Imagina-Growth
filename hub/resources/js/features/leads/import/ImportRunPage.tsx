import { Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useParams, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardHeading } from '@/components/ui/card';
import { Stepper } from '@/components/ui/checklist';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { useAutoCrumbs } from '@/components/ui/page-header';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useStepFocus } from '@/hooks/useStepFocus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { dropUnsaved } from '@/lib/unsaved';
import { toast } from '@/stores/toast';
import { type LeadImport, useDiscardImport, useLeadImport } from './api';
import { ColumnsStep } from './ColumnsStep';
import { ImportResult } from './ImportResult';
import { ImportStatus } from './ImportStatus';
import { currentStep, STEPS, type Step } from './logic';
import { MatchStep } from './MatchStep';
import { ReviewStep } from './ReviewStep';

/** Un embudo que se está trayendo (0.92.0): lo que falta decidir, cómo queda, en qué va y cómo quedó. Se puede salir y volver. */
export function ImportRunPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { importId = '' } = useParams();
    const job = useLeadImport(workspace.id, importId);
    const trail = [...useAutoCrumbs(), { label: t('leadsImport.title'), to: `/w/${workspace.id}/leads/importar` }];

    if (blockedByError(job)) {
        return (
            <>
                <PageHeader breadcrumb={trail} title={t('leadsImport.title')} />
                {isApiError(job.error, 'not_found') ? <EmptyState illustration="search" title={t('leadsImport.notFound')} description={t('leadsImport.notFoundHelp')} /> : <ErrorState error={job.error} onRetry={() => void job.refetch()} />}
            </>
        );
    }
    if (job.isPending) {
        return (
            <>
                <PageHeader breadcrumb={trail} title={t('leadsImport.title')} />
                <Skeleton className="igr:h-64" />
            </>
        );
    }
    const data = job.data;
    if (['reading', 'draft', 'checking', 'ready'].includes(data.status)) return <Wizard job={data} trail={trail} />;

    const date = formatDate(data.started_at ?? data.created_at, workspace.locale, workspace.timezone);
    return (
        <>
            <PageHeader breadcrumb={trail} title={data.filename} description={data.by === null ? t('leadsImport.result.startedNobody', { date }) : t('leadsImport.result.started', { name: data.by, date })} meta={<ImportStatus status={data.status} />} actions={data.can_discard ? <Discard id={data.id} /> : undefined} />
            <StaleLine query={job} />
            <ImportResult job={data} />
        </>
    );
}

function Wizard({ job, trail }: { job: LeadImport; trail: ReturnType<typeof useAutoCrumbs> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const [params, setParams] = useSearchParams();
    const reading = job.status === 'reading';
    const step = reading ? 'columnas' : currentStep(params.get('paso'), job.status);
    const box = useStepFocus(step);
    // El paso va en la dirección: «Atrás» del celular vuelve al paso anterior y no saca de la pantalla.
    const go = (to: Step) => setParams({ paso: to });
    const at = STEPS.indexOf(step);

    return (
        <>
            <PageHeader
                breadcrumb={trail}
                title={t('leadsImport.title')}
                description={[job.filename, job.rows > 0 ? t('leadsImport.match.count', { count: job.rows, formatted: formatNumber(job.rows, workspace.locale) }) : null].filter(Boolean).join(' · ')}
                actions={job.can_discard ? <Discard id={job.id} /> : undefined}
            />
            <Stepper className="igr:mb-6" steps={[{ key: 'file', title: t('leadsImport.steps.file'), status: 'done' as const }, ...STEPS.map((key, i) => ({ key, title: t(`leadsImport.steps.${key}`), status: i === at ? ('current' as const) : i < at ? ('done' as const) : ('todo' as const) }))]} />
            <div ref={box}>
                {reading ? (
                    <Card role="status">
                        <CardHeading title={t('leadsImport.reading.title')} description={t('leadsImport.reading.help')} />
                        <div className="igr:space-y-3 igr:px-4 igr:pb-5 igr:sm:px-5" aria-hidden>
                            <Skeleton className="igr:h-10" />
                            <Skeleton className="igr:h-10" />
                            <Skeleton className="igr:h-10" />
                        </div>
                    </Card>
                ) : step === 'columnas' ? (
                    <ColumnsStep job={job} onBack={() => void navigate(`/w/${workspace.id}/leads/importar`)} onNext={() => go('etapas')} />
                ) : step === 'etapas' ? (
                    <MatchStep job={job} onBack={() => go('columnas')} onNext={() => go('revisar')} />
                ) : (
                    <ReviewStep job={job} onBack={() => go('etapas')} onFix={go} />
                )}
            </div>
        </>
    );
}

/** Descartar un archivo que todavía no trajo nada. */
function Discard({ id }: { id: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const discard = useDiscardImport(workspace.id);
    const [open, setOpen] = useState(false);
    return (
        <>
            <Button variant="ghost" onClick={() => setOpen(true)} aria-haspopup="dialog">
                <Trash2 aria-hidden />
                {t('leadsImport.discard.open')}
            </Button>
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title={t('leadsImport.discard.title')}
                description={t('leadsImport.discard.help')}
                confirmLabel={t('leadsImport.discard.open')}
                tone="danger"
                loading={discard.isPending}
                onConfirm={() =>
                    discard.mutate(id, {
                        onSuccess: () => {
                            dropUnsaved();
                            toast.success(t('leadsImport.discard.done'));
                            void navigate(`/w/${workspace.id}/leads/importar`, { replace: true });
                        },
                        onError: (error) => {
                            setOpen(false);
                            toast.error(errorMessage(error, t));
                        },
                    })
                }
            />
        </>
    );
}

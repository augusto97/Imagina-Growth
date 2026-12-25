import { CircleAlert, CircleCheck, CircleDashed, Clock3, KeyRound, RefreshCw, TriangleAlert, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyButton, CopyField } from '@/components/ui/copy-field';
import { BoxFold } from '@/components/ui/fold';
import { textList } from '@/features/guides/model';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate, formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type ReceptionStep, type SettingsSection, useInboundDoor, useInboundSetup } from './settings-api';
import { type Draft, receptionVia } from './settings-model';

/*
 * Plataforma → Ajustes → Correo que entra (0.96.0, docs/diseno/correo-que-entra.md §6). Lo que hay que hacer afuera son dos cosas, darle un
 * permiso a la llave de Amazon y poner un registro en el DNS: la pantalla dice cuál falta y trae listo lo que se copia. Lo demás lo hace
 * «Preparar ahora». Quien recibe por otro servicio crea aquí su dirección y su secreto, que se ven una vez.
 */

/** Lo que rige de un campo: lo guardado aquí o lo del servidor. */
const saved = (section: SettingsSection, key: string): string => {
    const field = section.fields.find((f) => f.key === key);
    return String(field?.value ?? field?.fallback ?? '');
};

/** Arriba de los campos: el subdominio que proponemos, mientras no haya uno. */
export function SuggestedDomain({ section, draft, onChange }: { section: SettingsSection; draft: Draft; onChange: (key: string, value: string) => void }) {
    const { t } = useTranslation();
    const domain = section.info.suggested_domain;
    if (!domain || saved(section, 'domain') !== '' || (typeof draft.domain === 'string' && draft.domain !== '')) return null;
    return (
        <Callout
            tone="brand"
            title={t('platformSettings.inbound.startTitle')}
            action={
                <Button type="button" size="sm" onClick={() => onChange('domain', domain)}>
                    {t('platformSettings.inbound.useSuggested', { domain })}
                </Button>
            }
        >
            {t('platformSettings.inbound.start')}
        </Callout>
    );
}

/** Debajo de los campos: cómo va lo que se guardó y lo que falta. */
export function ReceptionPanel({ section, draft, dirty }: { section: SettingsSection; draft: Draft; dirty: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const door = receptionVia(section.fields, draft) === 'door';
    const count = section.info.addresses ?? 0;
    const silent = section.info.silent_since ?? null;
    return (
        <section aria-labelledby="ps-inbound-state" className="igr:space-y-3 igr:border-t igr:pt-5">
            <div className="igr:space-y-0.5">
                <h3 id="ps-inbound-state" className="igr:text-body igr:font-semibold">
                    {t('platformSettings.inbound.title')}
                </h3>
                {count > 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('platformSettings.inbound.addresses', { count })}</p> : null}
            </div>
            {silent !== null ? (
                <Callout tone="danger" title={t('platformSettings.inbound.silentTitle', { date: formatDate(silent, workspace.locale, workspace.timezone) })}>
                    {t('platformSettings.inbound.silent', { domain: saved(section, 'domain') })}
                </Callout>
            ) : null}
            {door ? <DoorState section={section} dirty={dirty} /> : <AmazonState section={section} dirty={dirty} />}
        </section>
    );
}

const STATUS: Record<ReceptionStep['status'], { Icon: LucideIcon; color: string }> = {
    ok: { Icon: CircleCheck, color: 'igr:text-success-icon' },
    done: { Icon: CircleCheck, color: 'igr:text-success-icon' },
    missing: { Icon: TriangleAlert, color: 'igr:text-warning-icon' },
    error: { Icon: CircleAlert, color: 'igr:text-destructive-icon' },
    waiting: { Icon: CircleDashed, color: 'igr:text-muted-foreground' },
};

function AmazonState({ section, dirty }: { section: SettingsSection; dirty: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const setup = useInboundSetup();
    const result = section.info.setup ?? null;
    const ready = result?.status === 'ready';
    const domain = saved(section, 'domain') !== '';
    const policy = section.info.guide?.iam_policy;
    const run = () =>
        setup.mutate(undefined, {
            onSuccess: (r) => (r.result.status === 'ready' ? toast.success(t('platformSettings.inbound.setupDone')) : toast.info(t('platformSettings.inbound.setupMore'))),
            onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
        });
    const steps = result ? <Steps steps={result.steps} /> : null;

    return (
        <>
            {ready ? section.info.silent_since ? null : <Callout tone="success">{t('platformSettings.inbound.ready', { domain: result.domain ?? '' })}</Callout> : result ? null : <p className="igr:text-support igr:text-muted-foreground">{t('platformSettings.inbound.setupHelp')}</p>}
            {ready ? (
                <BoxFold label={t('platformSettings.inbound.seeSteps')}>{steps}</BoxFold>
            ) : (
                steps
            )}
            {typeof policy === 'string' && !ready ? (
                <BoxFold key={result?.permissions.length ? 'missing' : 'ok'} icon={KeyRound} label={t('platformSettings.inbound.policy')} hint={t('platformSettings.inbound.policyHint')} defaultOpen={(result?.permissions.length ?? 0) > 0}>
                    <CodeBlock text={policy} name={t('platformSettings.inbound.policy')} help={t('platformSettings.inbound.policyHelp')} />
                </BoxFold>
            ) : null}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2">
                <Button type="button" variant={ready ? 'outline' : 'default'} loading={setup.isPending} disabled={dirty || !domain} onClick={run}>
                    <RefreshCw aria-hidden />
                    {t(result ? 'platformSettings.inbound.setupAgain' : 'platformSettings.inbound.setup')}
                </Button>
                <p className="igr:text-caption igr:text-muted-foreground">
                    {dirty ? t('platformSettings.inbound.saveFirst') : !domain ? t('platformSettings.inbound.needsDomain') : result ? t('platformSettings.inbound.checkedAt', { at: formatDateTime(result.checked_at, workspace.locale, workspace.timezone) }) : t('platformSettings.inbound.takes')}
                </p>
            </div>
        </>
    );
}

/** Los pasos de «Preparar ahora», cada uno con lo que pasó, el permiso exacto que falta o el registro para copiar. */
function Steps({ steps }: { steps: ReceptionStep[] }) {
    const { t } = useTranslation();
    return (
        <ol className="igr:space-y-3">
            {steps.map((step) => {
                const { Icon, color } = STATUS[step.status];
                return (
                    <li key={step.key} className="igr:flex igr:gap-2.5">
                        <Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', color)} aria-hidden />
                        <div className="igr:min-w-0 igr:flex-1 igr:space-y-1">
                            <p className="igr:text-support igr:font-medium">
                                {t(`platformSettings.inbound.steps.${step.key}`)}
                                <span className="igr:font-normal igr:text-muted-foreground"> · {t(`platformSettings.inbound.status.${step.status}`)}</span>
                            </p>
                            <p className="igr:text-support igr:break-words igr:text-muted-foreground">{step.detail}</p>
                            {step.records.map((r) => (
                                <dl key={`${r.type} ${r.name}`} className="igr:grid igr:max-w-2xl igr:grid-cols-[auto_minmax(0,1fr)] igr:items-center igr:gap-x-3 igr:gap-y-1 igr:rounded-md igr:bg-muted/60 igr:px-3 igr:py-2 igr:text-caption">
                                    <dt className="igr:text-muted-foreground">{t('platformSettings.inbound.record.type')}</dt>
                                    <dd className="igr:font-mono">{r.type}</dd>
                                    {(['name', 'value'] as const).map((part) => (
                                        <RecordPart key={part} label={t(`platformSettings.inbound.record.${part}`)} value={r[part]} />
                                    ))}
                                </dl>
                            ))}
                        </div>
                    </li>
                );
            })}
        </ol>
    );
}

function RecordPart({ label, value }: { label: string; value: string }) {
    const { t } = useTranslation();
    return (
        <>
            <dt className="igr:text-muted-foreground">{label}</dt>
            <dd className="igr:flex igr:min-w-0 igr:items-center igr:gap-1">
                <code className="igr:min-w-0 igr:font-mono igr:break-all">{value}</code>
                <CopyButton value={value} variant="ghost" className="igr:size-7" label={t('ui.copy.copyThing', { thing: label.toLowerCase() })} />
            </dd>
        </>
    );
}

function CodeBlock({ text, name, help }: { text: string; name: string; help: string }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-2">
            <p className="igr:text-support igr:text-muted-foreground">{help}</p>
            <pre className="igr:max-h-64 igr:overflow-auto igr:rounded-md igr:border igr:bg-card igr:p-2 igr:font-mono igr:text-caption igr:leading-relaxed" tabIndex={0} aria-label={name}>
                {text}
            </pre>
            <CopyButton value={text} size="sm">
                {t('platformSettings.copy')}
            </CopyButton>
        </div>
    );
}

function DoorState({ section, dirty }: { section: SettingsSection; dirty: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const create = useInboundDoor();
    const [asking, setAsking] = useState(false);
    const [created, setCreated] = useState<{ url: string; secret: string } | null>(null);
    const door = section.info.door ?? { configured: false, last_at: null, refused: null };
    const canCreate = section.info.via === 'door' && !dirty;
    const worker = section.info.guide?.worker;
    const alias = saved(section, 'alias');
    const address = `${alias === '' ? '' : `${alias}+`}prueba@${saved(section, 'domain')}`;
    const when = (iso: string) => formatDateTime(iso, workspace.locale, workspace.timezone);
    const run = () =>
        create.mutate(undefined, {
            onSuccess: (r) => setCreated(r.door),
            onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
            onSettled: () => setAsking(false),
        });
    const action = t(door.configured ? 'platformSettings.inbound.door.change' : 'platformSettings.inbound.door.create');

    return (
        <>
            {door.refused ? (
                <Callout tone="danger" title={t('platformSettings.inbound.door.refusedTitle', { at: when(door.refused.at) })}>
                    {t(`platformSettings.inbound.door.refused.${door.refused.reason}`)}
                </Callout>
            ) : null}
            <p className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:text-muted-foreground">
                {door.last_at ? <CircleCheck className="igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden /> : <Clock3 className="igr:size-4 igr:shrink-0" aria-hidden />}
                {door.last_at ? t('platformSettings.inbound.door.last', { at: when(door.last_at) }) : t(door.configured ? 'platformSettings.inbound.door.waiting' : 'platformSettings.inbound.door.none', { address })}
            </p>
            {created ? (
                <div className="igr:space-y-3 igr:rounded-lg igr:border igr:border-warning-line igr:bg-warning-soft igr:p-3">
                    <p className="igr:text-support igr:font-medium" role="status">
                        {t('platformSettings.inbound.door.once')}
                    </p>
                    <CopyField label={t('platformSettings.inbound.door.url')} value={created.url} mono />
                    <CopyField label={t('platformSettings.inbound.door.secret')} value={created.secret} mono />
                </div>
            ) : null}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2">
                <Button type="button" variant={door.configured ? 'outline' : 'default'} loading={create.isPending} disabled={!canCreate} onClick={() => (door.configured ? setAsking(true) : run())}>
                    <KeyRound aria-hidden />
                    {action}
                </Button>
                {canCreate ? null : <p className="igr:text-caption igr:text-muted-foreground">{t('platformSettings.inbound.saveFirst')}</p>}
            </div>
            {typeof worker === 'string' ? (
                <BoxFold label={t('platformSettings.inbound.door.cloudflare')} hint={t('platformSettings.inbound.door.cloudflareHint')} defaultOpen={!door.last_at} bodyClassName="igr:space-y-3">
                    <ol className="igr:list-decimal igr:space-y-1.5 igr:pl-5 igr:text-support igr:text-muted-foreground">
                        {textList(t('platformSettings.inbound.door.steps', { returnObjects: true })).map((step) => (
                            <li key={step}>{step}</li>
                        ))}
                    </ol>
                    <CodeBlock text={worker} name={t('platformSettings.inbound.door.worker')} help={t('platformSettings.inbound.door.workerHelp')} />
                </BoxFold>
            ) : null}
            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                tone="danger"
                title={t('platformSettings.inbound.door.changeTitle')}
                description={t('platformSettings.inbound.door.changeHelp')}
                confirmLabel={action}
                loading={create.isPending}
                onConfirm={run}
            />
        </>
    );
}

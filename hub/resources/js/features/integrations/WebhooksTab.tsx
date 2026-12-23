import { KeyRound, Pause, Pencil, Play, Plus, RotateCw, Send, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Badge, StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { errorMessage } from '@/features/contacts/errors';
import { ConnectionGuide } from '@/features/guides/ConnectionGuide';
import { GuideHelpButton } from '@/features/guides/GuideHelpButton';
import { GuideHelpContext, useGuideHelp } from '@/features/guides/help';
import { formatDateTime } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import {
    type DeliveryRow,
    type IntegrationsOverview,
    type WebhookRow,
    useDeleteWebhook,
    usePingWebhook,
    useReplayDelivery,
    useReplayFailed,
    useRotateSecret,
    useSaveWebhook,
    useWebhookDeliveries,
    useWebhooks,
} from './api';
import { SecretReveal } from './SecretReveal';
import { replaySince, webhookNotice, webhookProblem } from './webhookHealth';

const STATE_VARIANT = {
    ok: 'success',
    failed: 'destructive',
    pending: 'warning',
    sending: 'secondary',
    held: 'warning',
} as const;

export function WebhooksTab({ ws, overview }: { ws: string; overview: IntegrationsOverview }) {
    const { t } = useTranslation();
    const hooks = useWebhooks(ws);
    const [editing, setEditing] = useState<WebhookRow | 'new' | null>(null);
    const [open, setOpen] = useState<string | null>(null);
    const [secret, setSecret] = useState<{ value: string; until: string | null } | null>(null);
    const [rotating, setRotating] = useState<WebhookRow | null>(null);
    const [deleting, setDeleting] = useState<WebhookRow | null>(null);
    const save = useSaveWebhook(ws);
    const remove = useDeleteWebhook(ws);
    const rotate = useRotateSecret(ws);
    const ping = usePingWebhook(ws);
    // 0.81.0: la prueba que falló se queda en su tarjeta con lo que respondió el otro sistema y cómo se arregla.
    const [failed, setFailed] = useState<{ id: string; delivery: DeliveryRow } | null>(null);
    const guide = useGuideHelp('guides.connections.webhooks');

    if (blockedByError(hooks)) return <ErrorState error={hooks.error} onRetry={() => void hooks.refetch()} />;
    if (hooks.isPending) return <Skeleton className="igr:h-40" />;

    return (
        <GuideHelpContext.Provider value={guide.help}>
            <div className="igr:space-y-4">
                <StaleLine query={hooks} />
                <Card className="igr:overflow-hidden">
                    <CardHeading
                        title={t('integrations.tabs.webhooks')}
                        description={t('integrations.webhooks.description')}
                        action={
                            <Button size="sm" onClick={() => setEditing('new')}>
                                <Plus aria-hidden />
                                {t('integrations.webhooks.create')}
                            </Button>
                        }
                    />
                    {hooks.data.length === 0 ? (
                        <p className="igr:border-t igr:px-4 igr:py-4 igr:text-support igr:text-muted-foreground igr:sm:px-5">{t('integrations.webhooks.empty')}</p>
                    ) : (
                        <ul className={CARD_ROWS}>
                            {hooks.data.map((h) => (
                                <li key={h.id} data-testid="webhook-card" className="igr:space-y-3 igr:px-4 igr:py-3.5 igr:text-support igr:sm:px-5">
                                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-2.5">
                                        <div className="igr:min-w-0 igr:flex-1 igr:basis-64">
                                            <h3 className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2.5 igr:gap-y-1 igr:text-body igr:font-medium">
                                                <span className="igr:min-w-0 igr:truncate">{h.name ?? h.url}</span>
                                                {h.status === 'failing' ? (
                                                    <Badge variant="warning">{t('integrations.webhooks.status.failing')}</Badge>
                                                ) : (
                                                    <span className="igr:inline-flex igr:items-center igr:gap-2 igr:text-support igr:font-normal igr:text-muted-foreground">
                                                        <StatusDot tone={h.status === 'active' ? 'success' : 'muted'} />
                                                        {t(`integrations.webhooks.status.${h.status}`)}
                                                    </span>
                                                )}
                                            </h3>
                                            {h.name ? <p className="igr:truncate igr:font-mono igr:text-caption igr:text-muted-foreground">{h.url}</p> : null}
                                            <p className="igr:mt-0.5 igr:break-words igr:text-muted-foreground">
                                                {t('integrations.webhooks.events', { count: h.events.length })}: {h.events.join(', ')}
                                                {h.include_pii ? ` · ${t('integrations.webhooks.withPii')}` : null}
                                            </p>
                                            <p className="igr:text-caption igr:text-muted-foreground">
                                                {h.last_success_at ? t('integrations.webhooks.lastSuccess', { at: formatDateTime(h.last_success_at) }) : t('integrations.webhooks.noSuccess')}
                                                {h.consecutive_failures > 0 ? ` · ${t('integrations.webhooks.failures', { count: h.consecutive_failures })}` : null}
                                                {h.previous_secret_until ? ` · ${t('integrations.webhooks.previousSecret', { until: formatDateTime(h.previous_secret_until) })}` : null}
                                            </p>
                                        </div>
                                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                loading={ping.isPending && ping.variables === h.id}
                                                onClick={() =>
                                                    ping.mutate(h.id, {
                                                        onSuccess: (r) => {
                                                            setFailed(r.data.state === 'ok' ? null : { id: h.id, delivery: r.data });
                                                            if (r.data.state === 'ok') toast.success(t('integrations.webhooks.pingOk', { code: r.data.status_code ?? '' }));
                                                        },
                                                        onError: (e) => toast.error(errorMessage(e, t)),
                                                    })
                                                }
                                            >
                                                <Send aria-hidden />
                                                {t('integrations.webhooks.ping')}
                                            </Button>
                                            <Button variant="ghost" size="sm" aria-expanded={open === h.id} onClick={() => setOpen(open === h.id ? null : h.id)}>
                                                {open === h.id ? t('integrations.webhooks.hideLog') : t('integrations.webhooks.showLog')}
                                            </Button>
                                            <MoreMenu size="sm" label={t('integrations.webhooks.more', { name: h.name ?? h.url })}>
                                                <DropdownMenuItem onSelect={() => setEditing(h)}>
                                                    <Pencil aria-hidden />
                                                    {t('integrations.edit')}
                                                </DropdownMenuItem>
                                                <DropdownMenuItem
                                                    onSelect={() =>
                                                        save.mutate({ id: h.id, status: h.status === 'paused' ? 'active' : 'paused' }, { onError: (e) => toast.error(errorMessage(e, t)) })
                                                    }
                                                >
                                                    {h.status === 'paused' ? <Play aria-hidden /> : <Pause aria-hidden />}
                                                    {h.status === 'paused' ? t('integrations.webhooks.resume') : t('integrations.webhooks.pause')}
                                                </DropdownMenuItem>
                                                <DropdownMenuItem onSelect={() => setRotating(h)}>
                                                    <KeyRound aria-hidden />
                                                    {t('integrations.webhooks.rotate')}
                                                </DropdownMenuItem>
                                                <DropdownMenuItem className="igr:text-destructive igr:[&_svg]:text-destructive" onSelect={() => setDeleting(h)}>
                                                    <Trash2 aria-hidden />
                                                    {t('integrations.delete')}
                                                </DropdownMenuItem>
                                            </MoreMenu>
                                        </div>
                                    </div>
                                    {failed?.id === h.id ? <PingFailure delivery={failed.delivery} onDismiss={() => setFailed(null)} /> : null}
                                    <HealthNotice h={h} />
                                    {open === h.id && <DeliveriesLog ws={ws} webhook={h} />}
                                </li>
                            ))}
                        </ul>
                    )}
                </Card>
                <ConnectionGuide card="webhooks" failing={hooks.data.some((h) => webhookNotice(h) === 'holding' || webhookNotice(h) === 'autoPaused')} focus={guide.focus} />
                {editing !== null && (
                    <WebhookDialog
                        key={editing === 'new' ? 'new' : editing.id}
                        ws={ws}
                        overview={overview}
                        webhook={editing === 'new' ? null : editing}
                        onClose={() => setEditing(null)}
                    />
                )}
                {/* Cambiar la clave de firma (0.81.0): se confirma, y la anterior sirve un día más mientras la cambian allá. */}
                <ConfirmDialog
                    open={rotating !== null}
                    onOpenChange={(o) => (o ? null : setRotating(null))}
                    loading={rotate.isPending}
                    title={t('integrations.webhooks.rotateTitle')}
                    description={rotating?.previous_secret_until ? t('integrations.webhooks.rotateAgainHelp') : t('integrations.webhooks.rotateHelp')}
                    confirmLabel={t('integrations.webhooks.rotateConfirm')}
                    onConfirm={() =>
                        rotating &&
                        rotate.mutate(rotating.id, {
                            onSuccess: (r) => {
                                setRotating(null);
                                setSecret({ value: r.secret, until: r.previous_secret_until });
                            },
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    }
                />
                <ConfirmDialog
                    open={deleting !== null}
                    onOpenChange={(o) => (o ? null : setDeleting(null))}
                    tone="danger"
                    loading={remove.isPending}
                    title={t('integrations.webhooks.deleteTitle', { name: deleting?.name })}
                    description={t('integrations.webhooks.deleteHelp')}
                    confirmLabel={t('integrations.delete')}
                    onConfirm={() =>
                        deleting &&
                        remove.mutate(deleting.id, {
                            onSuccess: () => toast.success(t('integrations.webhooks.deleted')),
                            onError: (e) => toast.error(errorMessage(e, t)),
                            onSettled: () => setDeleting(null),
                        })
                    }
                />
                <Dialog open={secret !== null} onOpenChange={(o) => !o && setSecret(null)}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>{t('integrations.webhooks.newSecret')}</DialogTitle>
                            <DialogDescription>{t('integrations.webhooks.signatureHint')}</DialogDescription>
                        </DialogHeader>
                        {secret && <SecretReveal label={t('integrations.webhooks.secret')} value={secret.value} />}
                        {secret?.until ? <p className="igr:text-support igr:text-muted-foreground">{t('integrations.webhooks.previousSecret', { until: formatDateTime(secret.until) })}</p> : null}
                        <DialogFooter>
                            <Button onClick={() => setSecret(null)}>{t('integrations.done')}</Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            </div>
        </GuideHelpContext.Provider>
    );
}

/** «Probar» falló (0.81.0): lo que respondió el otro sistema y el paso de la guía que lo arregla. Se queda hasta cerrarlo. */
export function PingFailure({ delivery, onDismiss }: { delivery: DeliveryRow; onDismiss: () => void }) {
    const { t, i18n } = useTranslation();
    const { status_code: code, error } = delivery;
    const known = error !== null && i18n.exists(`integrations.webhooks.errors.${error}`);
    // Sin código ni motivo conocido no hubo respuesta; el detalle técnico va aparte, para quien mantiene el otro sistema.
    const reason = code !== null ? t('integrations.webhooks.pingFailedCode', { code }) : known ? t(`integrations.webhooks.errors.${error}`) : t('integrations.webhooks.pingFailedNoAnswer');
    const detail = error === null || known || error === `HTTP ${code ?? ''}` ? null : error;
    return (
        <Callout tone="danger" title={t('integrations.webhooks.pingFailed')} onDismiss={onDismiss}>
            <p>{reason}</p>
            {detail ? <p className="igr:break-words igr:font-mono igr:text-caption">{detail}</p> : null}
            <div className="igr:mt-2">
                <GuideHelpButton problem={webhookProblem(delivery)} always />
            </div>
        </Callout>
    );
}

/** Qué pasa con el sistema que recibe los avisos (0.80.0): si está caído, lo que falta espera y sale solo. */
export function HealthNotice({ h }: { h: WebhookRow }) {
    const { t } = useTranslation();
    const notice = webhookNotice(h);
    if (notice === null) return null;
    const count = h.waiting ?? 0;
    return (
        <Callout tone={notice === 'sending' ? 'info' : 'warning'} title={t(`integrations.webhooks.health.${notice}`, { count })}>
            {notice === 'holding'
                ? t('integrations.webhooks.health.holdingHelp', { count, since: formatDateTime(h.failing_since), next: formatDateTime(h.next_probe_at) })
                : t(`integrations.webhooks.health.${notice}Help`)}
        </Callout>
    );
}

/** «Reenviar los que fallaron» (0.80.0): desde qué hora; los que ya llegaron no se repiten. */
export function ReplayFailedDialog({ ws, webhook, onClose }: { ws: string; webhook: WebhookRow; onClose: () => void }) {
    const { t } = useTranslation();
    const replay = useReplayFailed(ws);
    const [since, setSince] = useState(() => replaySince(webhook));
    const at = new Date(since);
    const valid = since !== '' && !Number.isNaN(at.getTime());
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('integrations.webhooks.replayFailedTitle')}</DialogTitle>
                    <DialogDescription>{t('integrations.webhooks.replayFailedHelp')}</DialogDescription>
                </DialogHeader>
                <form
                    id="replay-failed"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (!valid) return;
                        replay.mutate(
                            { id: webhook.id, since: at.toISOString() },
                            {
                                onSuccess: (r) => {
                                    const more = r.more ? t('integrations.webhooks.replayFailedMore') : undefined;
                                    if (r.queued > 0) toast.success(t('integrations.webhooks.replayFailedOk', { count: r.queued }), more);
                                    else toast.info(t('integrations.webhooks.replayFailedNone'));
                                    onClose();
                                },
                            },
                        );
                    }}
                >
                    <Field label={t('integrations.webhooks.replayFailedSince')} error={replay.error ? errorMessage(replay.error, t) : undefined}>
                        {(field) => <Input {...field} type="datetime-local" value={since} onChange={(e) => setSince(e.target.value)} required />}
                    </Field>
                </form>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('integrations.cancel')}
                    </Button>
                    <Button type="submit" form="replay-failed" loading={replay.isPending} disabled={!valid}>
                        {t('integrations.webhooks.replay')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function DeliveriesLog({ ws, webhook }: { ws: string; webhook: WebhookRow }) {
    const { t } = useTranslation();
    const [failedOnly, setFailedOnly] = useState(false);
    const [replaying, setReplaying] = useState(false);
    const log = useWebhookDeliveries(ws, webhook.id, failedOnly);
    const replay = useReplayDelivery(ws);

    return (
        <div className="igr:space-y-2">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <h4 className="igr:text-support igr:font-semibold">{t('integrations.webhooks.log')}</h4>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                    <label className="igr:flex igr:min-h-8 igr:cursor-pointer igr:items-center igr:gap-2 igr:text-support">
                        <input type="checkbox" className="igr:size-4 igr:accent-primary" checked={failedOnly} onChange={(e) => setFailedOnly(e.target.checked)} />
                        {t('integrations.webhooks.failedOnly')}
                    </label>
                    {webhook.status !== 'paused' && (
                        <Button variant="outline" size="sm" onClick={() => setReplaying(true)}>
                            <RotateCw aria-hidden />
                            {t('integrations.webhooks.replayFailedButton')}
                        </Button>
                    )}
                </div>
            </div>
            {replaying && <ReplayFailedDialog ws={ws} webhook={webhook} onClose={() => setReplaying(false)} />}
            <StaleLine query={log} />
            {blockedByError(log) ? (
                <ErrorState error={log.error} onRetry={() => void log.refetch()} />
            ) : log.isPending ? (
                <Skeleton className="igr:h-20" />
            ) : log.data.data.length === 0 ? (
                <p className="igr:text-support igr:text-muted-foreground">{t('integrations.webhooks.noDeliveries')}</p>
            ) : (
                <Table>
                    <THead>
                        <TR>
                            <TH>{t('integrations.webhooks.event')}</TH>
                            <TH>{t('integrations.webhooks.attempt')}</TH>
                            <TH>{t('integrations.webhooks.result')}</TH>
                            <TH>{t('integrations.webhooks.when')}</TH>
                            <TH className="igr:text-right">{t('integrations.actions')}</TH>
                        </TR>
                    </THead>
                    <TBody>
                        {log.data.data.map((d: DeliveryRow) => (
                            <TR key={d.id}>
                                <TD className="igr:font-mono igr:text-caption">{d.event}</TD>
                                <TD>
                                    {d.attempt} · {t(`integrations.webhooks.kind.${d.kind}`)}
                                </TD>
                                <TD>
                                    <Badge variant={STATE_VARIANT[d.state]}>{t(`integrations.webhooks.state.${d.state}`)}</Badge>{' '}
                                    {d.status_code !== null && <span className="igr:font-mono">{d.status_code}</span>}
                                    {d.duration_ms !== null && <span className="igr:text-muted-foreground"> · {d.duration_ms} ms</span>}
                                    {d.error && (
                                        <div className="igr:mt-0.5 igr:text-muted-foreground">{t(`integrations.webhooks.errors.${d.error}`, { defaultValue: d.error })}</div>
                                    )}
                                    {d.next_attempt_at && (
                                        <div className="igr:mt-0.5 igr:text-muted-foreground">
                                            {t('integrations.webhooks.nextAttempt', {
                                                at: formatDateTime(d.next_attempt_at),
                                            })}
                                        </div>
                                    )}
                                </TD>
                                <TD className="igr:text-muted-foreground">{formatDateTime(d.created_at)}</TD>
                                <TD className="igr:text-right">
                                    {d.kind !== 'ping' && (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            loading={replay.isPending && replay.variables === d.id}
                                            onClick={() =>
                                                replay.mutate(d.id, {
                                                    onSuccess: (r) =>
                                                        r.data.state === 'ok'
                                                            ? toast.success(t('integrations.webhooks.replayOk'))
                                                            : toast.error(t('integrations.webhooks.replayFailed')),
                                                    onError: (e) => toast.error(errorMessage(e, t)),
                                                })
                                            }
                                        >
                                            <RotateCw aria-hidden />
                                            {t('integrations.webhooks.replay')}
                                        </Button>
                                    )}
                                </TD>
                            </TR>
                        ))}
                    </TBody>
                </Table>
            )}
        </div>
    );
}

function WebhookDialog({ ws, overview, webhook, onClose }: { ws: string; overview: IntegrationsOverview; webhook: WebhookRow | null; onClose: () => void }) {
    const { t } = useTranslation();
    const save = useSaveWebhook(ws);
    const [name, setName] = useState(webhook?.name ?? '');
    const [url, setUrl] = useState(webhook?.url ?? 'https://');
    const [events, setEvents] = useState<string[]>(webhook?.events ?? []);
    const [pii, setPii] = useState(webhook?.include_pii ?? false);
    const [secret, setSecret] = useState<string | null>(null);
    const toggle = (e: string, on: boolean) => setEvents((cur) => (on ? [...cur, e] : cur.filter((x) => x !== e)));
    const error = save.error ? errorMessage(save.error, t) : undefined;

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{webhook ? t('integrations.webhooks.edit') : t('integrations.webhooks.create')}</DialogTitle>
                    <DialogDescription>{t('integrations.webhooks.signatureHint')}</DialogDescription>
                </DialogHeader>
                {secret ? (
                    <SecretReveal label={t('integrations.webhooks.secret')} value={secret} />
                ) : (
                    <form
                        id="webhook-form"
                        className="igr:space-y-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            save.mutate(
                                {
                                    id: webhook?.id,
                                    name: name || null,
                                    url,
                                    events,
                                    include_pii: pii,
                                },
                                {
                                    onSuccess: (r) => {
                                        if (!webhook && r.secret) setSecret(r.secret);
                                        else {
                                            toast.success(t('integrations.saved'));
                                            onClose();
                                        }
                                    },
                                },
                            );
                        }}
                    >
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            <Field label={t('integrations.webhooks.name')}>{(field) => <Input {...field} value={name} onChange={(e) => setName(e.target.value)} placeholder="Make" maxLength={120} />}</Field>
                            <Field label={t('integrations.webhooks.url')}>{(field) => <Input {...field} type="url" value={url} onChange={(e) => setUrl(e.target.value)} required maxLength={500} />}</Field>
                        </div>
                        <fieldset className="igr:space-y-2">
                            <legend className="igr:text-support igr:font-medium">{t('integrations.webhooks.pickEvents')}</legend>
                            <div className="igr:grid igr:max-h-72 igr:gap-4 igr:overflow-y-auto igr:rounded-lg igr:bg-muted/60 igr:p-3 igr:sm:grid-cols-2">
                                {Object.entries(overview.events).map(([group, list]) => {
                                    const all = `${group === 'custom' ? 'custom' : (list[0] ?? '').split('.')[0]}.*`;
                                    const groupAll = group !== 'custom' && list.every((e) => e.startsWith(all.slice(0, -1)));
                                    return (
                                        <div key={group} className="igr:space-y-1">
                                            <p className="igr:text-support igr:font-semibold">{t(`integrations.groups.${group}`)}</p>
                                            {groupAll && (
                                                <label className="igr:flex igr:min-h-7 igr:cursor-pointer igr:items-center igr:gap-2 igr:text-caption igr:pointer-coarse:min-h-10">
                                                    <input type="checkbox" className="igr:size-4 igr:accent-primary" checked={events.includes(all)} onChange={(e) => toggle(all, e.target.checked)} />
                                                    <span className="igr:font-mono">{all}</span>
                                                    <span className="igr:text-muted-foreground">{t('integrations.webhooks.allOfGroup')}</span>
                                                </label>
                                            )}
                                            {list.map((ev) => (
                                                <label key={ev} className="igr:flex igr:min-h-7 igr:cursor-pointer igr:items-center igr:gap-2 igr:text-caption igr:pointer-coarse:min-h-10">
                                                    <input
                                                        type="checkbox"
                                                        className="igr:size-4 igr:accent-primary"
                                                        checked={events.includes(ev)}
                                                        disabled={groupAll && events.includes(all)}
                                                        onChange={(e) => toggle(ev, e.target.checked)}
                                                    />
                                                    <span className="igr:font-mono">{ev}</span>
                                                </label>
                                            ))}
                                        </div>
                                    );
                                })}
                            </div>
                        </fieldset>
                        <label className="igr:flex igr:cursor-pointer igr:items-start igr:gap-2.5 igr:text-support">
                            <input type="checkbox" className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:accent-primary" checked={pii} onChange={(e) => setPii(e.target.checked)} />
                            <span>
                                <span className="igr:block igr:font-medium">{t('integrations.webhooks.includePii')}</span>
                                <span className="igr:text-muted-foreground">{t('integrations.webhooks.includePiiHint')}</span>
                            </span>
                        </label>
                        <FieldError message={error} />
                    </form>
                )}
                <DialogFooter>
                    {secret ? (
                        <Button onClick={onClose}>{t('integrations.done')}</Button>
                    ) : (
                        <>
                            <Button variant="ghost" onClick={onClose}>
                                {t('integrations.cancel')}
                            </Button>
                            <Button type="submit" form="webhook-form" loading={save.isPending} disabled={events.length === 0 || url.length < 10}>
                                {t('integrations.save')}
                            </Button>
                        </>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

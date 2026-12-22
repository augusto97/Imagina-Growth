import { Plus, RotateCw, Send, Webhook } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge, StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState, ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { errorMessage } from '@/features/contacts/errors';
import { ConnectionGuide } from '@/features/guides/ConnectionGuide';
import { GuideHelpButton } from '@/features/guides/GuideHelpButton';
import { GuideHelpContext, useGuideHelp } from '@/features/guides/help';
import { formatDateTime } from '@/lib/format';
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

const STATUS_TONE = {
    active: 'success',
    failing: 'warning',
    paused: 'muted',
} as const;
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
    const save = useSaveWebhook(ws);
    const remove = useDeleteWebhook(ws);
    const rotate = useRotateSecret(ws);
    const ping = usePingWebhook(ws);
    // 0.81.0: la prueba que falló se queda en su tarjeta con lo que respondió el otro sistema y cómo se arregla.
    const [failed, setFailed] = useState<{ id: string; delivery: DeliveryRow } | null>(null);
    const guide = useGuideHelp('guides.connections.webhooks');

    if (hooks.isError) return <ErrorState error={hooks.error} onRetry={() => void hooks.refetch()} />;
    if (hooks.isPending) return <Skeleton className="igr:h-40" />;

    return (
        <GuideHelpContext.Provider value={guide.help}>
            <div className="igr:space-y-4">
                <div className="igr:flex igr:items-center igr:justify-between igr:gap-3">
                    <p className="igr:text-[13px] igr:text-muted-foreground">{t('integrations.webhooks.description')}</p>
                    <Button onClick={() => setEditing('new')}>
                        <Plus className="igr:size-4" aria-hidden />
                        {t('integrations.webhooks.create')}
                    </Button>
                </div>
                <ConnectionGuide card="webhooks" defaultOpen={hooks.data.length === 0} failing={hooks.data.some((h) => webhookNotice(h) === 'holding' || webhookNotice(h) === 'autoPaused')} focus={guide.focus} />
                {hooks.data.length === 0 ? (
                    <Card>
                        <EmptyState icon={Webhook} title={t('integrations.webhooks.empty')} description={t('integrations.webhooks.emptyHint')} />
                    </Card>
                ) : (
                    hooks.data.map((h) => (
                        <Card key={h.id} data-testid="webhook-card">
                            <CardHeader className="igr:flex-row igr:items-start igr:justify-between igr:gap-3 igr:space-y-0">
                                <div className="igr:min-w-0">
                                    <CardTitle className="igr:flex igr:items-center igr:gap-2">
                                        <StatusDot tone={STATUS_TONE[h.status]} />
                                        {h.name ?? h.url}
                                        <Badge variant={h.status === 'active' ? 'success' : h.status === 'failing' ? 'warning' : 'outline'}>
                                            {t(`integrations.webhooks.status.${h.status}`)}
                                        </Badge>
                                        {h.include_pii && <Badge variant="warning">{t('integrations.webhooks.withPii')}</Badge>}
                                    </CardTitle>
                                    <CardDescription className="igr:mt-1 igr:truncate igr:font-mono igr:text-xs">{h.url}</CardDescription>
                                    <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">
                                        {t('integrations.webhooks.events', {
                                            count: h.events.length,
                                        })}
                                        : {h.events.join(', ')}
                                        {' · '}
                                        {h.last_success_at
                                            ? t('integrations.webhooks.lastSuccess', {
                                                  at: formatDateTime(h.last_success_at),
                                              })
                                            : t('integrations.webhooks.noSuccess')}
                                        {h.consecutive_failures > 0 && ` · ${t('integrations.webhooks.failures', { count: h.consecutive_failures })}`}
                                    </p>
                                    {h.previous_secret_until ? (
                                        <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">
                                            {t('integrations.webhooks.previousSecret', { until: formatDateTime(h.previous_secret_until) })}
                                        </p>
                                    ) : null}
                                </div>
                                <div className="igr:flex igr:shrink-0 igr:flex-wrap igr:justify-end igr:gap-1">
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
                                        <Send className="igr:size-3.5" aria-hidden />
                                        {t('integrations.webhooks.ping')}
                                    </Button>
                                    <Button variant="ghost" size="sm" onClick={() => setOpen(open === h.id ? null : h.id)}>
                                        {open === h.id ? t('integrations.webhooks.hideLog') : t('integrations.webhooks.showLog')}
                                    </Button>
                                    <Button variant="ghost" size="sm" onClick={() => setEditing(h)}>
                                        {t('integrations.edit')}
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        onClick={() =>
                                            save.mutate(
                                                {
                                                    id: h.id,
                                                    status: h.status === 'paused' ? 'active' : 'paused',
                                                },
                                                {
                                                    onError: (e) => toast.error(errorMessage(e, t)),
                                                },
                                            )
                                        }
                                    >
                                        {h.status === 'paused' ? t('integrations.webhooks.resume') : t('integrations.webhooks.pause')}
                                    </Button>
                                    <Button variant="ghost" size="sm" onClick={() => setRotating(h)}>
                                        {t('integrations.webhooks.rotate')}
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        className="igr:text-destructive"
                                        onClick={() =>
                                            window.confirm(t('integrations.webhooks.deleteConfirm')) &&
                                            remove.mutate(h.id, {
                                                onSuccess: () => toast.success(t('integrations.webhooks.deleted')),
                                            })
                                        }
                                    >
                                        {t('integrations.delete')}
                                    </Button>
                                </div>
                            </CardHeader>
                            {failed?.id === h.id ? <PingFailure delivery={failed.delivery} onDismiss={() => setFailed(null)} /> : null}
                            <HealthNotice h={h} />
                            {open === h.id && (
                                <CardContent>
                                    <DeliveriesLog ws={ws} webhook={h} />
                                </CardContent>
                            )}
                        </Card>
                    ))
                )}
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
                <Dialog open={secret !== null} onOpenChange={(o) => !o && setSecret(null)}>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>{t('integrations.webhooks.newSecret')}</DialogTitle>
                            <DialogDescription>{t('integrations.webhooks.signatureHint')}</DialogDescription>
                        </DialogHeader>
                        {secret && <SecretReveal label={t('integrations.webhooks.secret')} value={secret.value} />}
                        {secret?.until ? <p className="igr:text-[13px] igr:text-muted-foreground">{t('integrations.webhooks.previousSecret', { until: formatDateTime(secret.until) })}</p> : null}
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
        <CardContent>
            <Callout tone="danger" title={t('integrations.webhooks.pingFailed')} onDismiss={onDismiss}>
                <p>{reason}</p>
                {detail ? <p className="igr:break-words igr:font-mono igr:text-xs">{detail}</p> : null}
                <div className="igr:mt-2">
                    <GuideHelpButton problem={webhookProblem(delivery)} always />
                </div>
            </Callout>
        </CardContent>
    );
}

/** Qué pasa con el sistema que recibe los avisos (0.80.0): si está caído, lo que falta espera y sale solo. */
export function HealthNotice({ h }: { h: WebhookRow }) {
    const { t } = useTranslation();
    const notice = webhookNotice(h);
    if (notice === null) return null;
    const count = h.waiting ?? 0;
    return (
        <CardContent>
            <Callout tone={notice === 'sending' ? 'info' : 'warning'} title={t(`integrations.webhooks.health.${notice}`, { count })}>
                {notice === 'holding'
                    ? t('integrations.webhooks.health.holdingHelp', { count, since: formatDateTime(h.failing_since), next: formatDateTime(h.next_probe_at) })
                    : t(`integrations.webhooks.health.${notice}Help`)}
            </Callout>
        </CardContent>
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
                    className="igr:space-y-1.5"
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
                    <Label htmlFor="replay-since">{t('integrations.webhooks.replayFailedSince')}</Label>
                    <Input id="replay-since" type="datetime-local" value={since} onChange={(e) => setSince(e.target.value)} required />
                    <FieldError message={replay.error ? errorMessage(replay.error, t) : undefined} />
                </form>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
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
                <h3 className="igr:text-[13px] igr:font-semibold">{t('integrations.webhooks.log')}</h3>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                    <label className="igr:flex igr:items-center igr:gap-1.5 igr:text-xs">
                        <input type="checkbox" checked={failedOnly} onChange={(e) => setFailedOnly(e.target.checked)} />
                        {t('integrations.webhooks.failedOnly')}
                    </label>
                    {webhook.status !== 'paused' && (
                        <Button variant="outline" size="sm" onClick={() => setReplaying(true)}>
                            <RotateCw className="igr:size-3.5" aria-hidden />
                            {t('integrations.webhooks.replayFailedButton')}
                        </Button>
                    )}
                </div>
            </div>
            {replaying && <ReplayFailedDialog ws={ws} webhook={webhook} onClose={() => setReplaying(false)} />}
            {log.isError ? (
                <ErrorState error={log.error} onRetry={() => void log.refetch()} />
            ) : log.isPending ? (
                <Skeleton className="igr:h-20" />
            ) : log.data.data.length === 0 ? (
                <p className="igr:text-xs igr:text-muted-foreground">{t('integrations.webhooks.noDeliveries')}</p>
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
                                <TD className="igr:font-mono igr:text-xs">{d.event}</TD>
                                <TD className="igr:text-xs">
                                    {d.attempt} · {t(`integrations.webhooks.kind.${d.kind}`)}
                                </TD>
                                <TD className="igr:text-xs">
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
                                <TD className="igr:text-xs igr:text-muted-foreground">{formatDateTime(d.created_at)}</TD>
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
                                            <RotateCw className="igr:size-3.5" aria-hidden />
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
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="wh-name">{t('integrations.webhooks.name')}</Label>
                                <Input id="wh-name" value={name} onChange={(e) => setName(e.target.value)} placeholder="Make" maxLength={120} />
                            </div>
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="wh-url">{t('integrations.webhooks.url')}</Label>
                                <Input id="wh-url" type="url" value={url} onChange={(e) => setUrl(e.target.value)} required maxLength={500} />
                            </div>
                        </div>
                        <fieldset className="igr:space-y-2">
                            <legend className="igr:text-[13px] igr:font-medium">{t('integrations.webhooks.pickEvents')}</legend>
                            <div className="igr:grid igr:max-h-72 igr:gap-3 igr:overflow-y-auto igr:rounded-md igr:border igr:p-3 igr:sm:grid-cols-2">
                                {Object.entries(overview.events).map(([group, list]) => {
                                    const all = `${group === 'custom' ? 'custom' : (list[0] ?? '').split('.')[0]}.*`;
                                    const groupAll = group !== 'custom' && list.every((e) => e.startsWith(all.slice(0, -1)));
                                    return (
                                        <div key={group} className="igr:space-y-1">
                                            <p className="igr:text-xs igr:font-semibold">{t(`integrations.groups.${group}`)}</p>
                                            {groupAll && (
                                                <label className="igr:flex igr:items-center igr:gap-1.5 igr:text-xs">
                                                    <input type="checkbox" checked={events.includes(all)} onChange={(e) => toggle(all, e.target.checked)} />
                                                    <span className="igr:font-mono">{all}</span>
                                                    <span className="igr:text-muted-foreground">{t('integrations.webhooks.allOfGroup')}</span>
                                                </label>
                                            )}
                                            {list.map((ev) => (
                                                <label key={ev} className="igr:flex igr:items-center igr:gap-1.5 igr:text-xs">
                                                    <input
                                                        type="checkbox"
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
                        <label className="igr:flex igr:items-start igr:gap-2 igr:rounded-md igr:border igr:p-2 igr:text-xs">
                            <input type="checkbox" className="igr:mt-0.5" checked={pii} onChange={(e) => setPii(e.target.checked)} />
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
                            <Button variant="outline" onClick={onClose}>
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

import { Camera, CheckCircle2, Globe, Mail, MessageCircle, MessagesSquare, MoreHorizontal, Phone, ShieldAlert } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Progress } from '@/components/ui/progress';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatNumber, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type ChannelAccount, isConnected, UNOFFICIAL_PROVIDERS, useDisconnectChannel, useRotateSmsWebhook, useSyncChannel, useUpdateChannel } from './api';
import { AccountProblem } from './AccountProblem';
import { CapabilityNotes } from './CapabilityNotes';
import { CONTACTS_ABILITY, contactNamesNotice } from './iwContactNames';
import { IwManualWebhook } from './IwManualWebhook';
import { webhookRetry, webhookSeen } from './iwWebhook';
import { cardWebhook, isEmailApiProvider, smsCardInfo, TOKEN_WEBHOOK_PROVIDERS } from './providers';
import { ProviderWebhook } from './ProviderWebhook';
import { QualityBadge, StatusBadge } from './shared';
import { ZenderWebhook } from './ZenderWebhook';
import { zenderWebhookMissing } from './zenderSecret';

const ICONS = { email: Mail, whatsapp: MessageCircle, sms: Phone, messenger: MessagesSquare, instagram: Camera } as const;

// Perfil de WhatsApp Business y preguntas sugeridas (0.32.0, C11): se descarga al abrirse.
const WhatsAppProfileDialog = lazy(() => import('./dialogs/WhatsAppProfileDialog'));
// Comentarios de Instagram y Facebook al chat (0.32.0, C12): también se descarga al abrirse.
const CommentRepliesDialog = lazy(() => import('./dialogs/CommentRepliesDialog'));
// La IA en los comentarios (0.65.0): el mismo diálogo de Comentarios, se descarga al abrirse.
const CommentAiDialog = lazy(() => import('@/features/comments/CommentAiDialog'));
// Preguntas sugeridas de Messenger e Instagram (0.53.0): se descarga al abrirse.
const IceBreakersDialog = lazy(() => import('./dialogs/IceBreakersDialog'));
// Llamadas de WhatsApp (0.35.0): se descarga al abrirlo.
const CallingDialog = lazy(() => import('./dialogs/CallingDialog'));
// «Cambiar token» de una conexión hecha a mano (0.77.0): se descarga al abrirlo.
const ChannelTokenDialog = lazy(() => import('./dialogs/ChannelTokenDialog'));

export function AccountCard({ account, onTest, onDns, onReconnect }: { account: ChannelAccount; onTest: () => void; onDns: () => void; onReconnect?: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    // TIER_1K → «1.000 clientes al día» (límite de conversaciones iniciadas por la empresa).
    const tierLabel = (tier: string) => {
        const m = /^TIER_(\d+)(K?)$/.exec(tier);
        if (!m) return tier === 'TIER_UNLIMITED' ? t('channels.tierUnlimited') : t('channels.tier', { tier });
        return t('channels.tier', { tier: formatNumber(Number(m[1]) * (m[2] ? 1000 : 1), workspace.locale) });
    };
    const canManage = useCan('manageWorkspace');
    const canMarketing = useCan('manageMarketing');
    const update = useUpdateChannel(workspace.id);
    const sync = useSyncChannel(workspace.id);
    const disconnect = useDisconnectChannel(workspace.id);
    const rotate = useRotateSmsWebhook(workspace.id);
    const [confirm, setConfirm] = useState(false);
    const [rotating, setRotating] = useState(false);
    // 0.67.0: la URL de Infobip y BulkGate lleva su clave; si se filtró, quien administra el negocio la cambia.
    const canRotate = canManage && account.status !== 'disconnected' && (TOKEN_WEBHOOK_PROVIDERS as readonly string[]).includes(account.provider);
    const [profile, setProfile] = useState(false);
    const namesNotice = contactNamesNotice(account);
    // 0.77.0: con un problema de la cuenta manda su aviso; el último error, que suele decir lo mismo, no se repite.
    const lastError = account.problem ? null : account.last_error;
    const retry = canMarketing ? webhookRetry({ ...account, last_error: lastError }) : null;
    const seen = webhookSeen(account);
    const [manual, setManual] = useState(false);
    // Zender (revisión 2026-12): sin el secreto que genera Zender no entran los mensajes; quien administra lo pega aquí.
    const zenderMissing = canManage && zenderWebhookMissing(account);
    const [zenderForm, setZenderForm] = useState(false);
    const [comments, setComments] = useState(false);
    const [commentAi, setCommentAi] = useState(false);
    const [breakers, setBreakers] = useState(false);
    const [calling, setCalling] = useState(false);
    // 0.58.0: Infobip, BulkGate y, desde la 0.69.9, Twilio (la URL que se pega en su panel) y el correo por API (si falta el webhook).
    const hook = cardWebhook(account);
    const sms = smsCardInfo(account);
    const Icon = ICONS[account.channel];
    const fail = (error: unknown) => toast.error(t('channels.toast.failed'), isApiError(error) ? error.message : undefined);
    const isMetaCloud = account.provider === 'meta_cloud';
    // 0.77.0: conectado a mano con un token de Meta; se cambia aquí sin desconectar.
    const changeToken = canManage && account.can_change_token === true;
    const [token, setToken] = useState(false);
    // 0.77.0: estas se reactivan con su historial y sus ajustes al volver a conectarlas (`ChannelAccount::previous`).
    const comesBack = isMetaCloud || account.provider === 'meta_messenger' || account.provider === 'meta_instagram' || account.provider === 'imagina_whats';
    // «Comprobar conexión» (0.77.0): si Meta no dejó suscribir, lo dice; antes decía que todo estaba bien.
    const check = () =>
        sync.mutate(account.id, {
            onSuccess: (r) => {
                const wrong = r.data.problem?.message ?? r.data.last_error;
                if (wrong) toast.error(t('channels.toast.checkedProblem'), wrong);
                else toast.success(isMetaCloud ? t('channels.toast.synced', { count: r.templates }) : t('channels.toast.checked'));
            },
            onError: fail,
        });
    const warmup = account.warmup;

    return (
        <Card className="igr:flex igr:flex-col igr:gap-3 igr:p-4">
            <div className="igr:flex igr:items-start igr:gap-3">
                <span className="igr:flex igr:size-9 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-muted">
                    <Icon className="igr:size-4 igr:text-muted-foreground" aria-hidden="true" />
                </span>
                <div className="igr:min-w-0 igr:flex-1">
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                        <h3 className="igr:truncate igr:text-[13px] igr:font-semibold">{account.display_name}</h3>
                        {account.problem && isConnected(account) ? <Badge variant="destructive">{t('channels.status.problem')}</Badge> : <StatusBadge status={account.status} />}
                        {account.is_default && (
                            <Badge variant="secondary">
                                <CheckCircle2 className="igr:size-3" aria-hidden="true" />
                                {t('channels.default')}
                            </Badge>
                        )}
                        {UNOFFICIAL_PROVIDERS.includes(account.provider) && (
                            <Badge variant="warning">
                                <ShieldAlert className="igr:size-3" aria-hidden="true" />
                                {t('channels.unofficial')}
                            </Badge>
                        )}
                    </div>
                    <p className="igr:mt-0.5 igr:truncate igr:text-xs igr:text-muted-foreground">
                        {t(`channels.provider.${account.provider}`)}
                        {account.identity ? ` · ${account.identity}` : ''}
                        {account.channel === 'email' && account.from_email ? ` · ${account.from_email}` : ''}
                    </p>
                </div>
                {(canManage || canMarketing) && account.status !== 'disconnected' && (
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button variant="ghost" size="icon" aria-label={t('channels.actions.more')}>
                                <MoreHorizontal />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            {account.status === 'active' && canMarketing && !account.webhook_subscription && <DropdownMenuItem onSelect={onTest}>{t('channels.actions.test')}</DropdownMenuItem>}
                            {account.channel === 'email' && (account.provider === 'ses' || isEmailApiProvider(account.provider)) && <DropdownMenuItem onSelect={onDns}>{t('channels.actions.verifyDns')}</DropdownMenuItem>}
                            {(isMetaCloud || account.webhook_subscription || account.provider === 'imagina_whats' || isEmailApiProvider(account.provider)) && canMarketing && (
                                <DropdownMenuItem onSelect={check}>{t(isMetaCloud ? 'channels.actions.sync' : 'channels.actions.check')}</DropdownMenuItem>
                            )}
                            {changeToken && <DropdownMenuItem onSelect={() => setToken(true)}>{t('channels.actions.changeToken')}</DropdownMenuItem>}
                            {account.provider === 'meta_cloud' && canManage && <DropdownMenuItem onSelect={() => setProfile(true)}>{t('channels.actions.profile')}</DropdownMenuItem>}
                            {account.provider === 'meta_cloud' && canManage && account.calling ? (
                                <DropdownMenuItem onSelect={() => setCalling(true)}>{t(account.calling.enabled ? 'channels.actions.callingOn' : 'channels.actions.calling')}</DropdownMenuItem>
                            ) : null}
                            {(account.provider === 'meta_messenger' || account.provider === 'meta_instagram') && canManage && (
                                <DropdownMenuItem onSelect={() => setComments(true)}>{t('channels.actions.comments')}</DropdownMenuItem>
                            )}
                            {(account.provider === 'meta_messenger' || account.provider === 'meta_instagram') && canManage && (
                                <DropdownMenuItem onSelect={() => setCommentAi(true)}>{t('channels.actions.commentAi')}</DropdownMenuItem>
                            )}
                            {(account.provider === 'meta_messenger' || account.provider === 'meta_instagram') && canManage && account.status === 'active' && (
                                <DropdownMenuItem onSelect={() => setBreakers(true)}>{t('channels.actions.iceBreakers')}</DropdownMenuItem>
                            )}
                            {canManage && isConnected(account) && !account.is_default && !UNOFFICIAL_PROVIDERS.includes(account.provider) && (
                                <DropdownMenuItem onSelect={() => update.mutate({ id: account.id, is_default: true }, { onSuccess: () => toast.success(t('channels.toast.updated')), onError: fail })}>
                                    {t('channels.actions.makeDefault')}
                                </DropdownMenuItem>
                            )}
                            {canManage && (isConnected(account) || account.status === 'paused') && (
                                <DropdownMenuItem
                                    onSelect={() =>
                                        update.mutate({ id: account.id, status: account.status === 'paused' ? 'active' : 'paused' }, { onSuccess: () => toast.success(t('channels.toast.updated')), onError: fail })
                                    }
                                >
                                    {account.status === 'paused' ? t('channels.actions.resume') : t('channels.actions.pause')}
                                </DropdownMenuItem>
                            )}
                            {canRotate && <DropdownMenuItem onSelect={() => setRotating(true)}>{t('channels.actions.rotateWebhook')}</DropdownMenuItem>}
                            {canManage && (
                                <>
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem className="igr:text-destructive" onSelect={() => setConfirm(true)}>
                                        {t('channels.actions.disconnect')}
                                    </DropdownMenuItem>
                                </>
                            )}
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
            </div>
            <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                <QualityBadge account={account} />
                {account.messaging_limit_tier && <Badge variant="outline">{tierLabel(account.messaging_limit_tier)}</Badge>}
                {account.calling?.enabled ? <Badge variant="success">{t('channels.calling.badge')}</Badge> : null}
                {account.caps && <Badge variant="outline">{t('channels.caps', { hourly: account.caps.hourly, daily: account.caps.daily })}</Badge>}
                {account.domain && account.channel === 'email' && (
                    <Badge variant="outline">
                        <Globe className="igr:size-3" aria-hidden="true" />
                        {account.domain}
                    </Badge>
                )}
            </div>
            {account.channel === 'whatsapp' ? <CapabilityNotes caps={account.capabilities} /> : null}
            {warmup && (
                <div className="igr:space-y-1">
                    <p className="igr:text-xs igr:text-muted-foreground">
                        {warmup.limit === null ? t('channels.warmupDone') : t('channels.warmup', { day: warmup.day, sent: formatNumber(warmup.sent_today), limit: formatNumber(warmup.limit) })}
                    </p>
                    {warmup.limit !== null && <Progress value={Math.min(100, (warmup.sent_today / Math.max(1, warmup.limit)) * 100)} label={t('channels.warmup', { day: warmup.day, sent: warmup.sent_today, limit: warmup.limit })} />}
                </div>
            )}
            {account.webhook_subscription && (
                <div className="igr:space-y-1 igr:rounded-md igr:bg-muted igr:p-2.5 igr:text-xs igr:text-muted-foreground">
                    <p>{t('channels.social.webhook', { object: account.webhook_subscription.object, url: account.webhook_url ?? '' })}</p>
                    <p className="igr:font-mono igr:text-[11px]">{account.webhook_subscription.fields.join(', ')}</p>
                    <p>{t(account.channel === 'messenger' ? 'channels.social.messenger.rules' : 'channels.social.instagram.rules')}</p>
                </div>
            )}
            {account.status === 'paused' || account.status === 'reconnecting' ? <p className="igr:rounded-md igr:bg-warning/10 igr:p-2 igr:text-xs igr:text-warning">{t(`channels.statusHelp.${account.status}`)}</p> : null}
            <AccountProblem account={account} checking={sync.isPending} onCheck={check} onToken={changeToken ? () => setToken(true) : undefined} onReconnect={onReconnect} />
            {lastError && <p className="igr:rounded-md igr:bg-destructive/10 igr:p-2 igr:text-xs igr:text-destructive">{lastError}</p>}
            {lastError && changeToken ? (
                <Button size="sm" variant="outline" className="igr:self-start" onClick={() => setToken(true)}>
                    {t('channels.actions.changeToken')}
                </Button>
            ) : null}
            {hook && !hook.manual ? (
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                    {lastError ? null : <p className="igr:flex-1 igr:text-xs igr:text-muted-foreground">{t('channels.webhookSetup.missing')}</p>}
                    {canMarketing ? (
                        <Button
                            size="sm"
                            variant="outline"
                            loading={sync.isPending}
                            onClick={() =>
                                sync.mutate(account.id, {
                                    onSuccess: (r) => (r.data.webhook_ready === false ? toast.error(t('channels.webhookSetup.still')) : toast.success(t('channels.webhookSetup.fixed'))),
                                    onError: fail,
                                })
                            }
                        >
                            {t('channels.webhookSetup.retry')}
                        </Button>
                    ) : null}
                </div>
            ) : null}
            {hook?.url ? (
                <details open={hook.missing} className="igr:group igr:rounded-md igr:bg-muted igr:p-2.5">
                    <summary className="igr:cursor-pointer igr:text-xs igr:font-medium">{t('channels.webhookSetup.summary', { provider: t(`channels.provider.${account.provider}`) })}</summary>
                    <div className="igr:mt-2">
                        <ProviderWebhook provider={account.provider} url={hook.url} accountId={hook.secret ? account.id : undefined} />
                    </div>
                </details>
            ) : null}
            {sms ? (
                <p className="igr:text-xs igr:text-muted-foreground">
                    {[
                        sms.seenAt ? t('channels.sms.seen', { provider: t(`channels.provider.${account.provider}`), when: formatRelative(sms.seenAt, workspace.locale) }) : null,
                        sms.balance
                            ? sms.balance.credits
                                ? t('channels.sms.balanceCredits', { provider: t(`channels.provider.${account.provider}`), amount: formatNumber(sms.balance.amount, workspace.locale) })
                                : t('channels.sms.balance', { provider: t(`channels.provider.${account.provider}`), amount: formatNumber(sms.balance.amount, workspace.locale), currency: sms.balance.currency ?? '' })
                            : null,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </p>
            ) : null}
            {retry ? (
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                    {retry === 'missing' && !lastError ? <p className="igr:flex-1 igr:text-xs igr:text-muted-foreground">{t('channels.imaginaWhats.webhookMissing')}</p> : null}
                    <Button
                        size="sm"
                        variant="outline"
                        loading={sync.isPending}
                        onClick={() =>
                            sync.mutate(account.id, {
                                onSuccess: (r) => (r.data.last_error ? toast.error(t('channels.imaginaWhats.webhookStill')) : toast.success(t('channels.imaginaWhats.webhookFixed'))),
                                onError: fail,
                            })
                        }
                    >
                        {t('channels.imaginaWhats.webhookRetry')}
                    </Button>
                    <Button size="sm" variant="ghost" aria-expanded={manual} onClick={() => setManual((v) => !v)}>
                        {t('channels.imaginaWhats.manual.open')}
                    </Button>
                </div>
            ) : null}
            {retry && manual ? <IwManualWebhook account={account} onSaved={() => setManual(false)} /> : null}
            {zenderMissing ? (
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                    <p className="igr:flex-1 igr:text-xs igr:text-muted-foreground">{t('channels.zender.webhook.missing')}</p>
                    <Button size="sm" variant="outline" aria-expanded={zenderForm} onClick={() => setZenderForm((v) => !v)}>
                        {t('channels.zender.webhook.open')}
                    </Button>
                </div>
            ) : null}
            {zenderMissing && zenderForm ? <ZenderWebhook account={account} onSaved={() => setZenderForm(false)} /> : null}
            {seen === 'seen' ? (
                <p className="igr:text-xs igr:text-muted-foreground">{t('channels.imaginaWhats.seen', { when: formatRelative(account.webhook_seen_at, workspace.locale) })}</p>
            ) : seen === 'waiting' ? (
                <p className="igr:rounded-md igr:bg-muted igr:p-2.5 igr:text-xs igr:text-muted-foreground">{t('channels.imaginaWhats.manual.waiting')}</p>
            ) : null}
            {namesNotice ? (
                <p className="igr:rounded-md igr:bg-muted igr:p-2.5 igr:text-xs igr:text-muted-foreground">{t(`channels.imaginaWhats.namesCard.${namesNotice}`, { ability: CONTACTS_ABILITY })}</p>
            ) : null}

            {profile ? (
                <Suspense fallback={null}>
                    <WhatsAppProfileDialog account={account} onClose={() => setProfile(false)} />
                </Suspense>
            ) : null}
            {comments ? (
                <Suspense fallback={null}>
                    <CommentRepliesDialog account={account} onClose={() => setComments(false)} />
                </Suspense>
            ) : null}
            {commentAi ? (
                <Suspense fallback={null}>
                    <CommentAiDialog
                        account={{ id: account.id, name: account.display_name, network: account.provider === 'meta_instagram' ? 'instagram' : 'facebook' }}
                        onClose={() => setCommentAi(false)}
                    />
                </Suspense>
            ) : null}
            {breakers ? (
                <Suspense fallback={null}>
                    <IceBreakersDialog account={account} onClose={() => setBreakers(false)} />
                </Suspense>
            ) : null}
            {token ? (
                <Suspense fallback={null}>
                    <ChannelTokenDialog account={account} onClose={() => setToken(false)} />
                </Suspense>
            ) : null}
            {calling ? (
                <Suspense fallback={null}>
                    <CallingDialog account={account} onClose={() => setCalling(false)} />
                </Suspense>
            ) : null}

            <Dialog open={rotating} onOpenChange={setRotating}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('channels.rotateWebhook.title')}</DialogTitle>
                        <DialogDescription>{t('channels.rotateWebhook.description', { provider: t(`channels.provider.${account.provider}`) })}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRotating(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            loading={rotate.isPending}
                            onClick={() =>
                                rotate.mutate(account.id, {
                                    onSuccess: () => {
                                        setRotating(false);
                                        toast.success(t('channels.rotateWebhook.done', { provider: t(`channels.provider.${account.provider}`) }));
                                    },
                                    onError: fail,
                                })
                            }
                        >
                            {t('channels.rotateWebhook.confirm')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={confirm} onOpenChange={setConfirm}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('channels.disconnect.title', { name: account.display_name })}</DialogTitle>
                        <DialogDescription>
                            {t('channels.disconnect.description')}
                            {comesBack ? ` ${t('channels.disconnect.comesBack')}` : ''}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setConfirm(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            variant="destructive"
                            loading={disconnect.isPending}
                            onClick={() =>
                                disconnect.mutate(account.id, {
                                    onSuccess: () => {
                                        setConfirm(false);
                                        toast.success(t('channels.toast.disconnected'));
                                    },
                                    onError: fail,
                                })
                            }
                        >
                            {t('channels.disconnect.confirm')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Card>
    );
}

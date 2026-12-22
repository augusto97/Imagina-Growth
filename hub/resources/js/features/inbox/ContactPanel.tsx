import { BadgeCheck, Brain, CreditCard, ExternalLink, Megaphone, MessageCircle, Target, X } from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Select } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatDateTime, formatMoney, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { BriefCard } from '@/features/leads/BriefCard';
import { FormAnswers } from '@/features/leads/FormAnswers';
import { MoveDialog } from '@/features/leads/MoveDialog';
import { QualificationCard } from '@/features/leads/QualificationCard';
import { temperatureTone } from '@/features/leads/logic';
import type { Stage } from '@/features/leads/types';
import { errorMessage } from '@/features/contacts/errors';
import { toast } from '@/stores/toast';
import { HighlightsCard } from '@/features/contacts/HighlightsCard';
import { shownHighlightKeys } from '@/features/contacts/highlights';
import { useHighlights } from '@/features/contacts/highlightsApi';
import { ChatBoards } from '@/features/boards/ChatBoards';
import { ChargesCard } from '@/features/payments/ChargesCard';
import { OptInAsk } from '@/features/contacts/OptInAsk';
import { cn } from '@/lib/cn';
import { useContactPanel, useConversationActions, useConversationSnapshot, useForgetAiMemory } from './api';
import { ChannelIcon } from './ChannelIcon';
import { confirmState } from './chatPayment';
import { ConfirmPaymentDialog } from './ConfirmPaymentDialog';
import { InStorePurchase } from './InStorePurchase';
import { OrderActionsRow } from './OrderActions';
import { ShipmentRow } from './ShipmentRow';
import { canChangeStage, stageMove, stageOptions, useAddToFunnel, useChatLeadStage } from './funnel';
import { ContactSuggestions } from './Premium';
import { adWindowLine, type AdWindowLine } from './adWindow';
import { initials, newClientId, sellsOnline, visitorPresence } from './lib';
import { RenameContact } from './RenameContact';
import type { AiMemory, PanelLead, WebVisitor } from './types';

/**
 * El perfil del contacto (columna al lado del chat desde xl; hoja aparte por debajo, InboxPage): el lead con su ficha,
 * grupos y origen y, si vende en línea, pedidos, carrito actual, puntos y último producto visto.
 */
export function ContactPanel({ id }: { id: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const panel = useContactPanel(workspace.id, id);
    const conversation = useConversationSnapshot(workspace.id, id);
    const actions = useConversationActions(workspace.id, id);
    const money = (v: string, currency?: string | null) => formatMoney(v, currency ?? workspace.currency, workspace.locale);
    // «Confirmar pago» (0.32.0, C4): el pedido elegido para el diálogo.
    const [confirming, setConfirming] = useState<string | null>(null);
    // «Enviar enlace de pago» (0.16.0): el enlace «pagar este pedido» de WooCommerce de un pedido pendiente, por el chat.
    const sendPayLink = (orderId: string) =>
        actions.send.mutate(
            { type: 'pending_payment', order_id: orderId, client_id: newClientId() },
            {
                onSuccess: () => toast.success(t('inbox.panel.payLinkSent')),
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );

    if (blockedByError(panel)) {
        return (
            <div className="igr:p-3">
                <ErrorState error={panel.error} onRetry={() => void panel.refetch()} />
            </div>
        );
    }
    if (!panel.data) {
        return (
            <div className="igr:space-y-2 igr:p-3">
                <Skeleton className="igr:h-16" />
                <Skeleton className="igr:h-24" />
            </div>
        );
    }
    const d = panel.data;
    if (!('contact' in d)) return null;
    const c = d.contact;
    const store = sellsOnline(workspace);

    return (
        <div className="igr:space-y-4 igr:p-4 igr:text-xs">
            <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
                <span aria-hidden className="igr:flex igr:size-10 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-sm igr:font-semibold igr:text-brand-soft-foreground">
                    {initials(c.name)}
                </span>
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:flex igr:items-center igr:gap-1 igr:text-sm igr:font-semibold">
                        <span className="igr:truncate">{c.name}</span>
                        <RenameContact conversationId={id} name={c.name} className="igr:size-6 igr:shrink-0" />
                    </p>
                    <p className="igr:truncate igr:text-muted-foreground">{[c.phone, c.city].filter(Boolean).join(' · ')}</p>
                </div>
            </div>
            <div className="igr:flex igr:flex-wrap igr:gap-1">
                {c.lifecycle_stage ? (
                    <Badge variant="secondary">
                        {t(`stages.${c.lifecycle_stage}`, {
                            defaultValue: c.lifecycle_stage,
                        })}
                    </Badge>
                ) : null}
                {c.rfm_segment ? (
                    <Badge variant="outline">
                        {t(`contacts.rfm.${c.rfm_segment}`, {
                            defaultValue: c.rfm_segment,
                        })}
                    </Badge>
                ) : null}
                {c.tier ? <Badge>{c.tier}</Badge> : null}
                {d.origin.ad ? (
                    <Badge variant="warning">
                        <Megaphone className="igr:size-3" aria-hidden />
                        {t('inbox.panel.fromAd')}
                    </Badge>
                ) : null}
            </div>
            <AdWindowNote line={adWindowLine(d.origin.ad_window)} />
            {conversation.data?.channel === 'web' ? <WebVisitorSection visitor={conversation.data.visitor ?? null} phone={c.phone} /> : null}
            {/* 0.19.0: lo que la persona contó en el chat para guardar en su ficha, y los destacados del perfil. */}
            <ContactSuggestions conversationId={id} />
            {/* 0.32.0, K12: pedir permiso de promociones con dos botones mientras la ventana de 24 h está abierta. */}
            {conversation.data?.channel === 'whatsapp' ? <OptInAsk source={{ kind: 'conversation', id }} where="inbox" /> : null}
            <HighlightsCard source={{ kind: 'chat', id }} compact />
            {d.lead ? <LeadSection lead={d.lead} conversationId={id} /> : d.lead_offer ? <AddToFunnel conversationId={id} /> : null}
            {/* Cobros (0.51.0): los enlaces de Mercado Pago o Wompi de la persona y «Cobrar». */}
            {d.charges ? <ChargesCard source={{ kind: 'chat', id }} charges={d.charges} hasChat /> : null}
            {/* Tableros (0.43.0): mover a la persona de columna en los tableros que arma el equipo. */}
            <ChatBoards conversationId={id} />
            {d.ai_memory ? <AiMemorySection id={id} memory={d.ai_memory} /> : null}
            <FormAnswers forms={d.form_answers} />
            {/* Compras en el local (0.56.0): con el programa de puntos activo y la opción encendida. */}
            {d.in_store ? <InStorePurchase conversationId={id} info={d.in_store} /> : null}
            {store ? (
                <>
                <dl className="igr:grid igr:grid-cols-2 igr:gap-2">
                    <Fact label={t('inbox.panel.orders')} value={formatNumber(c.orders_count, workspace.locale)} />
                    <Fact label={t('inbox.panel.revenue')} value={money(c.revenue_total)} />
                    <Fact label={t('inbox.panel.points')} value={formatNumber(c.points, workspace.locale)} />
                    <Fact label={t('inbox.panel.wallet')} value={money(c.wallet)} />
                </dl>
                <Section title={t('inbox.panel.cart')}>
                    {d.cart ? (
                        <div className="igr:space-y-1">
                            <p>
                                {t('inbox.panel.cartSummary', {
                                    count: d.cart.items_count,
                                    total: money(d.cart.subtotal, d.cart.currency),
                                })}{' '}
                                <Badge variant={d.cart.status === 'abandoned' ? 'warning' : 'secondary'}>
                                    {t(`inbox.panel.cartStatus.${d.cart.status}`, {
                                        defaultValue: d.cart.status,
                                    })}
                                </Badge>
                            </p>
                            <ul className="igr:text-muted-foreground">
                                {d.cart.items.map((i, k) => (
                                    <li key={k}>
                                        {i.qty} × {i.name ?? '—'}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : (
                        <p className="igr:text-muted-foreground">{t('inbox.panel.noCart')}</p>
                    )}
                </Section>
                <Section title={t('inbox.panel.lastOrders')}>
                    {d.orders.length === 0 ? (
                        <p className="igr:text-muted-foreground">{t('inbox.panel.noOrders')}</p>
                    ) : (
                        <ul className="igr:space-y-1">
                            {d.orders.map((o) => (
                                <li key={o.id} className="igr:space-y-1">
                                    <div className="igr:flex igr:justify-between igr:gap-2">
                                        <span>
                                            #{o.number ?? '—'} ·{' '}
                                            {t(`orderStatus.${o.status}`, {
                                                defaultValue: o.status,
                                            })}
                                        </span>
                                        <span className="igr:tabular-nums">{money(o.total, o.currency)}</span>
                                    </div>
                                    {confirmState(o) !== 'hidden' ? (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            className="igr:h-7 igr:w-full"
                                            title={confirmState(o) === 'ready' ? undefined : t(`inbox.payment.blocked.${confirmState(o)}`)}
                                            onClick={() => setConfirming(o.id)}
                                        >
                                            <BadgeCheck aria-hidden />
                                            {t('inbox.payment.open')}
                                        </Button>
                                    ) : null}
                                    {o.shipment ? <ShipmentRow conversationId={id} shipment={o.shipment} /> : null}
                                    <OrderActionsRow conversationId={id} order={o} />
                                    {o.can_pay ? (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            className="igr:h-7 igr:w-full"
                                            loading={actions.send.isPending && actions.send.variables.order_id === o.id}
                                            disabled={actions.send.isPending}
                                            onClick={() => sendPayLink(o.id)}
                                        >
                                            <CreditCard aria-hidden />
                                            {t('inbox.panel.sendPayLink')}
                                        </Button>
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                    )}
                    {confirming ? <ConfirmPaymentDialog conversationId={id} orderId={confirming} onClose={() => setConfirming(null)} /> : null}
                </Section>
                <Section title={t('inbox.panel.lastViewed')}>
                    <p className={d.last_product_viewed ? '' : 'igr:text-muted-foreground'}>
                        {d.last_product_viewed
                            ? `${d.last_product_viewed.name} · ${formatDate(d.last_product_viewed.at, workspace.locale, workspace.timezone)}`
                            : t('inbox.panel.nothingViewed')}
                    </p>
                </Section>
                </>
            ) : null}
            <Section title={t('inbox.panel.segments')}>
                {d.segments.length === 0 ? (
                    <p className="igr:text-muted-foreground">—</p>
                ) : (
                    <div className="igr:flex igr:flex-wrap igr:gap-1">
                        {d.segments.map((s) => (
                            <Badge key={s} variant="outline">
                                {s}
                            </Badge>
                        ))}
                    </div>
                )}
            </Section>
            <Button asChild size="sm" variant="outline" className="igr:w-full">
                <Link to={`/w/${workspace.id}/contactos/${c.id}`}>
                    <ExternalLink aria-hidden />
                    {t('inbox.panel.profile')}
                </Link>
            </Button>
        </div>
    );
}

/** Solo enlaces http(s): la página la informa el navegador del visitante. */
function safePage(url: string): string | null {
    return /^https?:\/\//i.test(url) ? url : null;
}

/**
 * El visitante del chat de la web (0.21.0, docs/diseno/chat-web.md §2): «En la web ahora» o «Salió hace 12 min», la
 * página que mira (o la última) y de dónde llegó. Si dejó su WhatsApp y ya hay un chat de WhatsApp con él, «Seguir por
 * WhatsApp» lo abre en la bandeja.
 */
export function WebVisitorSection({ visitor, phone }: { visitor: WebVisitor | null; phone: string | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [now, setNow] = useState(() => new Date());
    useEffect(() => {
        const timer = window.setInterval(() => setNow(new Date()), 30_000);
        return () => window.clearInterval(timer);
    }, []);
    const presence = visitorPresence(visitor, now);
    const online = presence.state === 'online';
    const status =
        presence.state === 'online'
            ? t('inbox.panel.visitor.online')
            : presence.state === 'left'
              ? presence.days > 0
                  ? t('inbox.panel.visitor.leftDays', { count: presence.days })
                  : presence.hours > 0
                    ? t('inbox.panel.visitor.leftHours', { count: presence.hours })
                    : t('inbox.panel.visitor.leftMinutes', { count: presence.minutes })
              : t('inbox.panel.visitor.unknown');
    const page = visitor?.page ?? null;
    const href = page ? safePage(page.url) : null;
    const whatsapp = visitor?.whatsapp_conversation_id ?? null;
    return (
        <section aria-label={t('inbox.panel.visitor.title')} className="igr:space-y-1.5 igr:rounded-lg igr:bg-muted/60 igr:p-3">
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:font-medium igr:text-foreground">
                <ChannelIcon channel="web" />
                <span className={cn('igr:size-2 igr:shrink-0 igr:rounded-full', online ? 'igr:bg-success' : 'igr:bg-muted-foreground/40')} aria-hidden />
                <span>{status}</span>
            </p>
            {page ? (
                <p className="igr:min-w-0 igr:text-muted-foreground">
                    {t(online ? 'inbox.panel.visitor.page' : 'inbox.panel.visitor.lastPage')}{' '}
                    {href ? (
                        <a href={href} target="_blank" rel="noopener noreferrer" className="igr:break-words igr:font-medium igr:text-primary igr:hover:underline">
                            {page.title || href}
                        </a>
                    ) : (
                        <span className="igr:font-medium igr:text-foreground">{page.title || page.url}</span>
                    )}
                </p>
            ) : null}
            {visitor?.source ? <p className="igr:text-muted-foreground">{t('inbox.panel.visitor.source', { source: visitor.source })}</p> : null}
            {whatsapp ? (
                <Button asChild size="sm" variant="outline" className="igr:mt-1 igr:h-7 igr:w-full">
                    <Link to={`/w/${workspace.id}/bandeja/${whatsapp}`}>
                        <MessageCircle aria-hidden />
                        {t('inbox.panel.visitor.followWhatsapp')}
                    </Link>
                </Button>
            ) : phone ? (
                <p className="igr:text-muted-foreground">{t('inbox.panel.visitor.leftWhatsapp')}</p>
            ) : null}
        </section>
    );
}

/**
 * El lead del contacto: etapa, temperatura y la ficha que la IA llena con este chat. La etapa y la temperatura solo van
 * aquí si los destacados de arriba no las muestran ya (misma consulta en caché, 0.20.0): nada se dice dos veces.
 */
export function LeadSection({ lead, conversationId }: { lead: PanelLead; conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const shown = shownHighlightKeys(useHighlights(workspace.id, { kind: 'chat', id: conversationId }).data);
    const changeable = canChangeStage(lead);
    return (
        <div className="igr:space-y-2 igr:rounded-lg igr:bg-muted/60 igr:p-2.5">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                <span className="igr:text-[11px] igr:font-semibold igr:uppercase igr:tracking-wide igr:text-muted-foreground">{t('inbox.panel.lead')}</span>
                {changeable || shown.has('lead_stage') ? null : <Badge variant="secondary">{lead.stage_label}</Badge>}
                {shown.has('temperature') ? null : (
                    <Badge variant={temperatureTone(lead.temperature)}>
                        {lead.score} · {t(`leads.temperature.${lead.temperature}`)}
                    </Badge>
                )}
            </div>
            {changeable ? <StagePicker lead={lead} conversationId={conversationId} /> : null}
            {lead.owner ? <p className="igr:text-muted-foreground">{t('inbox.panel.leadOwner', { name: lead.owner.name })}</p> : null}
            <BriefCard key={lead.brief_updated_at ?? 'empty'} leadId={lead.id} brief={lead.brief} editable={lead.can_open} compact />
            <QualificationCard qualification={lead.qualification} compact />
            {lead.can_open ? (
                <Link to={`/w/${workspace.id}/leads?lead=${lead.id}`} className="igr:inline-flex igr:items-center igr:gap-1 igr:text-primary igr:hover:underline">
                    {t('inbox.panel.openLead')}
                    <ExternalLink className="igr:size-3" aria-hidden />
                </Link>
            ) : null}
        </div>
    );
}

/**
 * La etapa del lead desde el chat (0.41.0): una abierta cambia enseguida; ganado pide el valor y perdido el motivo, con el
 * mismo diálogo de Leads.
 */
function StagePicker({ lead, conversationId }: { lead: PanelLead; conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const move = useChatLeadStage(workspace.id, conversationId);
    const [asking, setAsking] = useState<Stage | null>(null);
    const apply = (stage: Stage, extra: { value?: string | null; lost_reason?: string | null } = {}) =>
        move.mutate(
            { id: lead.id, stage: stage.key, ...extra },
            {
                onSuccess: () => toast.success(t('inbox.panel.funnel.moved', { stage: stage.label })),
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    return (
        <div className="igr:space-y-1">
            <label htmlFor={`lead-stage-${lead.id}`} className="igr:text-muted-foreground">
                {t('inbox.panel.funnel.stage')}
            </label>
            <Select
                id={`lead-stage-${lead.id}`}
                className="igr:h-8 igr:text-xs"
                value={lead.stage}
                disabled={move.isPending}
                onChange={(e) => {
                    const next = stageMove(lead, e.target.value);
                    if (next.kind === 'direct') apply(next.stage);
                    if (next.kind === 'ask') setAsking(next.stage);
                }}
            >
                {stageOptions(lead).map((s) => (
                    <option key={s.key} value={s.key}>
                        {s.label}
                    </option>
                ))}
            </Select>
            {asking ? (
                <MoveDialog
                    stage={asking}
                    initialValue={null}
                    onCancel={() => setAsking(null)}
                    onConfirm={(extra) => {
                        apply(asking, extra);
                        setAsking(null);
                    }}
                />
            ) : null}
        </div>
    );
}

/** «Agregar al embudo» (0.41.0): sin lead abierto, crea el de esta persona para seguir su avance en Leads. */
function AddToFunnel({ conversationId }: { conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const add = useAddToFunnel(workspace.id, conversationId);
    return (
        <div className="igr:space-y-2 igr:rounded-lg igr:bg-muted/60 igr:p-2.5">
            <p className="igr:text-muted-foreground">{t('inbox.panel.funnel.help')}</p>
            <Button
                size="sm"
                variant="outline"
                loading={add.isPending}
                onClick={() =>
                    add.mutate(undefined, {
                        onSuccess: () => toast.success(t('inbox.panel.funnel.added')),
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            >
                <Target />
                {t('inbox.panel.funnel.add')}
            </Button>
        </div>
    );
}

/**
 * Lo que recuerda la IA (0.12.0): lo que la persona ya le contó, para no volver a preguntarlo (también en otro chat).
 * Se puede olvidar un dato o todo.
 */
function AiMemorySection({ id, memory }: { id: string; memory: AiMemory }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const forget = useForgetAiMemory(workspace.id, id);
    const [confirm, setConfirm] = useState(false);
    const run = (index: number | null) =>
        forget.mutate(index, {
            onSuccess: () => {
                setConfirm(false);
                toast.success(t(index === null ? 'inbox.panel.memory.forgotAll' : 'inbox.panel.memory.forgot'));
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    return (
        <section className="igr:space-y-2 igr:rounded-lg igr:bg-brand-soft/70 igr:p-3">
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                <h3 className="igr:flex igr:items-center igr:gap-1.5 igr:text-[11px] igr:font-semibold igr:uppercase igr:tracking-wide igr:text-muted-foreground">
                    <Brain className="igr:size-3.5" aria-hidden />
                    {t('inbox.panel.memory.title')}
                </h3>
                <Button type="button" variant="ghost" size="sm" className="igr:h-7 igr:px-2 igr:text-xs" onClick={() => setConfirm(true)}>
                    {t('inbox.panel.memory.forgetAll')}
                </Button>
            </div>
            {memory.facts.length > 0 ? (
                <ul className="igr:space-y-1">
                    {memory.facts.map((fact, i) => (
                        <li key={`${i}-${fact}`} className="igr:group igr:flex igr:items-start igr:gap-1.5">
                            <span className="igr:mt-2 igr:size-1.5 igr:shrink-0 igr:rounded-full igr:bg-violet-400" aria-hidden />
                            <span className="igr:min-w-0 igr:flex-1">{fact}</span>
                            <button
                                type="button"
                                className="igr:shrink-0 igr:rounded igr:p-0.5 igr:text-muted-foreground igr:opacity-60 igr:hover:bg-background igr:hover:opacity-100 igr:focus-visible:opacity-100 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                                aria-label={t('inbox.panel.memory.forget', { fact })}
                                title={t('inbox.panel.memory.forgetShort')}
                                disabled={forget.isPending}
                                onClick={() => run(i)}
                            >
                                <X className="igr:size-3.5" aria-hidden />
                            </button>
                        </li>
                    ))}
                </ul>
            ) : null}
            {memory.pending ? (
                <p className="igr:text-muted-foreground">
                    <span className="igr:font-medium igr:text-foreground">{t('inbox.panel.memory.pending')}</span> {memory.pending}
                </p>
            ) : null}
            <p className="igr:text-[11px] igr:text-muted-foreground">{t('inbox.panel.memory.help')}</p>
            <ConfirmDialog
                open={confirm}
                onOpenChange={setConfirm}
                title={t('inbox.panel.memory.confirmTitle')}
                description={t('inbox.panel.memory.confirmHelp')}
                confirmLabel={t('inbox.panel.memory.forgetAll')}
                tone="danger"
                loading={forget.isPending}
                onConfirm={() => run(null)}
            />
        </section>
    );
}

function Fact({ label, value }: { label: string; value: string }) {
    return (
        <div className="igr:rounded-lg igr:bg-muted/60 igr:px-2.5 igr:py-2">
            <dt className="igr:text-[11px] igr:text-muted-foreground">{label}</dt>
            <dd className="igr:font-semibold igr:tabular-nums">{value}</dd>
        </div>
    );
}

function Section({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section>
            <h3 className="igr:mb-1 igr:text-[11px] igr:font-semibold igr:uppercase igr:tracking-wide igr:text-muted-foreground">{title}</h3>
            {children}
        </section>
    );
}

/** Ventana gratis del anuncio (0.45.0): «Responde antes de…» mientras nadie responde, «Gratis hasta…» ya abierta. */
function AdWindowNote({ line }: { line: AdWindowLine | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (!line) {
        return null;
    }
    const at = formatDateTime(line.at, workspace.locale, workspace.timezone);

    return (
        <p
            className={cn(
                'igr:mt-2 igr:rounded-md igr:px-2 igr:py-1.5 igr:text-xs',
                line.kind === 'free' ? 'igr:bg-success/10 igr:text-success' : 'igr:bg-warning/10 igr:text-warning',
            )}
            data-testid="ad-window"
        >
            {line.kind === 'free'
                ? t('inbox.panel.adWindow.free', { at })
                : t('inbox.panel.adWindow.reply', { at, hours: line.hours })}
        </p>
    );
}

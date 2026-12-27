import { ArrowUpRight, BadgeCheck, Brain, CircleCheck, Clock3, CreditCard, Megaphone, MessageCircle, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Badge, StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { ErrorState } from '@/components/ui/misc';
import { SIDE_ACTION, SIDE_LINK, SIDE_SECTIONS, SideFacts, SideSection } from '@/components/ui/side-section';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime, formatMoney, formatNumber, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { BriefCard } from '@/features/leads/BriefCard';
import { FormAnswers } from '@/features/leads/FormAnswers';
import { QualificationCard } from '@/features/leads/QualificationCard';
import { TemperatureTag } from '@/features/leads/TemperatureTag';
import { errorMessage } from '@/features/contacts/errors';
import { toast } from '@/stores/toast';
import { HighlightsCard } from '@/features/contacts/HighlightsCard';
import { type HighlightKey, shownHighlightKeys } from '@/features/contacts/highlights';
import { useHighlights } from '@/features/contacts/highlightsApi';
import { ChatBankCard } from '@/features/bank-notices/ChatBankCard';
import { ChargesCard } from '@/features/payments/ChargesCard';
import { ContactCases } from '@/features/cases/ContactCases';
import { ContactPackagesCard } from '@/features/packages/ContactPackagesCard';
import { QuotesHistory } from '@/features/sales-quotes/QuotesSection';
import { OptInAsk } from '@/features/contacts/OptInAsk';
import { cn } from '@/lib/cn';
import { useContactPanel, useConversationActions, useConversationSnapshot, useForgetAiMemory } from './api';
import { ChannelIcon } from './ChannelIcon';
import { confirmState } from './chatPayment';
import { ConfirmPaymentDialog } from './ConfirmPaymentDialog';
import { InStorePurchase } from './InStorePurchase';
import { OrderActionsNote, OrderActionsRow } from './OrderActions';
import { ShipmentRow } from './ShipmentRow';
import { ProgressCard } from './ProgressCard';
import { ContactSuggestions } from './Premium';
import { adWindowLine, type AdWindowLine } from './adWindow';
import { newClientId, sellsOnline, visitorPresence } from './lib';
import { isGuest, isGuestPanel } from './mentions/guest';
import { NamedPanel } from './mentions/NamedPanel';
import { CartSection, OrderLine } from './PanelPurchases';
import { RenameContact } from './RenameContact';
import type { AiMemory, ContactPanelData, PanelLead, WebVisitor } from './types';

/**
 * El perfil del contacto (columna al lado del chat desde xl; hoja aparte por debajo, InboxPage). A quien solo nombraron en el chat
 * (0.88.0) le toca otro más corto, `NamedPanel`: el completo pide cosas que el hub le niega.
 */
export function ContactPanel({ id }: { id: string }) {
    const { workspace } = useWorkspace();
    const panel = useContactPanel(workspace.id, id);
    const chat = useConversationSnapshot(workspace.id, id);
    const seesAll = useCan('viewAllContacts');
    const guest = isGuest(chat.data);
    // Si el chat pasa a ser suyo (o deja de serlo) con el panel abierto, lo que hay guardado es del otro.
    const outdated = chat.data !== undefined && panel.data !== undefined && isGuestPanel(panel.data) !== guest;
    const { refetch } = panel;
    useEffect(() => {
        if (outdated) void refetch();
    }, [outdated, refetch]);

    if (blockedByError(panel)) {
        return (
            <div className="igr:p-3">
                <ErrorState error={panel.error} onRetry={() => void panel.refetch()} />
            </div>
        );
    }
    // Quien no ve todos los chats puede ser invitado: hasta saberlo no se pinta el completo.
    if (!panel.data || (!seesAll && chat.data === undefined && !blockedByError(chat))) return <PanelSkeleton />;
    if (isGuestPanel(panel.data)) {
        return (
            <NamedPanel conversationId={id} seed={chat.data?.contact?.id} data={panel.data}>
                {/* Sin el enlace a su chat de WhatsApp: ese no lo puede abrir. */}
                {chat.data?.channel === 'web' ? <WebVisitorSection visitor={chat.data.visitor ? { ...chat.data.visitor, whatsapp_conversation_id: null } : null} phone={null} /> : null}
            </NamedPanel>
        );
    }
    return guest ? <PanelSkeleton /> : <FullPanel id={id} d={panel.data} />;
}

/**
 * El perfil completo: un apartado debajo del otro, separados por la línea de pelo y sin cajas (v5): quién es, en qué va, lo que hay que
 * saber para atenderlo y sus compras. Lo que no tiene nada que decir no aparece, y ningún dato sale dos veces.
 */
function FullPanel({ id, d }: { id: string; d: ContactPanelData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const conversation = useConversationSnapshot(workspace.id, id);
    const highlights = useHighlights(workspace.id, { kind: 'chat', id });
    if (!('contact' in d)) return null;
    const c = d.contact;
    const money = (v: string, currency?: string | null) => formatMoney(v, currency ?? workspace.currency, workspace.locale);
    // Lo que los destacados ya dicen (compras, puntos y nivel) no se repite; se espera a tenerlos para no pintar y quitar.
    const shown = shownHighlightKeys(highlights.data);
    const settled = !highlights.isPending;
    const store = sellsOnline(workspace);
    // El grupo por sus compras va junto al nombre: abajo no se repite.
    const rfm = c.rfm_segment ? t(`contacts.rfm.${c.rfm_segment}`, { defaultValue: c.rfm_segment }) : null;
    const groups = d.segments.filter((s) => s !== rfm);
    const facts =
        store && settled
            ? [
                  ...(!shown.has('value') && c.orders_count > 0
                      ? [
                            { label: t('inbox.panel.orders'), value: formatNumber(c.orders_count, workspace.locale) },
                            { label: t('inbox.panel.revenue'), value: money(c.revenue_total) },
                        ]
                      : []),
                  ...(!shown.has('loyalty') && c.points > 0 ? [{ label: t('inbox.panel.points'), value: formatNumber(c.points, workspace.locale) }] : []),
              ]
            : [];

    return (
        <div className={cn(SIDE_SECTIONS, 'igr:text-support')}>
            <div>
                <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
                    {/* La misma semilla que la lista y el encabezado del chat: la persona conserva su color. */}
                    <Avatar name={c.name} seed={c.id} size="lg" />
                    <div className="igr:min-w-0 igr:flex-1">
                        <p className="igr:flex igr:items-center igr:gap-0.5 igr:text-body igr:font-semibold">
                            <span className="igr:truncate">{c.name}</span>
                            <RenameContact conversationId={id} name={c.name} className="igr:size-7 igr:shrink-0 igr:text-muted-foreground igr:pointer-coarse:size-10" />
                        </p>
                        <p className="igr:truncate igr:text-muted-foreground">{[c.phone, c.city].filter(Boolean).join(' · ')}</p>
                    </div>
                </div>
                <div className="igr:mt-3 igr:flex igr:flex-wrap igr:gap-1.5 igr:empty:hidden">
                    {c.lifecycle_stage ? <Badge variant="secondary">{t(`stages.${c.lifecycle_stage}`, { defaultValue: c.lifecycle_stage })}</Badge> : null}
                    {rfm ? <Badge variant="outline">{rfm}</Badge> : null}
                    {c.tier && !shown.has('loyalty') ? <Badge>{c.tier}</Badge> : null}
                    {store && Number(c.wallet) > 0 ? (
                        <Badge variant="success" className="igr:tabular-nums">
                            {t('inbox.panel.wallet')}: {money(c.wallet)}
                        </Badge>
                    ) : null}
                    {d.origin.ad ? (
                        <Badge variant="info">
                            <Megaphone className="igr:size-3" aria-hidden />
                            {t('inbox.panel.fromAd')}
                        </Badge>
                    ) : null}
                </div>
                <AdWindowNote line={adWindowLine(d.origin.ad_window)} />
                <Link to={`/w/${workspace.id}/contactos/${c.id}`} className={cn(SIDE_LINK, 'igr:mt-3')}>
                    {t('inbox.panel.profile')}
                    <ArrowUpRight className="igr:size-3.5" aria-hidden />
                </Link>
            </div>
            {/* 0.80.0: la etapa y los tableros juntos, arriba y siempre a la vista. */}
            <ProgressCard conversationId={id} lead={d.lead ?? null} offer={d.lead_offer === true} person={{ id: c.id, name: c.name }} />
            {/* 0.96.0: un pago que avisó el banco y parece ser de esta persona. */}
            {d.bank_payments ? <ChatBankCard conversationId={id} /> : null}
            {conversation.data?.channel === 'web' ? <WebVisitorSection visitor={conversation.data.visitor ?? null} phone={c.phone} /> : null}
            {/* 0.19.0: lo que la persona contó en el chat para guardar en su ficha, y los destacados del perfil. */}
            <ContactSuggestions conversationId={id} />
            <HighlightsCard source={{ kind: 'chat', id }} compact omit={d.lead ? STAGE_ABOVE : undefined} />
            {d.lead ? <LeadSection lead={d.lead} conversationId={id} /> : null}
            {/* Cobros (0.51.0): los enlaces de Mercado Pago o Wompi de la persona y «Cobrar». */}
            {d.charges ? <ChargesCard source={{ kind: 'chat', id }} charges={d.charges} hasChat /> : null}
            {/* Sus cotizaciones (0.92.0): lo que sigue con cada una está en la franja, encima de los mensajes. */}
            <QuotesHistory quotes={d.sales_quotes} target={{ chat: id }} />
            {/* Sus paquetes de sesiones (0.83.0): no sale si el negocio no los usa. */}
            <ContactPackagesCard key={c.id} contact={c} />
            {/* Sus casos (0.91.0), también los que ya se cerraron: solo si ha tenido alguno. */}
            <ContactCases key={`cases:${c.id}`} contact={c.id} />
            {/* 0.32.0, K12: pedir permiso de promociones con dos botones mientras la ventana de 24 h está abierta. Va después de lo que
                sirve para atenderlo ahora (0.84.0). */}
            {conversation.data?.channel === 'whatsapp' ? <OptInAsk source={{ kind: 'conversation', id }} where="inbox" /> : null}
            {d.ai_memory ? <AiMemorySection id={id} memory={d.ai_memory} /> : null}
            <FormAnswers forms={d.form_answers} />
            {/* Compras en el local (0.56.0): con el programa de puntos activo y la opción encendida. */}
            {d.in_store ? <InStorePurchase conversationId={id} info={d.in_store} /> : null}
            {facts.length > 0 ? (
                <SideSection title={t('inbox.panel.revenue')}>
                    <SideFacts items={facts} />
                </SideSection>
            ) : null}
            {store && d.cart ? <CartSection cart={d.cart} /> : null}
            {store && d.orders.length > 0 ? <LastOrders conversationId={id} orders={d.orders} /> : null}
            {store && d.last_product_viewed ? (
                <SideSection title={t('inbox.panel.lastViewed')}>
                    <p>
                        {d.last_product_viewed.name}
                        <span className="igr:text-muted-foreground"> · {formatRelative(d.last_product_viewed.at, workspace.locale)}</span>
                    </p>
                </SideSection>
            ) : null}
            {groups.length > 0 ? (
                <SideSection title={t('inbox.panel.segments')}>
                    <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                        {groups.map((s) => (
                            <Badge key={s} variant="outline">
                                {s}
                            </Badge>
                        ))}
                    </div>
                </SideSection>
            ) : null}
        </div>
    );
}

/** El hueco mientras carga, con la forma de lo que viene: la persona y dos apartados. */
function PanelSkeleton() {
    return (
        <div className={SIDE_SECTIONS} aria-hidden>
            <div className="igr:flex igr:items-center igr:gap-3">
                <Skeleton className="igr:size-11 igr:shrink-0 igr:rounded-full" />
                <div className="igr:flex-1 igr:space-y-2">
                    <Skeleton className="igr:h-3.5 igr:w-32" />
                    <Skeleton className="igr:h-3 igr:w-24" />
                </div>
            </div>
            {[0, 1].map((i) => (
                <div key={i} className="igr:space-y-2.5">
                    <Skeleton className="igr:h-3 igr:w-20" />
                    <Skeleton className="igr:h-3 igr:w-11/12" />
                    <Skeleton className="igr:h-3 igr:w-9/12" />
                </div>
            ))}
        </div>
    );
}

/** «Últimos pedidos»: cada uno con su estado y su valor, en qué va el envío y lo que se puede hacer desde el chat. */
function LastOrders({ conversationId, orders }: { conversationId: string; orders: ContactPanelData['orders'] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useConversationActions(workspace.id, conversationId);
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
    return (
        <SideSection title={t('inbox.panel.lastOrders')}>
            <ul className="igr:divide-y">
                {orders.map((o) => {
                    const confirm = confirmState(o);
                    return (
                        <li key={o.id} className="igr:space-y-2 igr:py-3 igr:first:pt-1 igr:last:pb-0">
                            <OrderLine order={o} />
                            {o.shipment ? <ShipmentRow conversationId={conversationId} shipment={o.shipment} /> : null}
                            {confirm !== 'hidden' || o.can_pay ? (
                                <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                                    {confirm !== 'hidden' ? (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            className="igr:pointer-coarse:h-10"
                                            title={confirm === 'ready' ? undefined : t(`inbox.payment.blocked.${confirm}`)}
                                            onClick={() => setConfirming(o.id)}
                                        >
                                            <BadgeCheck aria-hidden />
                                            {t('inbox.payment.open')}
                                        </Button>
                                    ) : null}
                                    {o.can_pay ? (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            className="igr:pointer-coarse:h-10"
                                            loading={actions.send.isPending && actions.send.variables.order_id === o.id}
                                            disabled={actions.send.isPending}
                                            onClick={() => sendPayLink(o.id)}
                                        >
                                            <CreditCard aria-hidden />
                                            {t('inbox.panel.sendPayLink')}
                                        </Button>
                                    ) : null}
                                </div>
                            ) : null}
                            <OrderActionsRow conversationId={conversationId} order={o} />
                        </li>
                    );
                })}
            </ul>
            <OrderActionsNote orders={orders} />
            {confirming ? <ConfirmPaymentDialog conversationId={conversationId} orderId={confirming} onClose={() => setConfirming(null)} /> : null}
        </SideSection>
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
        <section aria-label={t('inbox.panel.visitor.title')} className="igr:space-y-1.5">
            <p className="igr:flex igr:items-center igr:gap-2 igr:font-semibold igr:text-foreground">
                <ChannelIcon channel="web" />
                <StatusDot tone={online ? 'success' : 'muted'} />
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
                <Button asChild size="sm" variant="outline" className="igr:mt-1 igr:pointer-coarse:h-10">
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

/** La etapa ya la dice «En qué va» (`ProgressCard`): los destacados no la repiten. */
const STAGE_ABOVE: readonly HighlightKey[] = ['lead_stage'];

/**
 * El lead del contacto: la ficha que la IA llena con este chat y su calificación; su etapa va arriba, en «En qué va» (0.80.0).
 * La temperatura solo va aquí si los destacados no la muestran ya (misma consulta en caché, 0.20.0): nada se dice dos veces.
 */
export function LeadSection({ lead, conversationId }: { lead: PanelLead; conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const shown = shownHighlightKeys(useHighlights(workspace.id, { kind: 'chat', id: conversationId }).data);
    const about = [lead.service, lead.owner ? t('inbox.panel.leadOwner', { name: lead.owner.name }) : null].filter((x) => x !== null && x !== '').join(' · ');
    return (
        <>
            <BriefCard
                key={lead.brief_updated_at ?? 'empty'}
                leadId={lead.id}
                brief={lead.brief}
                editable={lead.can_open}
                compact
                intro={
                    <div className="igr:mb-2.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:empty:hidden">
                        {shown.has('temperature') ? null : (
                            <TemperatureTag value={lead.temperature}>
                                {t('leads.drawer.temperature', { temperature: t(`leads.temperature.${lead.temperature}`), score: lead.score })}
                            </TemperatureTag>
                        )}
                        {about !== '' ? <span className="igr:text-muted-foreground">{about}</span> : null}
                        {lead.can_open ? (
                            <Link to={`/w/${workspace.id}/leads?lead=${lead.id}`} className={SIDE_LINK}>
                                {t('inbox.panel.openLead')}
                                <ArrowUpRight className="igr:size-3.5" aria-hidden />
                            </Link>
                        ) : null}
                    </div>
                }
            />
            <QualificationCard qualification={lead.qualification} compact />
        </>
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
        <SideSection
            title={
                <span className="igr:flex igr:items-center igr:gap-1.5">
                    <Brain className="igr:size-3.5 igr:shrink-0 igr:text-ai-icon" aria-hidden />
                    {t('inbox.panel.memory.title')}
                </span>
            }
            action={
                <Button type="button" variant="ghost" size="sm" className={SIDE_ACTION} onClick={() => setConfirm(true)}>
                    {t('inbox.panel.memory.forgetAll')}
                </Button>
            }
        >
            {memory.facts.length > 0 ? (
                <ul className="igr:space-y-0.5">
                    {memory.facts.map((fact, i) => (
                        <li key={`${i}-${fact}`} className="igr:flex igr:items-start igr:gap-2">
                            <span className="igr:mt-2.5 igr:size-1 igr:shrink-0 igr:rounded-full igr:bg-muted-foreground/50" aria-hidden />
                            <span className="igr:min-w-0 igr:flex-1 igr:py-0.5">{fact}</span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                className="igr:-mr-1.5 igr:size-6 igr:shrink-0 igr:text-muted-foreground igr:pointer-coarse:size-10"
                                aria-label={t('inbox.panel.memory.forget', { fact })}
                                title={t('inbox.panel.memory.forgetShort')}
                                disabled={forget.isPending}
                                onClick={() => run(i)}
                            >
                                <X className="igr:size-3.5" aria-hidden />
                            </Button>
                        </li>
                    ))}
                </ul>
            ) : null}
            {memory.pending ? (
                <p className="igr:mt-2 igr:text-muted-foreground">
                    <span className="igr:font-medium igr:text-foreground">{t('inbox.panel.memory.pending')}</span> {memory.pending}
                </p>
            ) : null}
            <p className="igr:mt-2 igr:text-caption igr:text-muted-foreground">{t('inbox.panel.memory.help')}</p>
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
        </SideSection>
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
    const Icon = line.kind === 'free' ? CircleCheck : Clock3;

    return (
        <p className="igr:mt-2.5 igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-muted-foreground" data-testid="ad-window">
            <Icon className={cn('igr:mt-px igr:size-3.5 igr:shrink-0', line.kind === 'free' ? 'igr:text-success-icon' : 'igr:text-warning-icon')} aria-hidden />
            <span>{line.kind === 'free' ? t('inbox.panel.adWindow.free', { at }) : t('inbox.panel.adWindow.reply', { at, hours: line.hours })}</span>
        </p>
    );
}

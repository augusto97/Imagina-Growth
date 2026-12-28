import { ArrowRight, CheckCheck, Globe, Hand, MessageCircle, MessageCircleQuestion } from 'lucide-react';
import { Fragment, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { StatusDot } from '@/components/ui/badge';
import { type Brand, BrandGlyph } from '@/components/ui/brand-mark';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { HeroCard } from '@/components/ui/hero-card';
import { Kbd } from '@/components/ui/kbd';
import { useBusiness } from '@/features/contacts/business';
import { lastMessageSummary } from '@/features/contacts/list/lastMessage';
import { MailGlyph } from '@/features/inbox/ChannelIcon';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber, formatRelative } from '@/lib/format';
import { chatLink } from './api';
import { Figure, useDetailOpener } from './Figure';
import type { Home, HomeConversations, WaitingChat } from './types';

/*
 * «Tus conversaciones hoy» (docs/diseno/enfoque-v3.md §4.1): lo primero del Inicio. Quién espera a una persona (con
 * «Atender»), lo que hizo la IA hoy y, para servicios, los contactos y las citas del día. Sin un canal de conversación,
 * la invitación a conectar WhatsApp para que el agente empiece a atender.
 */

const WAITING_ROWS = 3;

function AgentStatus({ conversations, base, canManage }: { conversations: HomeConversations; base: string; canManage: boolean }) {
    const { t } = useTranslation();
    const { agent } = conversations;
    if (!agent.on) {
        return (
            <span className="igr:inline-flex igr:flex-wrap igr:items-center igr:gap-x-2">
                <span className="igr:inline-flex igr:items-center igr:gap-2">
                    <StatusDot tone="muted" />
                    {t('home.conv.agentOff')}
                </span>
                {canManage ? (
                    <Link to={`${base}/bandeja/agente?seccion=atiende&parte=horario`} className="igr:font-medium igr:text-primary igr:hover:underline">
                        {t('home.conv.agentTurnOn')}
                    </Link>
                ) : null}
            </span>
        );
    }
    if (agent.ai_unavailable) {
        // Prendido pero sin IA (0.26.1): no «atiende al instante»; el motivo y su acción van arriba, en los avisos.
        return (
            <span className="igr:inline-flex igr:items-center igr:gap-2">
                <StatusDot tone="warning" />
                {t('home.conv.agentNoAi')}
            </span>
        );
    }
    return (
        <span className="igr:inline-flex igr:items-center igr:gap-2">
            <StatusDot tone="success" />
            {t('home.conv.agentOn', { context: agent.mode === 'assist' ? 'assist' : agent.when })}
        </span>
    );
}

/** Sin canal de conversación: el primer paso es conectar WhatsApp (en el asistente mientras no termine). */
export function ConnectWhatsAppHero({ base, setupOpen, canManage }: { base: string; setupOpen: boolean; canManage: boolean }) {
    const { t } = useTranslation();
    return (
        <HeroCard
            icon={MessageCircle}
            eyebrow={t('home.connect.eyebrow')}
            title={t('home.connect.title')}
            description={t('home.connect.body')}
            illustration="conversations"
            asideWhenRoom
            actions={
                canManage ? (
                    <Button asChild variant="brand">
                        <Link to={`${base}/${setupOpen ? 'configurar?paso=channels' : 'conexiones?tarjeta=whatsapp'}`}>
                            {t('home.connect.cta')}
                            <ArrowRight aria-hidden />
                        </Link>
                    </Button>
                ) : (
                    <p className="igr:text-support igr:text-muted-foreground">{t('home.connect.askOwner')}</p>
                )
            }
        >
            {/* En columnas solo si la tarjeta tiene ancho: desde 1.024 px ocupa media pantalla (0.96.1). */}
            <div className="igr:@container">
                <ul className="igr:grid igr:gap-1.5 igr:text-support igr:text-foreground igr:@xl:grid-cols-3 igr:@xl:gap-x-4">
                    {(['answers', 'sells', 'hands'] as const).map((k) => (
                        <li key={k} className="igr:flex igr:items-start igr:gap-2">
                            <CheckCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                            <span className="igr:min-w-0">{t(`home.connect.points.${k}`)}</span>
                        </li>
                    ))}
                </ul>
            </div>
        </HeroCard>
    );
}

const BRANDS: Partial<Record<string, Brand>> = { whatsapp: 'whatsapp', messenger: 'messenger', instagram: 'instagram' };

/** El logo del canal sobre el avatar, como en la bandeja; su nombre va escrito en la fila. */
function Face({ chat }: { chat: WaitingChat }) {
    const brand = chat.channel ? BRANDS[chat.channel] : undefined;
    const mark = brand ? (
        <BrandGlyph brand={brand} className="igr:size-3.5" />
    ) : chat.channel === 'web' ? (
        <Globe className="igr:size-3 igr:text-primary" strokeWidth={2.4} aria-hidden />
    ) : chat.channel === 'email' ? (
        <MailGlyph className="igr:size-3.5" />
    ) : null;
    return (
        <span className="igr:relative igr:flex igr:shrink-0">
            <Avatar name={chat.name} />
            {mark ? (
                <span className="igr:absolute igr:-right-1 igr:-bottom-1 igr:flex igr:size-4.5 igr:items-center igr:justify-center igr:rounded-full igr:bg-card igr:ring-2 igr:ring-card">{mark}</span>
            ) : null}
        </span>
    );
}

/** Lo último que escribió, para saber qué quiere antes de abrir el chat (0.84.0). */
function Said({ chat }: { chat: WaitingChat }) {
    const { t } = useTranslation();
    const last = lastMessageSummary(chat.last ? { ...chat.last, at: chat.since, channel: chat.channel } : null);
    const line = last?.text !== undefined ? `«${last.text}»` : last?.media !== undefined ? t(`contacts.lastMessage.media.${last.media}`) : null;
    return line ? <span className="igr:line-clamp-2 igr:text-support igr:break-words igr:text-foreground/80">{line}</span> : null;
}

function Waiting({ conversations, base, canOpen }: { conversations: HomeConversations; base: string; canOpen: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { waiting } = conversations;
    const onOpen = useDetailOpener('waiting');
    if (waiting.count === 0) {
        return (
            <div className="igr:flex igr:flex-1 igr:items-center igr:gap-3.5 igr:border-t igr:px-4 igr:py-5 igr:sm:px-5">
                <span className="igr:flex igr:size-9 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-success-soft igr:text-success-icon">
                    <CheckCheck className="igr:size-4" aria-hidden />
                </span>
                <div>
                    <p className="igr:text-body igr:font-medium igr:text-foreground">{t('home.conv.nobodyWaiting')}</p>
                    <p className="igr:text-support igr:text-muted-foreground">{conversations.agent.on ? t('home.conv.nobodyWaitingAi') : t('home.conv.nobodyWaitingTeam')}</p>
                </div>
            </div>
        );
    }
    const rows = waiting.top.slice(0, WAITING_ROWS);
    // Si a todos los pasó la IA, se dice una vez en el título y no en cada fila (v5).
    const allFromAi = rows.length > 1 && rows.length === waiting.count && rows.every((c) => c.handoff);
    // Lo que la IA le pregunta al equipo (0.87.0) se contesta en una línea: se dice en el título y, si no son todos, en cada fila.
    const questions = waiting.questions ?? 0;
    const allAsk = questions === waiting.count;
    return (
        <div className="igr:flex igr:flex-1 igr:flex-col igr:border-t">
            {/* En el celular la franja de arriba ya dice cuántos esperan (R5): aquí quedan los nombres con «Atender». */}
            <p className="igr:flex igr:items-center igr:gap-2 igr:px-4 igr:pt-4 igr:pb-3 igr:text-support igr:text-foreground igr:sm:px-5 igr:max-lg:hidden">
                <span aria-hidden className="igr:size-2 igr:shrink-0 igr:rounded-full igr:bg-attention" />
                <span className="igr:font-semibold">
                    <Figure metric="waiting" period="month" label={t('home.detail.open.waiting')}>
                        {formatNumber(waiting.count, workspace.locale)}
                    </Figure>
                </span>
                <span className="igr:font-medium">{t('home.conv.waiting', { count: waiting.count })}</span>
                {allFromAi ? <span className="igr:text-muted-foreground">· {t('home.conv.handoffAll')}</span> : null}
                {questions > 0 ? <span className="igr:text-muted-foreground">{`· ${allAsk ? t('home.conv.asksAll') : t('home.conv.asksSome', { n: formatNumber(questions, workspace.locale) })}`}</span> : null}
            </p>
            {/* Sin permiso para ver los contactos no hay nombres: solo desde cuándo espera quien más lleva (0.84.0). */}
            {rows.length === 0 && waiting.oldest_since ? (
                <p className="igr:px-4 igr:pt-4 igr:pb-4 igr:text-support igr:text-muted-foreground igr:sm:px-5 igr:lg:pt-0">{t('home.conv.oldest', { when: formatRelative(waiting.oldest_since, workspace.locale) })}</p>
            ) : null}
            <ul className={cn(CARD_ROWS, 'igr:flex igr:flex-1 igr:flex-col igr:empty:hidden igr:max-lg:border-t-0')}>
                {rows.map((chat) => {
                    const meta: { key: string; node: ReactNode }[] = [];
                    if (chat.channel) meta.push({ key: 'channel', node: t(`home.channels.${chat.channel}`, { defaultValue: chat.channel }) });
                    if (chat.since) meta.push({ key: 'since', node: t('home.conv.since', { when: formatRelative(chat.since, workspace.locale) }) });
                    return (
                        // Con la lista llena, las filas reparten el alto que sobra al lado de la tarjeta del dinero.
                        <li key={chat.id} className={cn(CARD_ROW, rows.length === WAITING_ROWS && 'igr:lg:flex-1')}>
                            <Face chat={chat} />
                            <span className="igr:min-w-0 igr:flex-1">
                                <span className="igr:block igr:truncate igr:text-body igr:font-medium igr:text-foreground">{chat.name}</span>
                                <Said chat={chat} />
                                <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:text-caption igr:text-muted-foreground">
                                    <span>
                                        {meta.map((m, i) => (
                                            <Fragment key={m.key}>
                                                {i > 0 ? ' · ' : null}
                                                {m.node}
                                            </Fragment>
                                        ))}
                                    </span>
                                    {chat.asks && !allAsk ? (
                                        <span className="igr:inline-flex igr:items-center igr:gap-1">
                                            <MessageCircleQuestion className="igr:size-3 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                                            <span>{t('home.conv.asks')}</span>
                                        </span>
                                    ) : null}
                                    {chat.handoff && !allFromAi ? (
                                        <span className="igr:inline-flex igr:items-center igr:gap-1">
                                            <Hand className="igr:size-3 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                                            <span>{t('home.conv.handoff')}</span>
                                        </span>
                                    ) : null}
                                </span>
                            </span>
                            {canOpen ? (
                                <Button asChild size="sm" variant="outline" className="igr:shrink-0">
                                    <Link to={`${base}/${chatLink(chat)}`}>
                                        {t(chat.asks ? 'home.conv.answer' : 'home.conv.attend')}
                                        <span className="igr:sr-only">: {chat.name}</span>
                                    </Link>
                                </Button>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            {waiting.count > WAITING_ROWS && onOpen ? (
                <div className="igr:mt-auto igr:border-t igr:px-2 igr:py-1.5 igr:sm:px-3">
                    <Button variant="ghost" size="sm" onClick={() => onOpen('waiting', 'month')}>
                        {t('home.conv.moreWaiting', { count: waiting.count - WAITING_ROWS })}
                        <ArrowRight aria-hidden />
                    </Button>
                </div>
            ) : null}
        </div>
    );
}

/** Una cifra del día: grande y con su explicación debajo, separada de las demás por una línea de pelo. */
function Stat({ children, label }: { children: ReactNode; label: string }) {
    return (
        <div className="igr:min-w-0 igr:bg-card igr:px-4 igr:py-3.5 igr:sm:px-5">
            <div className="igr:text-figure igr:font-semibold igr:tracking-[-0.02em] igr:text-foreground">{children}</div>
            <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{label}</p>
        </div>
    );
}

/**
 * Lo de hoy: lo que atendió y resolvió la IA y, en servicios, los contactos y las citas del día. Solo las cifras que no
 * son cero; si todas lo son, una frase (nada de ceros sueltos, R5), salvo que alguien espere: ahí manda quién espera (0.84.0).
 */
function Today({ conversations: conv, base }: { conversations: HomeConversations; base: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { byChat } = useBusiness();
    const num = (n: number) => formatNumber(n, workspace.locale);
    const stats = [
        conv.today.attended > 0 ? (
            <Stat key="attended" label={t('home.conv.attendedToday', { count: conv.today.attended })}>
                <Figure metric="attended" period="today" label={t('home.detail.open.attended_today')}>
                    {num(conv.today.attended)}
                </Figure>
            </Stat>
        ) : null,
        conv.today.resolved_alone > 0 ? (
            <Stat key="resolved" label={t('home.conv.resolvedToday', { count: conv.today.resolved_alone })}>
                <Figure metric="resolved_alone" period="today" label={t('home.detail.open.resolved_today')}>
                    {num(conv.today.resolved_alone)}
                </Figure>
            </Stat>
        ) : null,
        conv.services && conv.services.leads_today > 0 ? (
            <Stat key="leads" label={t('home.conv.leadsToday', { count: conv.services.leads_today })}>
                <Link to={`${base}/leads`} className="igr:tabular-nums igr:hover:underline">
                    {num(conv.services.leads_today)}
                </Link>
            </Stat>
        ) : null,
        conv.services && conv.services.appointments_today > 0 ? (
            <Stat key="appointments" label={t('home.conv.appointmentsToday', { count: conv.services.appointments_today })}>
                <Link to={`${base}/agenda`} className="igr:tabular-nums igr:hover:underline">
                    {num(conv.services.appointments_today)}
                </Link>
            </Stat>
        ) : null,
    ].filter((x) => x !== null);
    if (stats.length === 0) {
        return conv.waiting.count > 0 ? null : <p className="igr:border-t igr:px-4 igr:py-3.5 igr:text-support igr:text-muted-foreground igr:sm:px-5">{t(byChat ? 'home.conv.quietTodayByChat' : conv.services ? 'home.conv.quietTodayServices' : 'home.conv.quietToday')}</p>;
    }
    return (
        <div className={cn('igr:grid igr:gap-px igr:border-t igr:bg-border', stats.length === 1 ? '' : stats.length === 3 ? 'igr:grid-cols-3' : stats.length === 4 ? 'igr:grid-cols-2 igr:sm:grid-cols-4' : 'igr:grid-cols-2')}>
            {stats}
        </div>
    );
}

export function ConversationsHero({ home, base }: { home: Home & { conversations: HomeConversations }; base: string }) {
    const { t } = useTranslation();
    const conv = home.conversations;
    return (
        <Card className="igr:flex igr:h-full igr:flex-col igr:overflow-hidden">
            <CardHeading
                title={t('home.conv.title')}
                description={<AgentStatus conversations={conv} base={base} canManage={home.can.manage_agent} />}
                action={
                    home.can.open_chats ? (
                        <Button asChild variant="outline" size="sm">
                            <Link to={`${base}/bandeja`} aria-keyshortcuts="g b">
                                {t('home.conv.openInbox')}
                                <span aria-hidden className="igr:ml-1 igr:hidden igr:items-center igr:gap-0.5 igr:pointer-fine:inline-flex">
                                    <Kbd>G</Kbd>
                                    <Kbd>B</Kbd>
                                </span>
                            </Link>
                        </Button>
                    ) : null
                }
            />
            <Today conversations={conv} base={base} />
            <Waiting conversations={conv} base={base} canOpen={home.can.open_chats} />
        </Card>
    );
}

import { ArrowRight, Bot, CalendarCheck, CheckCheck, Hand, MessageCircle, MessagesSquare, UserPlus } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge, StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { HeroCard } from '@/components/ui/hero-card';
import { IconTile } from '@/components/ui/icon-tile';
import { Kbd } from '@/components/ui/kbd';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber, formatRelative } from '@/lib/format';
import { chatLink } from './api';
import { Figure, useDetailOpener } from './Figure';
import type { Home, HomeConversations } from './types';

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
            <span className="igr:inline-flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-caption igr:text-muted-foreground">
                <span className="igr:inline-flex igr:items-center igr:gap-1.5">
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
        // Prendido pero sin IA (0.26.1): no «atiende al instante»; el motivo y su acción van en «Lo que frena tus ventas».
        return (
            <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                <StatusDot tone="warning" />
                {t('home.conv.agentNoAi')}
            </span>
        );
    }
    return (
        <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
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
            <ul className="igr:grid igr:gap-1.5 igr:text-support igr:text-foreground igr:sm:grid-cols-3">
                {(['answers', 'sells', 'hands'] as const).map((k) => (
                    <li key={k} className="igr:flex igr:items-start igr:gap-2">
                        <CheckCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success" aria-hidden />
                        {t(`home.connect.points.${k}`)}
                    </li>
                ))}
            </ul>
        </HeroCard>
    );
}

function Waiting({ conversations, base, canOpen }: { conversations: HomeConversations; base: string; canOpen: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { waiting } = conversations;
    const onOpen = useDetailOpener('waiting');
    if (waiting.count === 0) {
        return (
            <div className="igr:flex igr:items-center igr:gap-3 igr:rounded-xl igr:border igr:border-dashed igr:px-4 igr:py-3.5">
                <span className="igr:flex igr:size-8 igr:items-center igr:justify-center igr:rounded-full igr:bg-success/12 igr:text-success">
                    <CheckCheck className="igr:size-4" aria-hidden />
                </span>
                <div>
                    <p className="igr:text-support igr:font-medium igr:text-foreground">{t('home.conv.nobodyWaiting')}</p>
                    <p className="igr:text-caption igr:text-muted-foreground">{conversations.agent.on ? t('home.conv.nobodyWaitingAi') : t('home.conv.nobodyWaitingTeam')}</p>
                </div>
            </div>
        );
    }
    return (
        <div>
            {/* En el celular la franja de arriba ya dice cuántos esperan (R5): aquí quedan los nombres con «Atender». */}
            <p className="igr:mb-2 igr:flex igr:items-baseline igr:gap-2 igr:text-support igr:text-foreground igr:max-lg:hidden">
                <Figure metric="waiting" period="month" label={t('home.detail.open.waiting')} className="igr:text-section igr:font-semibold">
                    {formatNumber(waiting.count, workspace.locale)}
                </Figure>
                <span className="igr:font-medium">{t('home.conv.waiting', { count: waiting.count })}</span>
            </p>
            <ul className="igr:divide-y igr:divide-border/70 igr:rounded-xl igr:bg-muted/45">
                {waiting.top.slice(0, WAITING_ROWS).map((chat) => (
                    <li key={chat.id} className="igr:flex igr:items-center igr:gap-3 igr:px-3.5 igr:py-2.5">
                        <span className="igr:min-w-0 igr:flex-1">
                            <span className="igr:flex igr:items-center igr:gap-2">
                                <span className="igr:truncate igr:text-support igr:font-medium igr:text-foreground">{chat.name}</span>
                                {chat.handoff ? (
                                    <Badge variant="warning" className="igr:shrink-0">
                                        <Hand className="igr:size-3" aria-hidden />
                                        {t('home.conv.handoff')}
                                    </Badge>
                                ) : null}
                            </span>
                            <span className="igr:block igr:text-caption igr:text-muted-foreground">
                                {chat.channel ? t(`home.channels.${chat.channel}`, { defaultValue: chat.channel }) : null}
                                {chat.channel && chat.since ? ' · ' : null}
                                {chat.since ? t('home.conv.since', { when: formatRelative(chat.since, workspace.locale) }) : null}
                            </span>
                        </span>
                        {canOpen ? (
                            <Button asChild size="sm" variant={chat.handoff ? 'soft' : 'outline'} className="igr:shrink-0">
                                <Link to={`${base}/${chatLink(chat)}`}>
                                    {t('home.conv.attend')}
                                    <span className="igr:sr-only">: {chat.name}</span>
                                </Link>
                            </Button>
                        ) : null}
                    </li>
                ))}
            </ul>
            {waiting.count > WAITING_ROWS && onOpen ? (
                <button type="button" onClick={() => onOpen('waiting', 'month')} className="igr:mt-2 igr:text-caption igr:font-medium igr:text-primary igr:hover:underline">
                    {t('home.conv.moreWaiting', { count: waiting.count - WAITING_ROWS })}
                </button>
            ) : null}
        </div>
    );
}

function Stat({ icon: Icon, tone, children, label }: { icon: typeof Bot; tone: 'violet' | 'emerald' | 'sky' | 'rose'; children: React.ReactNode; label: string }) {
    return (
        <div className="igr:flex igr:items-center igr:gap-3 igr:rounded-xl igr:bg-muted/50 igr:px-3.5 igr:py-3">
            <IconTile icon={Icon} tone={tone} size="sm" />
            <div className="igr:min-w-0">
                <div className="igr:text-figure igr:leading-8 igr:font-semibold igr:text-foreground">{children}</div>
                <p className="igr:text-caption igr:text-muted-foreground">{label}</p>
            </div>
        </div>
    );
}

/**
 * Lo de hoy: lo que atendió y resolvió la IA y, en servicios, los contactos y las citas del día. Solo las cifras que no
 * son cero; si todas lo son, una frase (nada de ceros sueltos, R5).
 */
function Today({ conversations: conv, base }: { conversations: HomeConversations; base: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const num = (n: number) => formatNumber(n, workspace.locale);
    const stats = [
        conv.today.attended > 0 ? (
            <Stat key="attended" icon={Bot} tone="violet" label={t('home.conv.attendedToday', { count: conv.today.attended })}>
                <Figure metric="attended" period="today" label={t('home.detail.open.attended_today')}>
                    {num(conv.today.attended)}
                </Figure>
            </Stat>
        ) : null,
        conv.today.resolved_alone > 0 ? (
            <Stat key="resolved" icon={CheckCheck} tone="emerald" label={t('home.conv.resolvedToday', { count: conv.today.resolved_alone })}>
                <Figure metric="resolved_alone" period="today" label={t('home.detail.open.resolved_today')}>
                    {num(conv.today.resolved_alone)}
                </Figure>
            </Stat>
        ) : null,
        conv.services && conv.services.leads_today > 0 ? (
            <Stat key="leads" icon={UserPlus} tone="sky" label={t('home.conv.leadsToday', { count: conv.services.leads_today })}>
                <Link to={`${base}/leads`} className="igr:tabular-nums igr:hover:underline">
                    {num(conv.services.leads_today)}
                </Link>
            </Stat>
        ) : null,
        conv.services && conv.services.appointments_today > 0 ? (
            <Stat key="appointments" icon={CalendarCheck} tone="rose" label={t('home.conv.appointmentsToday', { count: conv.services.appointments_today })}>
                <Link to={`${base}/agenda`} className="igr:tabular-nums igr:hover:underline">
                    {num(conv.services.appointments_today)}
                </Link>
            </Stat>
        ) : null,
    ].filter((x) => x !== null);
    if (stats.length === 0) {
        return (
            <p className="igr:self-start igr:rounded-xl igr:bg-muted/50 igr:px-3.5 igr:py-3 igr:text-support igr:text-muted-foreground">
                {t(conv.services ? 'home.conv.quietTodayServices' : 'home.conv.quietToday')}
            </p>
        );
    }
    return <div className={cn('igr:grid igr:content-start igr:gap-3', stats.length > 2 ? 'igr:grid-cols-2' : 'igr:grid-cols-2 igr:xl:grid-cols-1')}>{stats}</div>;
}

export function ConversationsHero({ home, base }: { home: Home & { conversations: HomeConversations }; base: string }) {
    const { t } = useTranslation();
    const conv = home.conversations;
    return (
        <Card className="igr:overflow-hidden igr:p-0">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3 igr:border-b igr:bg-muted/30 igr:px-5 igr:py-3.5">
                <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
                    <IconTile icon={MessagesSquare} tone="emerald" size="sm" />
                    <div className="igr:min-w-0">
                        <h2 className="igr:text-body igr:font-semibold igr:text-foreground">{t('home.conv.title')}</h2>
                        <AgentStatus conversations={conv} base={base} canManage={home.can.manage_agent} />
                    </div>
                </div>
                {home.can.open_chats ? (
                    <Button asChild variant="outline" size="sm" className="igr:shrink-0">
                        <Link to={`${base}/bandeja`} aria-keyshortcuts="g b">
                            {t('home.conv.openInbox')}
                            <span aria-hidden className="igr:ml-1 igr:hidden igr:items-center igr:gap-0.5 igr:pointer-fine:inline-flex">
                                <Kbd>G</Kbd>
                                <Kbd>B</Kbd>
                            </span>
                        </Link>
                    </Button>
                ) : null}
            </div>
            <div className="igr:grid igr:gap-5 igr:p-5 igr:xl:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)]">
                <Waiting conversations={conv} base={base} canOpen={home.can.open_chats} />
                <Today conversations={conv} base={base} />
            </div>
        </Card>
    );
}

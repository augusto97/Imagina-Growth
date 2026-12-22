import { ArrowRight, Sparkles } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, Navigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { landingPath, navContext } from '@/components/layout/nav';
import { ErrorState } from '@/components/ui/misc';
import { PageHeader } from '@/components/ui/page-header';
import { Delayed, Skeleton } from '@/components/ui/skeleton';
import { StatCardSkeleton } from '@/components/ui/stat-card';
import { preloadAssistant } from '@/features/assistant/AssistantHost';
import { useAssistant } from '@/features/assistant/model';
import { useConnectionAlerts } from '@/features/connections/api';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { AgentNeedsCard, AwayCard, FirstWeekCard, HomeAlerts, NightCard } from './AgentCards';
import { awayHasNews, conversationsMode, firstWeekOpen, nightHasNews, useHome, visibleToday } from './api';
import { BusinessKpis } from './BusinessKpis';
import { ConversationSales } from './ConversationSales';
import { ConnectWhatsAppHero, ConversationsHero } from './ConversationsHero';
import { DetailSheet } from './DetailSheet';
import { DetailOpenerProvider } from './Figure';
import { ForToday } from './ForToday';
import { greetingKey, hourIn, monthName } from './greeting';
import { HealthNotices } from './HealthNotices';
import { HomeStrategies } from './HomeStrategies';
import { MobileStrip } from './MobileStrip';
import { MoneyHero } from './MoneyHero';
import { SetupCard } from './SetupCard';
import type { DetailMetric, DetailPeriod, Home, HomeConversations } from './types';

/*
 * El Inicio, el tablero del dueño (docs/diseno/rediseno-v2.md §5), con una sola llamada (`GET home`): saludo, la
 * tarjeta de progreso mientras la configuración no termine, el dinero que generó la plataforma este mes (o lo que puede
 * recuperar), «Para hoy», tus estrategias, tu negocio (los KPI que aplican a tienda o servicios) y los avisos de salud.
 * La primera vez que una persona entra a un espacio de trabajo la lleva a la bienvenida.
 *
 * Desde la 0.15.0 «Enfoque» (docs/diseno/enfoque-v3.md §4) va primero lo que frena ventas, «Mientras no estabas» y tus
 * conversaciones (o conectar WhatsApp); después «Tu agente necesita», «Tu dinero del mes» (0.29.0, R2: el dinero
 * generado en sus partes, con los chats primero), «Tus chats este mes», «Para hoy» y tus estrategias. Cada cifra abre
 * sus chats o sus ventas en una hoja lateral. En el celular (0.29.0, R5), con las conversaciones en marcha, la primera
 * pantalla es una franja (`MobileStrip`: lo vendido por los chats, cuántos esperan y «Atender») en lugar del saludo, y
 * los que esperan se dicen una sola vez: ni «Para hoy» ni «Mientras no estabas» los repiten.
 */

/** El Inicio mientras llegan sus datos: cada bloque en su lugar y con su alto, para que nada salte. */
function HomeSkeleton() {
    return (
        <Delayed className="igr:min-h-96">
            <div aria-busy>
                <Skeleton className="igr:h-8 igr:w-64" />
                <Skeleton className="igr:mt-2 igr:mb-6 igr:h-5 igr:w-80 igr:max-w-full" />
                <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1.55fr)_minmax(0,1fr)]">
                    <Skeleton className="igr:h-72 igr:rounded-2xl" />
                    <Skeleton className="igr:h-72 igr:rounded-xl igr:lg:row-span-2" />
                    <Skeleton className="igr:h-56 igr:rounded-xl" />
                </div>
                <Skeleton className="igr:mt-8 igr:h-6 igr:w-40" />
                <div className="igr:mt-3 igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:lg:grid-cols-4">
                    {Array.from({ length: 4 }, (_, i) => (
                        <StatCardSkeleton key={i} />
                    ))}
                </div>
            </div>
        </Delayed>
    );
}

/**
 * Los bloques en dos columnas en el escritorio y, en el celular, en el orden de enfoque v3 §4 (las columnas pasan a
 * `display: contents` y cada bloque lleva su `order`).
 */
function Blocks({ data, base }: { data: Home; base: string }) {
    const mode = conversationsMode(data.conversations);
    const conv = data.conversations;
    const live = mode === 'live' && conv !== null;
    const needs = data.agent_needs !== null && data.can.manage_agent ? <AgentNeedsCard needs={data.agent_needs} base={base} /> : null;
    const week = firstWeekOpen(data.first_week) && data.can.manage_agent ? <FirstWeekCard week={data.first_week} base={base} /> : null;
    return (
        <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1.55fr)_minmax(0,1fr)]">
            <div className="igr:flex igr:min-w-0 igr:flex-col igr:gap-4 igr:max-lg:contents">
                {mode === 'connect' ? (
                    <div className="igr:max-lg:order-1">
                        <ConnectWhatsAppHero base={base} setupOpen={data.setup.visible} canManage={data.can.manage_agent} />
                    </div>
                ) : null}
                {live ? (
                    <div className="igr:max-lg:order-1">
                        <ConversationsHero home={data as Home & { conversations: HomeConversations }} base={base} />
                    </div>
                ) : null}
                <div className="igr:max-lg:order-3">
                    <MoneyHero home={data} base={base} />
                </div>
                {live ? (
                    <div className="igr:max-lg:order-4">
                        <ConversationSales conversations={conv} currency={data.workspace.currency} services={data.business_type === 'services'} />
                    </div>
                ) : null}
                <div className="igr:max-lg:order-6">
                    <HomeStrategies home={data} base={base} />
                </div>
            </div>
            <div className="igr:flex igr:min-w-0 igr:flex-col igr:gap-4 igr:max-lg:contents">
                {needs ? <div className="igr:max-lg:order-2">{needs}</div> : null}
                {week ? <div className="igr:max-lg:order-2">{week}</div> : null}
                <div className="igr:max-lg:order-5">
                    <ForToday home={{ setup: data.setup, today: visibleToday(data.today, live, data.alerts) }} base={base} />
                </div>
            </div>
        </div>
    );
}

/**
 * Quien no puede ver el Inicio (un Agente, «Solo chats») no lo tiene en el menú: `/w/{ws}` lo lleva a su primera
 * sección en lugar de mostrar «sin permiso» (0.68.0; se vio al entrar como un Agente desde la plataforma).
 */
export function HomePage() {
    const { workspace } = useWorkspace();
    const base = `/w/${workspace.id}`;
    const target = landingPath(base, navContext(workspace));
    if (target !== base) {
        return <Navigate to={target} replace />;
    }
    return <HomeContent />;
}

function HomeContent() {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const canAsk = useCan('useAi');
    const askAi = useAssistant((st) => st.ask);
    const home = useHome(workspace.id);
    const [detail, setDetail] = useState<{ metric: DetailMetric; period: DetailPeriod } | null>(null);
    const canChats = home.data?.can.open_chats ?? false;
    const opener = useMemo(() => ({ open: (metric: DetailMetric, period: DetailPeriod) => setDetail({ metric, period }), canChats }), [canChats]);
    // Los avisos de conexiones salen abajo, con los de salud; se piden a la vez que el Inicio.
    const alerts = useConnectionAlerts(workspace.id);
    const base = `/w/${workspace.id}`;

    if (home.isError) {
        return <ErrorState error={home.error} onRetry={() => void home.refetch()} />;
    }
    if (!home.data) {
        return <HomeSkeleton />;
    }
    const data = home.data;
    // La primera vez de cada persona en este espacio de trabajo: la bienvenida (una sola pantalla) y después el Inicio.
    if (!data.setup.welcome_seen) {
        return <Navigate to={`${base}/bienvenida`} replace />;
    }

    const name = data.greeting.name ?? me.user.name.split(' ')[0] ?? '';
    const greeting = t(`home.greeting.${greetingKey(hourIn(data.workspace.timezone))}`, { name });
    // La clave de IA caída va una sola vez: arriba, si frena al agente, o aquí.
    const hideAi = data.alerts.some((alert) => alert.key === 'ai_own_error');
    const showHealth = data.health.length > 0 || (alerts.data?.data ?? []).some((alert) => !(hideAi && alert.kind === 'ai'));
    // Con las conversaciones en marcha, en el celular la franja reemplaza al saludo y sus dos botones (R5).
    const conv = conversationsMode(data.conversations) === 'live' ? data.conversations : null;

    return (
        <>
            {conv ? (
                <DetailOpenerProvider value={opener}>
                    <MobileStrip conversations={conv} currency={data.workspace.currency} base={base} canOpen={data.can.open_chats} title={greeting} />
                </DetailOpenerProvider>
            ) : null}
            <PageHeader
                className={conv ? 'igr:max-lg:hidden' : undefined}
                title={greeting}
                description={t('home.subtitle', { workspace: data.workspace.name, month: monthName(data.period.from, workspace.locale, true) })}
                actions={
                    <>
                        {canAsk ? (
                            <Button variant="outline" size="sm" onClick={() => askAi()} onMouseEnter={preloadAssistant} onFocus={preloadAssistant}>
                                <Sparkles aria-hidden />
                                {t('nav.askAi')}
                            </Button>
                        ) : null}
                        <Button asChild variant="outline" size="sm">
                            <Link to={`${base}/resultados`}>
                                {t('home.openResults')}
                                <ArrowRight aria-hidden />
                            </Link>
                        </Button>
                    </>
                }
            />

            <HomeAlerts alerts={data.alerts} base={base} />

            <SetupCard setup={data.setup} base={base} />

            <DetailOpenerProvider value={opener}>
                {nightHasNews(data.night) || awayHasNews(data.away, conv === null, data.night) ? (
                    <div className="igr:mb-4 igr:flex igr:flex-col igr:gap-3">
                        {nightHasNews(data.night) ? <NightCard night={data.night} currency={data.workspace.currency} /> : null}
                        {awayHasNews(data.away, conv === null, data.night) ? <AwayCard away={data.away} currency={data.workspace.currency} withWaiting={conv === null} /> : null}
                    </div>
                ) : null}
                <Blocks data={data} base={base} />
                <div className="igr:mt-8">
                    <BusinessKpis home={data} base={base} />
                </div>
            </DetailOpenerProvider>

            {showHealth ? (
                <section aria-label={t('home.health.title')} className="igr:mt-8">
                    <HealthNotices health={data.health} base={base} hideAi={hideAi} />
                </section>
            ) : null}

            <DetailSheet ws={workspace.id} base={base} metric={detail?.metric ?? null} period={detail?.period ?? 'month'} can={data.can} onClose={() => setDetail(null)} />
        </>
    );
}

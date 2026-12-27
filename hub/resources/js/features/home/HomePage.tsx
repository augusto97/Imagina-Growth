import { ArrowRight, Sparkles } from 'lucide-react';
import { useMemo, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { landingPath, navContext } from '@/components/layout/nav';
import { ErrorState } from '@/components/ui/misc';
import { PageHeader } from '@/components/ui/page-header';
import { Delayed, Skeleton } from '@/components/ui/skeleton';
import { StatCardSkeleton } from '@/components/ui/stat-card';
import { preloadAssistant } from '@/features/assistant/AssistantHost';
import { useAssistant } from '@/features/assistant/model';
import { useConnectionAlerts } from '@/features/connections/api';
import { useBusiness } from '@/features/contacts/business';
import { useNoticeCenter } from '@/features/notices/model';
import { PhoneStrip } from '@/features/phone/PhoneStrip';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { FirstWeekCard, RecapCard } from './AgentCards';
import { awayHasNews, conversationsMode, firstWeekOpen, nightHasNews, useHome } from './api';
import { BusinessKpis } from './BusinessKpis';
import { ConversationSales } from './ConversationSales';
import { ConnectWhatsAppHero, ConversationsHero } from './ConversationsHero';
import { DetailSheet } from './DetailSheet';
import { DetailOpenerProvider } from './Figure';
import { ForToday } from './ForToday';
import { greetingKey, hourIn, monthName } from './greeting';
import { HomeStrategies } from './HomeStrategies';
import { MobileStrip } from './MobileStrip';
import { MoneyHero } from './MoneyHero';
import { noticesFor } from './noticeRules';
import { HomeNotices } from './Notices';
import { SetupCard } from './SetupCard';
import type { DetailMetric, DetailPeriod, Home, HomeConversations } from './types';

/*
 * El Inicio, el tablero del dueño (docs/diseno/rediseno-v2.md §5), con una sola llamada (`GET home`): saludo, la
 * tarjeta de progreso mientras la configuración no termine, el dinero que generó la plataforma este mes (o lo que puede
 * recuperar), «Para hoy», tus estrategias, tu negocio (los KPI que aplican a tienda o servicios) y los avisos de salud.
 * La primera vez que una persona entra a un espacio de trabajo la lleva a la bienvenida.
 *
 * Desde la 0.15.0 «Enfoque» (docs/diseno/enfoque-v3.md §4) va primero lo que frena ventas, «Mientras no estabas» y tus
 * conversaciones (o conectar WhatsApp); después «Tu agente necesita», «Generado este mes» (0.29.0, R2: el dinero
 * generado en sus partes, con los chats primero), «Tus chats este mes», «Para hoy» y tus estrategias. Cada cifra abre
 * sus chats o sus ventas en una hoja lateral. En el celular (0.29.0, R5), con las conversaciones en marcha, la primera
 * pantalla es una franja (`MobileStrip`: lo vendido por los chats, cuántos esperan y «Atender») en lugar del saludo, y
 * los que esperan se dicen una sola vez: ni «Para hoy» ni «Mientras no estabas» los repiten.
 *
 * Desde la 0.84.0 (auditoría 84, R26 y M1): arriba y en una sola tarjeta, lo que frena el negocio (también un sitio que dejó
 * de mandar datos o un canal que se cayó); después quién espera y «Para hoy», que en el celular quedaba a tres pantallas; el dinero; los chats
 * juntos («Mientras dormías», «Mientras no estabas» y el mes) y lo demás.
 *
 * Desde la 0.89.0 (docs/diseno/se-mantiene-solo.md §2) «Para hoy» es la única lista de lo que hay por hacer: tres puntos como mucho, con el
 * arreglo listo. «Tu agente necesita» y «Te conviene prender» dejaron de ser tarjetas y son puntos suyos. En el escritorio va arriba, a todo
 * el ancho: antes quedaba debajo de los chats y del dinero, y había que bajar para verla.
 */

/** El Inicio mientras llegan sus datos: cada bloque en su lugar y con su alto, para que nada salte. */
function HomeSkeleton() {
    return (
        <Delayed className="igr:min-h-96">
            <div aria-busy>
                <Skeleton className="igr:h-8 igr:w-64" />
                <Skeleton className="igr:mt-2 igr:mb-6 igr:h-5 igr:w-80 igr:max-w-full" />
                <Skeleton className="igr:mb-4 igr:h-64 igr:rounded-xl" />
                <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)]">
                    <Skeleton className="igr:h-96 igr:rounded-xl" />
                    <Skeleton className="igr:h-96 igr:rounded-xl" />
                    <Skeleton className="igr:h-64 igr:rounded-xl" />
                    <Skeleton className="igr:h-64 igr:rounded-xl" />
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

const COLUMNS = 'igr:grid igr:gap-4 igr:max-lg:contents igr:lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)]';

/**
 * Los bloques: arriba, a todo el ancho, «Para hoy» (0.89.0); después, a la misma altura, quién espera y cuánto dinero generó la plataforma (la
 * única tarjeta oscura de la pantalla, v5); debajo, dos columnas con lo del mes, la primera semana del agente y las estrategias. En el celular van
 * en el orden de enfoque v3 §4.2: las filas y las columnas pasan a `display: contents` y cada bloque lleva su `order` (1 quién
 * espera, 2 «Para hoy», 3 el dinero, 4 y 5 los chats, 6 la primera semana del agente, 7 las estrategias).
 */
function Blocks({ data, base, recap }: { data: Home; base: string; recap: ReactNode }) {
    const { byChat } = useBusiness();
    const mode = conversationsMode(data.conversations);
    const conv = data.conversations;
    const live = mode === 'live' && conv !== null;
    const week = firstWeekOpen(data.first_week) && data.can.manage_agent ? <FirstWeekCard week={data.first_week} base={base} /> : null;
    const first =
        mode === 'connect' ? (
            <ConnectWhatsAppHero base={base} setupOpen={data.setup.visible} canManage={data.can.manage_agent} />
        ) : live ? (
            <ConversationsHero home={data as Home & { conversations: HomeConversations }} base={base} />
        ) : null;
    const strategies = (
        <div className="igr:max-lg:order-7">
            <HomeStrategies home={data} base={base} />
        </div>
    );
    return (
        <div className="igr:flex igr:flex-col igr:gap-4">
            {recap ? <div className="igr:max-lg:order-4">{recap}</div> : null}
            <div className="igr:empty:hidden igr:max-lg:order-2">
                <ForToday home={{ setup: data.setup, today: data.today }} base={base} />
            </div>
            <div className={first ? COLUMNS : 'igr:max-lg:contents'}>
                {first ? <div className="igr:min-w-0 igr:max-lg:order-1">{first}</div> : null}
                <div className="igr:min-w-0 igr:max-lg:order-3">
                    <MoneyHero home={data} base={base} />
                </div>
            </div>
            <div className={live || week ? cn(COLUMNS, 'igr:items-start') : 'igr:max-lg:contents'}>
                <div className="igr:min-w-0 igr:max-lg:contents">
                    {live ? (
                        <div className="igr:max-lg:order-5">
                            <ConversationSales conversations={conv} currency={data.workspace.currency} services={data.business_type === 'services' && !byChat} />
                        </div>
                    ) : (
                        strategies
                    )}
                </div>
                {live || week ? (
                    <div className="igr:flex igr:min-w-0 igr:flex-col igr:gap-4 igr:max-lg:contents">
                        {week ? <div className="igr:max-lg:order-6">{week}</div> : null}
                        {live ? strategies : null}
                    </div>
                ) : null}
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
    // Los avisos de conexiones salen con los demás: arriba lo que ya se cayó, abajo lo que está por vencer.
    const alerts = useConnectionAlerts(workspace.id);
    const [params] = useSearchParams();
    const noticesOpen = useNoticeCenter((st) => st.open);
    const base = `/w/${workspace.id}`;

    if (blockedByError(home)) {
        return <ErrorState error={home.error} onRetry={() => void home.refetch()} />;
    }
    if (!home.data) {
        return <HomeSkeleton />;
    }
    const data = home.data;
    // La primera vez de cada persona en este espacio de trabajo: la bienvenida (una sola pantalla) y después el Inicio. Quien llega desde
    // un aviso a arreglar algo (`?punto=`, 0.89.0) o a cambiar cuándo le llega, lo ve primero.
    if (!data.setup.welcome_seen && !params.has('punto') && !noticesOpen) {
        return <Navigate to={`${base}/bienvenida`} replace />;
    }

    const name = data.greeting.name ?? me.user.name.split(' ')[0] ?? '';
    const greeting = t(`home.greeting.${greetingKey(hourIn(data.workspace.timezone))}`, { name });
    const connections = alerts.data?.data ?? [];
    // Con las conversaciones en marcha, en el celular la franja reemplaza al saludo y sus dos botones (R5).
    const conv = conversationsMode(data.conversations) === 'live' ? data.conversations : null;
    const night = nightHasNews(data.night) ? data.night : null;
    const away = awayHasNews(data.away, conv === null, data.night) ? data.away : null;

    return (
        <>
            <StaleLine query={home} />
            <PhoneStrip className="igr:mb-4 igr:rounded-xl igr:border" />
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

            <HomeNotices notices={noticesFor('urgent', data, connections)} base={base} label={t('home.health.urgent')} className="igr:mb-4" />

            <SetupCard setup={data.setup} base={base} />

            <DetailOpenerProvider value={opener}>
                <Blocks data={data} base={base} recap={night || away ? <RecapCard night={night} away={away} currency={data.workspace.currency} withWaiting={conv === null} /> : null} />
                <div className="igr:mt-8">
                    <BusinessKpis home={data} base={base} />
                </div>
            </DetailOpenerProvider>

            <HomeNotices notices={noticesFor('soon', data, connections)} base={base} label={t('home.health.title')} className="igr:mt-8" />

            <DetailSheet ws={workspace.id} base={base} metric={detail?.metric ?? null} period={detail?.period ?? 'month'} can={data.can} onClose={() => setDetail(null)} />
        </>
    );
}

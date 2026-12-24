import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Fold } from '@/components/ui/fold';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { useAiSettings } from './api';
import { Calculator } from './Calculator';
import { KeysCard } from './KeysCard';
import { type AiSettingsData, accessState, budgetPct, connectedProviders, draftFrom, statusNotice } from './logic';
import { ModelsCard } from './ModelsCard';
import { useEffortName, useModelName, useUsd } from './names';
import { OwnPrices } from './OwnPrices';
import { OwnUsageCard } from './OwnUsage';

/** Lo que se configura y, al lado desde 1280 px, lo de consulta. */
const COLUMNS = 'igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]';

/**
 * Ajustes → IA (0.70.0): qué incluye la plataforma, la clave propia del negocio (Anthropic, OpenAI, Google Gemini u
 * OpenRouter) y qué modelo usa cada cosa con esa clave, y cómo conectar Claude u otro asistente por MCP. Desde la 0.84.0, a la
 * izquierda lo que se conecta y lo que va del mes, y al lado (debajo, si no cabe) lo de consulta: la calculadora, los precios y Claude.
 */
export function AiSettingsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useAiSettings(workspace.id);

    return (
        <>
            <PageHeader title={t('aiSettings.title')} description={t('aiSettings.description')} />
            <StaleLine query={query} />
            {blockedByError(query) ? (
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
            ) : query.isPending ? (
                <div aria-busy className={COLUMNS}>
                    <Skeleton className="igr:h-72 igr:rounded-xl" />
                    <Skeleton className="igr:h-40 igr:rounded-xl" />
                </div>
            ) : (
                <AiSettingsBody data={query.data} />
            )}
        </>
    );
}

function AiSettingsBody({ data }: { data: AiSettingsData }) {
    const state = accessState(data.access);
    const own = state === 'mixed' || state === 'own_only';
    const hasKeys = connectedProviders(data.providers).length > 0;
    return (
        <div className="igr:space-y-4">
            <StatusNotice data={data} />
            {data.access.platform_pays || own ? (
                <div className={COLUMNS}>
                    <div className="igr:grid igr:gap-4">
                        {data.access.platform_pays ? <PlanCard data={data} /> : null}
                        {own ? <KeysCard data={data} told={statusNotice(data)?.key === 'ownKey'} /> : null}
                        {/* Si lo guardado cambia (guardar, quitar una clave), la tarjeta vuelve a empezar con lo del servidor. */}
                        {own && hasKeys ? <ModelsCard key={JSON.stringify(draftFrom(data))} data={data} /> : null}
                        {/* 0.71.0: lo que va del mes con la clave, los precios propios y la calculadora. */}
                        {own && (hasKeys || data.own_spent_usd > 0) ? <OwnUsageCard data={data} /> : null}
                    </div>
                    <div className="igr:grid igr:gap-4">
                        {own ? <ToolsCard data={data} /> : null}
                        <McpCard data={data} />
                    </div>
                </div>
            ) : (
                <McpCard data={data} />
            )}
        </div>
    );
}

function StatusNotice({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const notice = statusNotice(data);
    if (!notice) return null;
    return (
        <Callout
            tone={notice.tone}
            title={t(`aiSettings.status.${notice.key}.title`)}
            action={
                notice.key === 'plan' || notice.key === 'budget' ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/facturacion`}>{t('aiSettings.status.goPlan')}</Link>
                    </Button>
                ) : (notice.key === 'ownKey' || notice.key === 'off') && me.user.is_platform_admin ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/plataforma?pestana=ajustes&seccion=ai`}>{t('aiSettings.status.goPlatform')}</Link>
                    </Button>
                ) : null
            }
        >
            {t(`aiSettings.status.${notice.key}.body`)}
        </Callout>
    );
}

/** Lo que incluye el plan: cuánto va del cupo y con qué modelo trabaja cada grupo. */
function PlanCard({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    const name = useModelName();
    const effort = useEffortName();
    const usd = useUsd();
    const { spent_usd: spent, budget_usd: budget } = data.platform;
    const pct = budgetPct(spent, budget);
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('aiSettings.plan.title')} description={t('aiSettings.plan.description')} />
            <div className={CARD_ROWS}>
                {budget > 0 ? (
                    <div className="igr:space-y-2 igr:px-4 igr:py-3 igr:text-support igr:sm:px-5">
                        <p className="igr:flex igr:flex-wrap igr:justify-between igr:gap-x-3">
                            <span className="igr:font-medium">{t('aiSettings.plan.budget')}</span>
                            <span className="igr:tabular-nums">{t('aiSettings.plan.spent', { spent: usd(spent), budget: usd(budget) })}</span>
                        </p>
                        <Progress value={pct === null ? null : pct / 100} tone={pct !== null && pct >= 90 ? 'warning' : 'brand'} label={t('aiSettings.plan.budget')} />
                    </div>
                ) : null}
                {(['main', 'fast'] as const).map((tier) => (
                    <div key={tier} className="igr:grid igr:gap-x-6 igr:px-4 igr:py-3 igr:text-support igr:sm:grid-cols-[minmax(0,1fr)_auto] igr:sm:px-5">
                        <div className="igr:min-w-0">
                            <p className="igr:font-medium">{t(`aiSettings.tiers.${tier}.title`)}</p>
                            <p className="igr:text-muted-foreground">{t(`aiSettings.tiers.${tier}.description`)}</p>
                        </div>
                        <p className="igr:max-sm:mt-1 igr:sm:text-right">
                            {name(data.platform[tier].model)}
                            {data.platform[tier].effort ? <span className="igr:text-muted-foreground"> · {effort(data.platform[tier].effort)}</span> : null}
                        </p>
                    </div>
                ))}
            </div>
        </Card>
    );
}

/** Lo que casi nunca hace falta, plegado: cuánto costaría con otro modelo y los precios que cobra su proveedor. */
function ToolsCard({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    return (
        <Card className="igr:divide-y igr:overflow-hidden">
            <Fold label={t('aiSettings.calculator.title')} hint={t('aiSettings.calculator.description')}>
                <Calculator />
            </Fold>
            <OwnPrices data={data} />
        </Card>
    );
}

/** El mismo negocio, manejado desde Claude o ChatGPT: la dirección y los pasos están en el estudio del agente (0.90.0). */
function McpCard({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card>
            <CardHeading
                title={t('aiSettings.mcp.title')}
                description={
                    <>
                        <p>{t('aiSettings.mcp.description')}</p>
                        <p className="igr:mt-1">{t(!data.mcp.in_plan ? 'aiSettings.mcp.notInPlan' : data.mcp.can_connect ? 'aiSettings.mcp.billing' : 'aiSettings.mcp.askAdmin')}</p>
                    </>
                }
            />
            {data.mcp.can_connect ? (
                <div className="igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/bandeja/agente?seccion=conectar`}>{t('aiSettings.mcp.howTo')}</Link>
                    </Button>
                </div>
            ) : null}
        </Card>
    );
}

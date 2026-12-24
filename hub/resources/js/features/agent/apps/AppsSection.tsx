import { ChevronRight, Plug } from 'lucide-react';
import { lazy, Suspense, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROW, CARD_ROW_LINK, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { HelpTip } from '@/components/ui/help-tip';
import { ErrorState } from '@/components/ui/misc';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { NEW_APP, useAppAddress } from './address';
import { AppMark } from './AppMark';
import { type AgentAppSummary, loginReturn, type RowState, rowState } from './apps';
import { useAgentApps } from './appsApi';

/*
 * Agente → Cómo atiende → Acciones: las otras apps que usa el agente (0.90.0, docs/diseno/conexiones-abiertas.md §4). Sin ninguna conectada no
 * ocupa lugar. Conectar una y lo que sabe hacer cada una cargan aparte y se abren con `?app=` (`useAppAddress`).
 */

const ConnectApp = lazy(() => import('./ConnectApp').then((m) => ({ default: m.ConnectApp })));
const AppSheet = lazy(() => import('./AppSheet').then((m) => ({ default: m.AppSheet })));

const DOT: Record<RowState, 'success' | 'warning' | 'muted'> = { login: 'warning', down: 'warning', review: 'warning', on: 'success', none: 'muted' };

/** La entrada, junto a «Nueva acción»: abre la hoja donde se pega el enlace. */
export function ConnectAppButton() {
    const { t } = useTranslation();
    const { connect } = useAppAddress();
    return (
        <Button type="button" variant="outline" onClick={connect}>
            <Plug aria-hidden />
            {t('agentApps.connect')}
        </Button>
    );
}

/** `actionsOn`: ¿el agente puede usar acciones? Si no, prender una no alcanza y hay que decirlo. */
export function AppsSection({ actionsOn = true }: { actionsOn?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const list = useAgentApps(workspace.id);
    const address = useAppAddress();
    const { back, clear } = useLoginReturn(canManage, list.data?.apps);
    const { apps, limits, loose } = list.data ?? { apps: [], limits: undefined, loose: false };
    const close = () => {
        clear();
        address.close();
    };

    return (
        <>
            {blockedByError(list) ? <ErrorState error={list.error} onRetry={() => void list.refetch()} /> : null}
            {apps.length > 0 && limits !== undefined ? (
                <Card className="igr:overflow-hidden">
                    <CardHeading
                        as="h3"
                        title={t('agentApps.title')}
                        description={t('agentApps.intro')}
                        help={<HelpTip label={t('agentApps.counterLabel')} content={t('agentApps.counterHelp', { max: limits.tools })} />}
                        action={<span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('agentApps.counter', { on: limits.on, max: limits.tools })}</span>}
                    />
                    <StaleLine query={list} className="igr:mx-4 igr:mb-3 igr:sm:mx-5" />
                    {loose ? (
                        <Callout tone="warning" title={t('agentApps.loose.title')} className="igr:mx-4 igr:mb-4 igr:sm:mx-5">
                            {t('agentApps.loose.body')}
                        </Callout>
                    ) : null}
                    <ul className={CARD_ROWS}>
                        {apps.map((app) => (
                            <li key={app.id}>
                                <AppRow app={app} onOpen={canManage ? () => address.open(app.id) : undefined} />
                            </li>
                        ))}
                    </ul>
                </Card>
            ) : null}
            {canManage ? (
                <Suspense fallback={null}>
                    {address.opened === NEW_APP ? <ConnectApp limits={limits} start={back?.service ?? null} notice={back?.text ?? null} onConnected={address.turnInto} onClose={close} /> : null}
                    {address.opened !== null && address.opened !== NEW_APP ? (
                        <AppSheet key={address.opened} id={address.opened} limits={limits} actionsOn={actionsOn} notice={back?.text ?? null} onNoticeRead={clear} onClose={close} />
                    ) : null}
                </Suspense>
            ) : null}
        </>
    );
}

function AppRow({ app, onOpen }: { app: AgentAppSummary; onOpen?: () => void }) {
    const { t } = useTranslation();
    const state = rowState(app);
    const inside = (
        <>
            <AppMark service={app.service} />
            <span className="igr:min-w-0 igr:flex-1 igr:sm:flex igr:sm:items-center igr:sm:gap-3">
                <span className="igr:block igr:min-w-0 igr:sm:flex-1">
                    <span className="igr:block igr:truncate igr:text-body igr:font-medium igr:text-foreground">{app.name}</span>
                    <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{app.host}</span>
                </span>
                <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-support igr:text-muted-foreground igr:max-sm:mt-1">
                    <StatusDot tone={DOT[state]} />
                    {t(`agentApps.row.${state}`, { count: state === 'review' ? app.changed : app.on, total: app.tools_count })}
                </span>
            </span>
            {onOpen ? <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden /> : null}
        </>
    );
    return onOpen ? (
        <button type="button" onClick={onOpen} className={cn(CARD_ROW, CARD_ROW_LINK, 'igr:w-full igr:text-left')}>
            {inside}
        </button>
    ) : (
        <div className={CARD_ROW}>{inside}</div>
    );
}

/**
 * La vuelta de entrar con la cuenta: se lee una vez y la dirección queda limpia, para que recargar no la repita. Si salió bien lo dice un aviso; si
 * no, lo dice la hoja donde se puede intentar otra vez (la de esa app, o la de conectar con esa ya elegida).
 */
function useLoginReturn(canManage: boolean, apps: AgentAppSummary[] | undefined) {
    const { t } = useTranslation();
    const [params, setParams] = useSearchParams();
    const [back, setBack] = useState(() => loginReturn(params));
    const cleaned = useRef(false);
    const told = useRef(false);
    const app = back?.app ? apps?.find((a) => a.id === back.app)?.name : undefined;
    const service = back?.service && back.service !== 'other' ? t(`agentApps.services.${back.service}.name`) : undefined;
    const text = back === null ? null : t(`agentApps.back.${back.reason ?? back.status}`, { name: app ?? service ?? t('agentApps.someApp') });
    // Sin permiso no hay hoja que abrir: lo dice el aviso.
    const inToast = back !== null && (back.status === 'ok' || !canManage);

    useEffect(() => {
        if (back === null || cleaned.current) return;
        cleaned.current = true;
        setParams(
            (now) => {
                const next = new URLSearchParams(now);
                for (const key of ['entrada', 'motivo', 'servicio']) next.delete(key);
                if (back.status !== 'ok' && back.app === null && canManage) next.set('app', NEW_APP);
                return next;
            },
            { replace: true },
        );
    }, [back, canManage, setParams]);

    useEffect(() => {
        // El nombre llega con la lista.
        if (back === null || !inToast || told.current || apps === undefined || text === null) return;
        told.current = true;
        if (back.status === 'ok') toast.success(text);
        else toast.error(text);
    }, [back, inToast, apps, text]);

    return { back: back === null || inToast ? null : { service: back.service, text }, clear: () => setBack(null) };
}

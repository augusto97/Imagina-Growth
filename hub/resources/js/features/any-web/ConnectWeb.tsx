import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSite } from '@/api/queries';
import type { SitePlatform } from '@/api/types';
import { Illustration } from '@/components/ui/illustrations';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useStepFocus } from '@/hooks/useStepFocus';
import { blockedByError } from '@/lib/staleQuery';
import { AddressStep } from './AddressStep';
import { said, useConnectWeb, useLook, useRefreshAround } from './api';
import { InstallGuide } from './InstallGuide';
import { isShop, isWordPress } from './logic';
import { NextSteps } from './NextSteps';
import { PlatformStep } from './PlatformStep';
import { PluginStep, WithoutPlugin } from './PluginStep';
import type { WebLook } from './types';
import { WatchPlugin } from './WatchPlugin';

type Step = 'address' | 'platform' | 'plugin' | 'without' | 'install';

/**
 * Conectar una web (0.95.0, docs/diseno/en-cualquier-web.md §2): su dirección, con qué está hecha y los pasos de esa plataforma, hasta que la vemos
 * funcionar. Es el mismo recorrido en Conexiones y en la bienvenida. WordPress sigue yendo con su plugin.
 */
export function ConnectWeb({
    workspaceId,
    resume = null,
    title = 'h3',
    onNone,
    onPlugin,
    onLeave,
    next = true,
}: {
    workspaceId: string;
    /** La web que quedó a medias: se abre en sus pasos. */
    resume?: string | null;
    title?: 'h2' | 'h3';
    /** «No tengo una web»: la página de contacto. */
    onNone?: () => void;
    /** El plugin terminó de conectar una web. */
    onPlugin?: () => void;
    /** Se va a otra pantalla. */
    onLeave?: () => void;
    /** Con lo que sigue al terminar; en la bienvenida siguen sus pasos. */
    next?: boolean;
}) {
    const { t } = useTranslation();
    const [step, setStep] = useState<Step>(resume !== null ? 'install' : 'address');
    const [address, setAddress] = useState('');
    const [seen, setSeen] = useState<WebLook | null>(null);
    const [platform, setPlatform] = useState<SitePlatform | null>(null);
    const [site, setSite] = useState<{ id: string; before: boolean } | null>(resume !== null ? { id: resume, before: false } : null);
    const look = useLook(workspaceId);
    const connect = useConnectWeb(workspaceId);
    const box = useStepFocus(step);
    const failed = (e: unknown) => (e ? said(e, t('errors.generic')) : undefined);
    const install = (id: string, before: boolean) => {
        setSite({ id, before });
        setStep('install');
    };

    const lookAt = (text: string) => {
        setAddress(text);
        connect.reset();
        look.mutate(text, {
            onSuccess: (web) => {
                setSeen(web);
                if (web.problem !== null) return;
                setPlatform(web.platform);
                // Ya la había empezado: sigue donde quedó, en sus pasos.
                if (web.known?.install === 'script' && web.known.status === 'pending' && !web.known.removed) install(web.known.id, false);
                else setStep('platform');
            },
        });
    };
    const withCode = (chosen: SitePlatform) =>
        // Una que ya estuvo aquí puede tener el código puesto: se mira antes de pedir que lo peguen.
        connect.mutate({ address: seen?.url ?? address, platform: chosen }, { onSuccess: (r) => install(r.site.id, r.what === 'restored') });
    const back = (to: Step) => {
        connect.reset();
        setStep(to);
    };

    return (
        <div ref={box}>
            {step === 'install' && site !== null ? (
                <Installing workspaceId={workspaceId} siteId={site.id} look={site.before} arrived={site.id !== resume} title={title} next={next} onLeave={onLeave} />
            ) : step === 'address' || seen === null ? (
                <AddressStep
                    title={title}
                    value={address}
                    onChange={(value) => {
                        setAddress(value);
                        setSeen(null);
                        look.reset();
                    }}
                    onLook={lookAt}
                    looking={look.isPending}
                    look={seen}
                    error={failed(look.error)}
                    onNone={onNone}
                />
            ) : step === 'platform' ? (
                <PlatformStep
                    title={title}
                    workspaceId={workspaceId}
                    look={seen}
                    platform={platform}
                    onPlatform={setPlatform}
                    onContinue={(chosen) => (isWordPress(chosen) ? setStep('plugin') : withCode(chosen))}
                    busy={connect.isPending}
                    error={failed(connect.error)}
                    onBack={() => back('address')}
                />
            ) : step === 'plugin' ? (
                <>
                    <PluginStep title={title} workspaceId={workspaceId} url={seen.url ?? address} shop={platform !== null && isShop(platform)} onCant={() => setStep('without')} onBack={() => setStep('platform')} />
                    {onPlugin ? <WatchPlugin workspaceId={workspaceId} onConnected={onPlugin} /> : null}
                </>
            ) : (
                <WithoutPlugin
                    title={title}
                    abilities={seen.abilities[platform ?? 'wordpress']}
                    onUse={() => withCode(platform ?? 'wordpress')}
                    busy={connect.isPending}
                    error={failed(connect.error)}
                    onBack={() => back('plugin')}
                />
            )}
        </div>
    );
}

/** Los pasos, hasta que la vemos: por «Ya lo pegué» o por la primera visita. */
function Installing({
    workspaceId,
    siteId,
    look,
    arrived,
    title: Title,
    next,
    onLeave,
}: {
    workspaceId: string;
    siteId: string;
    look: boolean;
    /** Llegó desde el paso anterior (no es una que se retoma al abrir): el foco va al título cuando carga. */
    arrived: boolean;
    title: 'h2' | 'h3';
    next: boolean;
    onLeave: (() => void) | undefined;
}) {
    const { t } = useTranslation();
    const query = useSite(workspaceId, siteId);
    const refresh = useRefreshAround(workspaceId);
    const web = query.data?.site.web ?? null;
    const works = web?.line.state === 'ok';
    const told = useRef(false);
    const box = useStepFocus(works ? 'done' : arrived && query.data === undefined ? 'loading' : 'steps');
    useEffect(() => {
        if (!works || told.current) return;
        told.current = true;
        refresh();
    }, [works, refresh]);
    if (blockedByError(query)) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    if (query.data === undefined || web === null) return <Skeleton className="igr:h-64 igr:rounded-xl" />;
    const { site } = query.data;
    return (
        <div ref={box}>
            {works ? (
                <div className="igr-enter">
                    <div className="igr:text-center">
                        <Illustration name="celebration" className="igr:mx-auto igr:w-36" />
                        <Title className="igr:mt-3 igr:text-section igr:font-semibold" data-step-title>
                            {t('anyWeb.done.title')}
                        </Title>
                        <p className="igr:mx-auto igr:mt-1 igr:max-w-md igr:text-support igr:text-muted-foreground">{t('anyWeb.done.body')}</p>
                    </div>
                    {next ? <NextSteps site={site} onLeave={onLeave} className="igr:mt-5 igr:rounded-xl igr:border" /> : null}
                </div>
            ) : (
                <div className="igr:space-y-5">
                    <div>
                        <Title className="igr:text-section igr:font-semibold" data-step-title>
                            {t('anyWeb.install.title', { address: site.host })}
                        </Title>
                        <p className="igr:text-support igr:text-muted-foreground">{t('anyWeb.install.body')}</p>
                    </div>
                    <InstallGuide site={site} web={web} look={look} />
                </div>
            )}
        </div>
    );
}

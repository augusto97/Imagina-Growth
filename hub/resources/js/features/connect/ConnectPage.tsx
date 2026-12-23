import { ArrowRight, Plug, ShieldCheck, TriangleAlert } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { useMe } from '@/api/queries';
import type { ConnectCode } from '@/api/types';
import { StandalonePage } from '@/components/layout/StandalonePage';
import { FullPageSkeleton, needsTwoFactor } from '@/components/layout/guards';
import { Button } from '@/components/ui/button';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { api, isApiError } from '@/lib/api';
import { connectableWorkspaces, connectWorkspaceState, initialConnectWorkspace, sameNameAsSite } from './logic';
import { SameSiteQuestion, useSameSite } from './SameSite';

function hostOf(url: string | null): string | null {
    if (!url) {
        return null;
    }
    try {
        return new URL(url).host.replace(/^www\./, '');
    } catch {
        return null;
    }
}

/**
 * /connect: el plugin manda aquí a la persona (docs/api-connector.md §3.1).
 * Elige el espacio de trabajo, el hub crea un código de un solo uso y el
 * navegador vuelve al sitio con ?igr_code=…&igr_nonce=….
 *
 * Con más de un negocio no se elige ninguno por defecto (0.26.1, E13): la persona lo elige viendo el nombre de cada
 * uno y si ya tiene una web, y «Conectar» espera a que lo haga. Si ese negocio ya tiene otro sitio y esta dirección es
 * nueva, pregunta si es el mismo que cambió de dirección (0.84.0, `SameSite`).
 */
export function ConnectPage() {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const [params] = useSearchParams();
    const { data: me } = useMe();
    const site = params.get('site');
    const nonce = params.get('nonce');
    const returnUrl = params.get('return');
    const platform = params.get('platform') === 'wordpress' ? 'wordpress' : 'woocommerce';
    const name = params.get('name');
    const siteHost = hostOf(site);
    const returnHost = hostOf(returnUrl);

    const eligible = useMemo(() => connectableWorkspaces(me?.workspaces), [me]);
    const [workspaceId, setWorkspaceId] = useState<string | null>(null);
    const chosenId = workspaceId ?? initialConnectWorkspace(eligible);
    const selected = eligible.find((w) => w.id === chosenId) ?? null;
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const invalid = !siteHost || !returnHost || siteHost !== returnHost || !nonce;
    const same = useSameSite(invalid ? null : selected?.id, site);

    if (!me) {
        return <FullPageSkeleton />;
    }

    const self = `/connect?${params.toString()}`;

    const connect = async () => {
        if (!selected) {
            return;
        }
        if (needsTwoFactor(me, selected.requires_two_factor)) {
            await navigate(`/seguridad?requerido=1&next=${encodeURIComponent(self)}`);
            return;
        }
        setBusy(true);
        setError(null);
        try {
            const res = await api.post<ConnectCode>(`/api/w/${selected.id}/sites/connect-codes`, {
                site_url: site,
                nonce,
                return_url: returnUrl,
                platform,
                name,
                ...same.body,
            });
            if (res.redirect_url) {
                window.location.assign(res.redirect_url);
                return;
            }
            setError(t('errors.generic'));
        } catch (e) {
            if (isApiError(e, 'two_factor_required')) {
                await navigate(`/seguridad?requerido=1&next=${encodeURIComponent(self)}`);
                return;
            }
            setError(isApiError(e) && e.message !== '' ? (Object.values(e.fieldErrors)[0] ?? e.message) : t('errors.generic'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <StandalonePage>
            <Card>
                <CardHeader>
                    <div className="igr:mb-2 igr:flex igr:size-9 igr:items-center igr:justify-center igr:rounded-lg igr:bg-primary/10">
                        <Plug className="igr:size-4 igr:text-primary" />
                    </div>
                    <CardTitle as="h1" className="igr:text-section">{t('connect.title', { name: name ?? siteHost ?? '' })}</CardTitle>
                    <CardDescription>{siteHost ? t('connect.description', { host: siteHost }) : t('connect.invalid')}</CardDescription>
                </CardHeader>
                <CardContent className="igr:space-y-4">
                    {invalid ? (
                        <div role="alert" className="igr:flex igr:gap-2 igr:rounded-lg igr:border igr:border-destructive-line igr:bg-destructive-soft igr:p-3 igr:text-support">
                            <TriangleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-destructive-icon" />
                            <p>{t('connect.invalidLink')}</p>
                        </div>
                    ) : eligible.length === 0 ? (
                        <div className="igr:space-y-3 igr:text-support">
                            <p>{t('connect.noWorkspace')}</p>
                            <Button asChild>
                                <Link to={`/onboarding?next=${encodeURIComponent(self)}&nombre=${encodeURIComponent(name ?? '')}`}>{t('connect.createWorkspace')}</Link>
                            </Button>
                        </div>
                    ) : (
                        <>
                            <fieldset className="igr:space-y-2">
                                <legend className="igr:mb-1.5 igr:text-body igr:font-medium">
                                    {eligible.length > 1 ? t('connect.chooseWorkspace') : t('connect.workspace')}
                                </legend>
                                {eligible.length > 1 ? <p className="igr:text-support igr:text-muted-foreground">{t('connect.chooseHelp')}</p> : null}
                                <div className="igr:max-h-80 igr:space-y-2 igr:overflow-y-auto igr:p-0.5">
                                    {eligible.map((w) => (
                                        <ChoiceCard
                                            key={w.id}
                                            name="connect-ws"
                                            value={w.id}
                                            size="sm"
                                            checked={chosenId === w.id}
                                            onChange={setWorkspaceId}
                                            leading={<Avatar name={w.name} seed={w.id} size="md" />}
                                            title={w.name}
                                            description={t(`connect.state.${connectWorkspaceState(w)}`)}
                                            badge={sameNameAsSite(w.name, name) ? <Badge variant="brand">{t('connect.sameName')}</Badge> : null}
                                        />
                                    ))}
                                </div>
                                <p className="igr:text-caption igr:text-muted-foreground">
                                    {t('connect.orCreate')}{' '}
                                    <Link
                                        className="igr:underline igr:underline-offset-2"
                                        to={`/onboarding?next=${encodeURIComponent(self)}&nombre=${encodeURIComponent(name ?? '')}`}
                                    >
                                        {t('connect.createWorkspace')}
                                    </Link>
                                </p>
                            </fieldset>
                            <SameSiteQuestion key={chosenId} same={same} locale={selected?.locale} />
                            <ul className="igr:space-y-1.5 igr:text-support igr:text-muted-foreground">
                                <li className="igr:flex igr:gap-2">
                                    <ShieldCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" />
                                    {t('connect.point1')}
                                </li>
                                <li className="igr:flex igr:gap-2">
                                    <ShieldCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" />
                                    {t('connect.point2')}
                                </li>
                            </ul>
                            {error ? (
                                <p role="alert" className="igr:rounded-md igr:bg-destructive-soft igr:px-3 igr:py-2 igr:text-support igr:text-destructive">
                                    {error}
                                </p>
                            ) : null}
                        </>
                    )}
                </CardContent>
                {!invalid && eligible.length > 0 ? (
                    <CardFooter className="igr:justify-between">
                        <span className="igr:text-caption igr:text-muted-foreground">
                            {!selected ? t('connect.pickFirst') : same.asking && !same.ready ? t('connect.same.pick') : t('connect.returnTo', { host: returnHost })}
                        </span>
                        <Button onClick={() => void connect()} loading={busy} disabled={!selected || !same.ready}>
                            {t('connect.submit')}
                            <ArrowRight />
                        </Button>
                    </CardFooter>
                ) : null}
            </Card>
        </StandalonePage>
    );
}

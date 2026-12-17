import { useQuery } from '@tanstack/react-query';
import { ArrowRight, Check, Plug, ShieldCheck, TriangleAlert } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router';
import { useMe } from '@/api/queries';
import { Logo } from '@/components/layout/Logo';
import { FullPageSkeleton, needsTwoFactor } from '@/components/layout/guards';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { api, isApiError } from '@/lib/api';
import { initialProductWorkspace, productLinkError, productParams, productQuery, productWorkspaces, scopeKey, workspaceHasApi } from './productLogic';

interface ConsentInfo {
    product: { key: string; name: string; scopes: string[]; events: string[]; include_pii: boolean };
    redirect_host: string;
    webhook: boolean;
    webhook_host?: string | null;
    deny_url: string;
}

/**
 * /conectar-producto (0.34.0, revisión de módulos A14; docs/api-publica.md §8.1): un producto de Imagina pide conectarse.
 * La persona ve qué producto, qué podrá hacer y a dónde vuelve, elige el negocio (solo los que administra con la API;
 * con varios, ninguno por defecto) y aprueba: el hub deja un código de un solo uso y el navegador vuelve al producto,
 * que lo canjea por su token. «Cancelar» vuelve al producto con `error=access_denied`.
 */
export function ConnectProductPage() {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const [search] = useSearchParams();
    const { data: me } = useMe();
    const params = useMemo(() => productParams(search), [search]);
    const query = productQuery(params);
    const linkError = productLinkError(search);
    const consent = useQuery({
        queryKey: ['ecosystem-consent', query],
        queryFn: ({ signal }) => api.get<ConsentInfo>(`/api/ecosystem/authorize?${query}`, signal),
        enabled: linkError === null && params.client_id !== undefined,
        retry: false,
    });
    const eligible = useMemo(() => productWorkspaces(me?.workspaces), [me]);
    const [workspaceId, setWorkspaceId] = useState<string | null>(null);
    const chosenId = workspaceId ?? initialProductWorkspace(eligible);
    const selected = eligible.find((w) => w.id === chosenId) ?? null;
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    if (!me || (consent.isPending && consent.fetchStatus !== 'idle')) {
        return <FullPageSkeleton />;
    }

    const info = consent.data;
    const self = `/conectar-producto?${search.toString()}`;

    const approve = async () => {
        if (!selected || !info) return;
        if (needsTwoFactor(me, selected.requires_two_factor)) {
            await navigate(`/seguridad?requerido=1&next=${encodeURIComponent(self)}`);
            return;
        }
        setBusy(true);
        setError(null);
        try {
            const res = await api.post<{ redirect_url: string }>(`/api/w/${selected.id}/integrations/ecosystem/${info.product.key}/authorize`, params);
            window.location.assign(res.redirect_url);
        } catch (e) {
            if (isApiError(e, 'two_factor_required')) {
                await navigate(`/seguridad?requerido=1&next=${encodeURIComponent(self)}`);
                return;
            }
            setError(isApiError(e) && e.message !== '' ? (Object.values(e.fieldErrors)[0] ?? e.message) : t('errors.generic'));
            setBusy(false);
        }
    };

    return (
        <div className="igr:min-h-full igr:hero-surface igr:px-4 igr:py-12">
            <div className="igr:mx-auto igr:max-w-lg">
                <div className="igr:mb-6">
                    <Logo />
                </div>
                <Card>
                    <CardHeader>
                        <div className="igr:mb-2 igr:flex igr:size-9 igr:items-center igr:justify-center igr:rounded-lg igr:bg-primary/10">
                            <Plug className="igr:size-4 igr:text-primary" aria-hidden />
                        </div>
                        <CardTitle className="igr:text-base">{info ? t('connect.product.title', { name: info.product.name }) : t('connect.product.titleUnknown')}</CardTitle>
                        {info ? <CardDescription>{t('connect.product.description', { name: info.product.name, host: info.redirect_host })}</CardDescription> : null}
                    </CardHeader>
                    <CardContent className="igr:space-y-4">
                        {!info ? (
                            <div role="alert" className="igr:flex igr:gap-2 igr:rounded-lg igr:border igr:border-destructive/30 igr:bg-destructive/5 igr:p-3 igr:text-[13px]">
                                <TriangleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-destructive" aria-hidden />
                                <p>{t('connect.product.invalid')}</p>
                            </div>
                        ) : eligible.length === 0 ? (
                            <p className="igr:text-[13px]">{t('connect.product.noWorkspace')}</p>
                        ) : (
                            <>
                                <fieldset className="igr:space-y-2">
                                    <legend className="igr:mb-1.5 igr:text-sm igr:font-medium">
                                        {eligible.length > 1 ? t('connect.product.chooseWorkspace') : t('connect.workspace')}
                                    </legend>
                                    {eligible.length > 1 ? <p className="igr:text-support igr:text-muted-foreground">{t('connect.product.chooseHelp', { name: info.product.name })}</p> : null}
                                    <div className="igr:max-h-72 igr:space-y-2 igr:overflow-y-auto igr:p-0.5">
                                        {eligible.map((w) => (
                                            <ChoiceCard
                                                key={w.id}
                                                name="product-ws"
                                                value={w.id}
                                                size="sm"
                                                checked={chosenId === w.id}
                                                disabled={!workspaceHasApi(w)}
                                                onChange={setWorkspaceId}
                                                leading={<Avatar name={w.name} seed={w.id} size="md" />}
                                                title={w.name}
                                                badge={workspaceHasApi(w) ? null : <Badge variant="outline">{t('connect.product.noApi')}</Badge>}
                                            />
                                        ))}
                                    </div>
                                </fieldset>
                                <div className="igr:space-y-1.5">
                                    <p className="igr:text-sm igr:font-medium">{t('connect.product.allows', { name: info.product.name })}</p>
                                    <ul className="igr:space-y-1 igr:text-[13px] igr:text-muted-foreground">
                                        {info.product.scopes.map((s) => (
                                            <li key={s} className="igr:flex igr:gap-2">
                                                <Check className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success" aria-hidden />
                                                {t(scopeKey(s), { defaultValue: s })}
                                            </li>
                                        ))}
                                        {info.webhook ? (
                                            <li className="igr:flex igr:gap-2">
                                                <Check className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success" aria-hidden />
                                                {info.webhook_host ? t('connect.product.webhookTo', { host: info.webhook_host }) : t('connect.product.webhook')}
                                            </li>
                                        ) : null}
                                    </ul>
                                </div>
                                <p className="igr:flex igr:gap-2 igr:text-xs igr:text-muted-foreground">
                                    <ShieldCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success" aria-hidden />
                                    {t('connect.product.revoke')}
                                </p>
                                {error ? (
                                    <p role="alert" className="igr:rounded-md igr:bg-destructive/10 igr:px-3 igr:py-2 igr:text-[13px] igr:text-destructive">
                                        {error}
                                    </p>
                                ) : null}
                            </>
                        )}
                    </CardContent>
                    {info ? (
                        <CardFooter className="igr:flex-wrap igr:justify-between igr:gap-2">
                            <span className="igr:text-xs igr:text-muted-foreground">
                                {eligible.length > 0 && !selected ? t('connect.pickFirst') : t('connect.returnTo', { host: info.redirect_host })}
                            </span>
                            <div className="igr:flex igr:gap-2">
                                <Button variant="outline" onClick={() => window.location.assign(info.deny_url)}>
                                    {t('connect.product.cancel')}
                                </Button>
                                {eligible.length > 0 ? (
                                    <Button onClick={() => void approve()} loading={busy} disabled={!selected}>
                                        {t('connect.product.submit')}
                                        <ArrowRight aria-hidden />
                                    </Button>
                                ) : null}
                            </div>
                        </CardFooter>
                    ) : null}
                </Card>
            </div>
        </div>
    );
}

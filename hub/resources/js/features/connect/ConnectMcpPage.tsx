import { useQuery } from '@tanstack/react-query';
import { ArrowRight, Bot, Check, ShieldCheck, TriangleAlert } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { useMe } from '@/api/queries';
import { StandalonePage } from '@/components/layout/StandalonePage';
import { FullPageSkeleton, needsTwoFactor } from '@/components/layout/guards';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { api, isApiError } from '@/lib/api';
import { initialMcpWorkspace, type McpConnected, mcpScopes, mcpWorkspaces, newMcpScopes, safeResumeUrl, workspaceHasMcp } from './mcpLogic';
import { scopeKey } from './productLogic';

interface McpRequest {
    resume_url?: string;
    client?: { name: string };
    redirect_host?: string;
    auth_token?: string;
    connected?: McpConnected | null;
}

const SELF = '/conectar-mcp';

/**
 * /conectar-mcp (0.34.0, revisión de módulos A14; docs/api-publica.md §11): Claude, ChatGPT (u otro cliente MCP) pide conectarse
 * al servidor MCP con OAuth. La persona ve quién lo pide y a dónde vuelve, elige el negocio (con varios, ninguno por defecto, o el que ya
 * tenía conectado) y ve lo que podrá hacer con su rol. Al aprobar, el navegador vuelve a esa app. Si llegó sin haber entrado, el hub la
 * manda aquí después de ingresar y esta pantalla retoma la autorización. A una conexión de antes le vuelve a salir si le falta un permiso
 * (0.90.0): lo nuevo va marcado.
 */
export function ConnectMcpPage() {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const { data: me } = useMe();
    const pending = useQuery({
        queryKey: ['mcp-oauth-request'],
        queryFn: ({ signal }) => api.get<McpRequest>('/api/mcp/oauth/request', signal),
        retry: false,
        staleTime: Infinity,
    });
    const resume = safeResumeUrl(pending.data?.resume_url);
    useEffect(() => {
        if (resume !== null) window.location.assign(resume);
    }, [resume]);
    const eligible = useMemo(() => mcpWorkspaces(me?.workspaces), [me]);
    const [workspaceId, setWorkspaceId] = useState<string | null>(null);
    const chosenId = workspaceId ?? initialMcpWorkspace(eligible, pending.data?.connected);
    const selected = eligible.find((w) => w.id === chosenId) ?? null;
    const [busy, setBusy] = useState<'approve' | 'deny' | null>(null);
    const [error, setError] = useState<string | null>(null);

    if (!me || pending.isPending || resume !== null) {
        return <FullPageSkeleton />;
    }

    const info = pending.data?.client && pending.data.auth_token ? { name: pending.data.client.name, host: pending.data.redirect_host ?? '', authToken: pending.data.auth_token } : null;

    const fail = (e: unknown) => {
        setError(isApiError(e) && e.message !== '' ? (Object.values(e.fieldErrors)[0] ?? e.message) : t('errors.generic'));
        setBusy(null);
    };

    const approve = async () => {
        if (!selected || !info) return;
        if (needsTwoFactor(me, selected.requires_two_factor)) {
            await navigate(`/seguridad?requerido=1&next=${encodeURIComponent(SELF)}`);
            return;
        }
        setBusy('approve');
        setError(null);
        try {
            const res = await api.post<{ redirect_url: string }>(`/api/w/${selected.id}/mcp/oauth/approve`, { auth_token: info.authToken });
            window.location.assign(res.redirect_url);
        } catch (e) {
            if (isApiError(e, 'two_factor_required')) {
                await navigate(`/seguridad?requerido=1&next=${encodeURIComponent(SELF)}`);
                return;
            }
            fail(e);
        }
    };

    const deny = async () => {
        if (!info) return;
        setBusy('deny');
        try {
            const res = await api.post<{ redirect_url: string }>('/api/mcp/oauth/deny', { auth_token: info.authToken });
            window.location.assign(res.redirect_url);
        } catch (e) {
            fail(e);
        }
    };

    const scopes = selected ? mcpScopes(selected.abilities) : [];
    const added = selected ? newMcpScopes(scopes, selected.id, pending.data?.connected) : [];

    return (
        <StandalonePage>
            <Card>
                <CardHeader>
                    <div className="igr:mb-2 igr:flex igr:size-9 igr:items-center igr:justify-center igr:rounded-lg igr:bg-primary/10">
                        <Bot className="igr:size-4 igr:text-primary" aria-hidden />
                    </div>
                    <CardTitle as="h1" className="igr:text-section">{info ? t('connect.mcp.title', { name: info.name }) : t('connect.mcp.titleUnknown')}</CardTitle>
                    {info ? <CardDescription>{t('connect.mcp.description', { name: info.name, host: info.host })}</CardDescription> : null}
                </CardHeader>
                <CardContent className="igr:space-y-4">
                    {!info ? (
                        <div role="alert" className="igr:flex igr:gap-2 igr:rounded-lg igr:border igr:border-destructive-line igr:bg-destructive-soft igr:p-3 igr:text-support">
                            <TriangleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-destructive-icon" aria-hidden />
                            <p>{t('connect.mcp.invalid')}</p>
                        </div>
                    ) : eligible.length === 0 ? (
                        <p className="igr:text-support">{t('connect.mcp.noWorkspace')}</p>
                    ) : (
                        <>
                            <fieldset className="igr:space-y-2">
                                <legend className="igr:mb-1.5 igr:text-body igr:font-medium">{eligible.length > 1 ? t('connect.mcp.chooseWorkspace') : t('connect.workspace')}</legend>
                                {eligible.length > 1 ? <p className="igr:text-support igr:text-muted-foreground">{t('connect.mcp.chooseHelp', { name: info.name })}</p> : null}
                                <div className="igr:max-h-72 igr:space-y-2 igr:overflow-y-auto igr:p-0.5">
                                    {eligible.map((w) => (
                                        <ChoiceCard
                                            key={w.id}
                                            name="mcp-ws"
                                            value={w.id}
                                            size="sm"
                                            checked={chosenId === w.id}
                                            disabled={!workspaceHasMcp(w)}
                                            onChange={setWorkspaceId}
                                            leading={<Avatar name={w.name} seed={w.id} size="md" />}
                                            title={w.name}
                                            badge={workspaceHasMcp(w) ? null : <Badge variant="outline">{t('connect.mcp.noPlan')}</Badge>}
                                        />
                                    ))}
                                </div>
                            </fieldset>
                            {selected ? (
                                <div className="igr:space-y-1.5">
                                    <p className="igr:text-body igr:font-medium">{t('connect.mcp.allows', { name: info.name })}</p>
                                    {added.length > 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('connect.mcp.again')}</p> : null}
                                    <ul className="igr:space-y-1 igr:text-support igr:text-muted-foreground">
                                        {scopes.map((s) => (
                                            <li key={s} className="igr:flex igr:gap-2">
                                                <Check className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                                                <span className="igr:min-w-0">
                                                    {t(scopeKey(s), { defaultValue: s })}
                                                    {added.includes(s) ? (
                                                        <Badge variant="brand" className="igr:ml-1.5 igr:align-middle">
                                                            {t('connect.mcp.new')}
                                                        </Badge>
                                                    ) : null}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('connect.mcp.byRole')}</p>
                                </div>
                            ) : null}
                            <p className="igr:flex igr:gap-2 igr:text-caption igr:text-muted-foreground">
                                <ShieldCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                                {/* API e integraciones solo la abre quien administra la API: a los demás se les dice dónde sí pueden. */}
                                {!selected || selected.abilities.includes('manageApi') ? t('connect.mcp.revoke') : t('connect.mcp.revokeOwn', { name: info.name })}
                            </p>
                            {error ? (
                                <p role="alert" className="igr:rounded-md igr:bg-destructive-soft igr:px-3 igr:py-2 igr:text-support igr:text-destructive">
                                    {error}
                                </p>
                            ) : null}
                        </>
                    )}
                </CardContent>
                {info ? (
                    <CardFooter className="igr:flex-wrap igr:justify-between igr:gap-2">
                        <span className="igr:text-caption igr:text-muted-foreground">{eligible.length > 0 && !selected ? t('connect.pickFirst') : t('connect.returnTo', { host: info.host })}</span>
                        <div className="igr:flex igr:gap-2">
                            <Button variant="outline" onClick={() => void deny()} loading={busy === 'deny'} disabled={busy !== null}>
                                {t('connect.mcp.cancel')}
                            </Button>
                            {eligible.length > 0 ? (
                                <Button onClick={() => void approve()} loading={busy === 'approve'} disabled={!selected || busy !== null}>
                                    {t('connect.mcp.submit')}
                                    <ArrowRight aria-hidden />
                                </Button>
                            ) : null}
                        </div>
                    </CardFooter>
                ) : null}
            </Card>
        </StandalonePage>
    );
}

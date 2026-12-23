import { ExternalLink, Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Fold } from '@/components/ui/fold';
import { Input } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatDateTime, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type ApiClientRow, type IntegrationsOverview, MCP_SCOPES, useApiTokens, useCreateToken, useRevokeToken, useUpdateToken } from './api';
import { SecretReveal } from './SecretReveal';

/** «Tokens»: las claves de quien programa y, al lado, la dirección de la API, su documentación y cuánto se puede pedir (0.84.0). */
export function TokensTab({ ws, overview, onCreate }: { ws: string; overview: IntegrationsOverview; onCreate: () => void }) {
    const { t } = useTranslation();
    const tokens = useApiTokens(ws);
    const revoke = useRevokeToken(ws);
    const [confirm, setConfirm] = useState<ApiClientRow | null>(null);
    const [editing, setEditing] = useState<ApiClientRow | null>(null);

    if (blockedByError(tokens)) return <ErrorState error={tokens.error} onRetry={() => void tokens.refetch()} />;

    const active = tokens.data?.filter((c) => !c.revoked_at) ?? [];
    const revoked = tokens.data?.filter((c) => c.revoked_at) ?? [];
    return (
        <>
            <StaleLine query={tokens} />
            <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,21rem)]">
                <Card className="igr:overflow-hidden">
                    <CardHeading
                        title={t('integrations.tabs.tokens')}
                        description={t('integrations.tokens.intro')}
                        action={
                            <Button size="sm" onClick={onCreate} disabled={!overview.plan.api}>
                                <Plus aria-hidden />
                                {t('integrations.tokens.create')}
                            </Button>
                        }
                    />
                    {tokens.isPending ? (
                        <div aria-busy className="igr:border-t igr:p-4 igr:sm:p-5">
                            <Skeleton className="igr:h-16" />
                        </div>
                    ) : active.length === 0 ? (
                        <p className="igr:border-t igr:px-4 igr:py-4 igr:text-support igr:text-muted-foreground igr:sm:px-5">{t('integrations.tokens.empty')}</p>
                    ) : (
                        <ul className={CARD_ROWS}>
                            {active.map((c) => (
                                <TokenRow key={c.id} client={c} onEdit={() => setEditing(c)} onRevoke={() => setConfirm(c)} />
                            ))}
                        </ul>
                    )}
                    {revoked.length > 0 ? (
                        <Fold label={t('integrations.tokens.revokedList', { count: revoked.length })} className="igr:border-t">
                            <ul className={CARD_ROWS}>
                                {revoked.map((c) => (
                                    <TokenRow key={c.id} client={c} />
                                ))}
                            </ul>
                        </Fold>
                    ) : null}
                </Card>
                <ApiCard overview={overview} />
            </div>
            {editing ? <EditTokenDialog key={editing.id} ws={ws} overview={overview} client={editing} onClose={() => setEditing(null)} /> : null}
            <ConfirmDialog
                open={confirm !== null}
                onOpenChange={(open) => !open && setConfirm(null)}
                tone="danger"
                loading={revoke.isPending}
                title={t('integrations.tokens.revokeTitle', { name: confirm?.name ?? '' })}
                description={t('integrations.tokens.revokeHint')}
                confirmLabel={t('integrations.tokens.revoke')}
                onConfirm={() =>
                    confirm &&
                    revoke.mutate(confirm.id, {
                        onSuccess: () => {
                            toast.success(t('integrations.tokens.revokedToast'));
                            setConfirm(null);
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </>
    );
}

/** La dirección de la API, su documentación y el límite; lo usado en el mes, solo si ya se usó. */
function ApiCard({ overview }: { overview: IntegrationsOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const used = overview.requests_this_month;
    return (
        <Card>
            <CardHeading
                title={t('integrations.api.title')}
                action={
                    <Button size="sm" variant="outline" asChild>
                        <a href={overview.docs_url} target="_blank" rel="noreferrer">
                            {t('integrations.docs')}
                            <ExternalLink aria-hidden />
                        </a>
                    </Button>
                }
            />
            <div className="igr:space-y-3 igr:px-4 igr:pb-4 igr:text-support igr:sm:px-5 igr:sm:pb-5">
                <CopyField label={t('integrations.baseUrl')} value={overview.base_url} mono />
                <p className="igr:text-muted-foreground">
                    {t('integrations.api.limit', { n: formatNumber(overview.rate_limit_per_minute, workspace.locale) })}
                    {used > 0 ? ` ${t('integrations.api.used', { count: used, n: formatNumber(used, workspace.locale) })}` : null}
                </p>
            </div>
        </Card>
    );
}

/** Un token: su nombre, de qué es, qué puede y cuándo se usó. Sin `onRevoke` es uno que ya no sirve. */
function TokenRow({ client: c, onEdit, onRevoke }: { client: ApiClientRow; onEdit?: () => void; onRevoke?: () => void }) {
    const { t } = useTranslation();
    const prefix = c.oauth ? (c.connected_by ? t('integrations.tokens.oauthBy', { name: c.connected_by }) : t('integrations.tokens.oauth')) : c.token_prefix ? `${c.token_prefix}…` : null;
    return (
        <li className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-2 igr:px-4 igr:py-3 igr:text-support igr:sm:px-5">
            <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:text-body igr:font-medium">
                    {c.name}
                    {c.kind === 'mcp' ? <Badge variant="secondary">{t('integrations.kind.mcp')}</Badge> : null}
                    {onRevoke && c.expires_at ? <Expiry at={c.expires_at} /> : null}
                </p>
                <p className="igr:text-muted-foreground">
                    {prefix ? <span className={c.oauth ? undefined : 'igr:font-mono igr:text-caption'}>{prefix}</span> : null}
                    {prefix ? ' · ' : null}
                    {c.last_used_at ? t('integrations.tokens.usedAt', { at: formatDateTime(c.last_used_at) }) : t('integrations.tokens.neverUsed')}
                </p>
                <p className="igr:mt-0.5 igr:font-mono igr:text-caption igr:break-words igr:text-muted-foreground">{c.scopes.join(', ')}</p>
            </div>
            {onRevoke ? (
                <div className="igr:flex igr:gap-1">
                    {c.editable ? (
                        <Button variant="soft" size="sm" onClick={onEdit}>
                            {t('integrations.edit')}
                        </Button>
                    ) : null}
                    <Button variant="ghost" size="sm" onClick={onRevoke}>
                        {t('integrations.tokens.revoke')}
                    </Button>
                </div>
            ) : null}
        </li>
    );
}

/** Hasta cuándo sirve; en rojo, si ya venció. */
function Expiry({ at }: { at: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [now] = useState(() => Date.now());
    const expired = new Date(at).getTime() <= now;
    return (
        <Badge variant={expired ? 'destructive' : 'secondary'}>
            {t(expired ? 'integrations.tokens.expired' : 'integrations.tokens.expires', { date: formatDate(at, workspace.locale, workspace.timezone) })}
        </Badge>
    );
}

/** El último día en que sirve, «AAAA-MM-DD», en la zona del negocio (la misma en la que el hub lo hace vencer). */
function expiryDay(at: string | null | undefined, timeZone: string): string {
    return at ? new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date(at)) : '';
}

function ExpiryField({ value, onChange }: { value: string; onChange: (value: string) => void }) {
    const { t } = useTranslation();
    return (
        <Field label={t('integrations.tokens.expiresOn')} hint={t('integrations.tokens.expiresHelp')}>
            {(field) => <Input {...field} type="date" value={value} onChange={(e) => onChange(e.target.value)} />}
        </Field>
    );
}

/** Qué puede hacer el token: cada permiso en palabras y con su nombre en la API debajo, para quien programa. */
function ScopesField({ scopes, options, onChange }: { scopes: string[]; options: string[]; onChange: (scopes: string[]) => void }) {
    const { t } = useTranslation();
    return (
        <fieldset>
            <legend className="igr:text-support igr:font-medium">{t('integrations.tokens.scopes')}</legend>
            <div className="igr:mt-1.5 igr:grid igr:gap-x-6 igr:sm:grid-cols-2">
                {options.map((s) => (
                    <label key={s} className="igr:flex igr:min-h-10 igr:cursor-pointer igr:items-start igr:gap-2.5 igr:py-1.5 igr:text-support">
                        <input
                            type="checkbox"
                            className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:accent-primary"
                            checked={scopes.includes(s)}
                            onChange={(e) => onChange(e.target.checked ? [...scopes, s] : scopes.filter((x) => x !== s))}
                        />
                        <span className="igr:min-w-0">
                            <span className="igr:block">{t(`integrations.scope.${s.replace(':', '_')}`)}</span>
                            <span className="igr:font-mono igr:text-caption igr:text-muted-foreground">{s}</span>
                        </span>
                    </label>
                ))}
            </div>
        </fieldset>
    );
}

/** Editar un token (0.81.0): nombre, permisos y vencimiento. La clave no cambia, así que nada se desconecta. */
export function EditTokenDialog({ ws, overview, client, onClose }: { ws: string; overview: IntegrationsOverview; client: ApiClientRow; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useUpdateToken(ws);
    const [name, setName] = useState(client.name);
    const [scopes, setScopes] = useState<string[]>(client.scopes.filter((s) => s !== 'mcp'));
    const [expires, setExpires] = useState(() => expiryDay(client.expires_at, workspace.timezone));
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('integrations.tokens.editTitle', { name: client.name })}</DialogTitle>
                    <DialogDescription>{t('integrations.tokens.editHint')}</DialogDescription>
                </DialogHeader>
                <form
                    id="edit-token"
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        update.mutate(
                            { id: client.id, name: name.trim(), scopes, expires_on: expires || null },
                            {
                                onSuccess: () => {
                                    toast.success(t('integrations.tokens.updated'));
                                    onClose();
                                },
                            },
                        );
                    }}
                >
                    <Field label={t('integrations.tokens.name')}>{(field) => <Input {...field} value={name} onChange={(e) => setName(e.target.value)} maxLength={120} required />}</Field>
                    <ScopesField scopes={scopes} options={overview.scopes.filter((s) => s !== 'mcp')} onChange={setScopes} />
                    <ExpiryField value={expires} onChange={setExpires} />
                    <FieldError message={update.error ? errorMessage(update.error, t) : undefined} />
                </form>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('integrations.cancel')}
                    </Button>
                    <Button type="submit" form="edit-token" loading={update.isPending} disabled={name.trim().length < 2 || scopes.length === 0}>
                        {t('common.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Crear un token: nombre, tipo (API o MCP), alcances y, si se quiere, hasta cuándo sirve. El token se muestra una vez. */
export function CreateTokenDialog({
    ws,
    overview,
    open,
    kind,
    onClose,
}: {
    ws: string;
    overview: IntegrationsOverview;
    open: boolean;
    kind: 'token' | 'mcp';
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const create = useCreateToken(ws);
    const [name, setName] = useState('');
    const [scopes, setScopes] = useState<string[]>(kind === 'mcp' ? MCP_SCOPES : overview.default_scopes);
    const [expires, setExpires] = useState('');
    const [token, setToken] = useState<string | null>(null);
    const scopeList = overview.scopes.filter((s) => s !== 'mcp');
    const close = () => {
        setToken(null);
        setName('');
        setExpires('');
        create.reset();
        onClose();
    };
    const error = create.error ? errorMessage(create.error, t) : undefined;

    return (
        <Dialog open={open} onOpenChange={(o) => !o && close()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{kind === 'mcp' ? t('integrations.tokens.createMcp') : t('integrations.tokens.create')}</DialogTitle>
                    <DialogDescription>{kind === 'mcp' ? t('integrations.tokens.mcpHint') : t('integrations.tokens.createHint')}</DialogDescription>
                </DialogHeader>
                {token ? (
                    <SecretReveal label={t('integrations.tokens.yourToken')} value={token} />
                ) : (
                    <form
                        id="create-token"
                        className="igr:space-y-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            create.mutate({ name, kind, scopes, expires_on: expires || null }, { onSuccess: (r) => setToken(r.token) });
                        }}
                    >
                        <Field label={t('integrations.tokens.name')}>
                            {(field) => <Input {...field} value={name} onChange={(e) => setName(e.target.value)} placeholder={kind === 'mcp' ? 'Claude' : 'Zapier'} maxLength={120} required />}
                        </Field>
                        <ScopesField scopes={scopes} options={scopeList} onChange={setScopes} />
                        <ExpiryField value={expires} onChange={setExpires} />
                        <FieldError message={error} />
                    </form>
                )}
                <DialogFooter>
                    {token ? (
                        <Button onClick={close}>{t('integrations.done')}</Button>
                    ) : (
                        <>
                            <Button variant="ghost" onClick={close}>
                                {t('integrations.cancel')}
                            </Button>
                            <Button type="submit" form="create-token" loading={create.isPending} disabled={name.trim().length < 2 || scopes.length === 0}>
                                {t('integrations.tokens.createAction')}
                            </Button>
                        </>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

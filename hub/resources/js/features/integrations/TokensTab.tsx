import { KeyRound, Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState, ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type ApiClientRow, type IntegrationsOverview, MCP_SCOPES, useApiTokens, useCreateToken, useRevokeToken, useUpdateToken } from './api';
import { SecretReveal } from './SecretReveal';

export function TokensTab({ ws, overview, onCreate }: { ws: string; overview: IntegrationsOverview; onCreate: () => void }) {
    const { t } = useTranslation();
    const tokens = useApiTokens(ws);
    const revoke = useRevokeToken(ws);
    const [confirm, setConfirm] = useState<ApiClientRow | null>(null);
    const [editing, setEditing] = useState<ApiClientRow | null>(null);

    if (tokens.isError) return <ErrorState error={tokens.error} onRetry={() => void tokens.refetch()} />;
    if (tokens.isPending) return <Skeleton className="igr:h-40" />;

    return (
        <Card>
            {tokens.data.length === 0 ? (
                <EmptyState
                    icon={KeyRound}
                    title={t('integrations.tokens.empty')}
                    description={t('integrations.tokens.emptyHint', {
                        url: overview.base_url,
                    })}
                    action={
                        <Button onClick={onCreate}>
                            <Plus className="igr:size-4" aria-hidden />
                            {t('integrations.tokens.create')}
                        </Button>
                    }
                />
            ) : (
                <Table>
                    <THead>
                        <TR>
                            <TH>{t('integrations.tokens.name')}</TH>
                            <TH>{t('integrations.tokens.scopes')}</TH>
                            <TH>{t('integrations.tokens.prefix')}</TH>
                            <TH>{t('integrations.tokens.lastUsed')}</TH>
                            <TH className="igr:text-right">{t('integrations.actions')}</TH>
                        </TR>
                    </THead>
                    <TBody>
                        {tokens.data.map((c) => (
                            <TR key={c.id} className={c.revoked_at ? 'igr:opacity-60' : undefined}>
                                <TD>
                                    <div className="igr:font-medium">{c.name}</div>
                                    <div className="igr:mt-0.5 igr:flex igr:gap-1">
                                        <Badge variant="outline">{t(`integrations.kind.${c.kind}`)}</Badge>
                                        {c.revoked_at && <Badge variant="destructive">{t('integrations.tokens.revoked')}</Badge>}
                                        {!c.revoked_at && c.expires_at ? <ExpiryBadge at={c.expires_at} /> : null}
                                    </div>
                                </TD>
                                <TD>
                                    <div className="igr:flex igr:max-w-md igr:flex-wrap igr:gap-1">
                                        {c.scopes.map((s) => (
                                            <Badge key={s} variant="secondary" className="igr:font-mono igr:text-[11px]">
                                                {s}
                                            </Badge>
                                        ))}
                                    </div>
                                </TD>
                                <TD className="igr:font-mono igr:text-xs">
                                    {c.oauth ? (
                                        <span className="igr:font-sans">{c.connected_by ? t('integrations.tokens.oauthBy', { name: c.connected_by }) : t('integrations.tokens.oauth')}</span>
                                    ) : c.token_prefix ? (
                                        `${c.token_prefix}…`
                                    ) : (
                                        '—'
                                    )}
                                </TD>
                                <TD className="igr:text-xs igr:text-muted-foreground">{c.last_used_at ? formatDateTime(c.last_used_at) : t('integrations.tokens.never')}</TD>
                                <TD className="igr:whitespace-nowrap igr:text-right">
                                    {!c.revoked_at && c.editable ? (
                                        <Button variant="ghost" size="sm" onClick={() => setEditing(c)}>
                                            {t('integrations.edit')}
                                        </Button>
                                    ) : null}
                                    {!c.revoked_at && (
                                        <Button variant="ghost" size="sm" onClick={() => setConfirm(c)}>
                                            {t('integrations.tokens.revoke')}
                                        </Button>
                                    )}
                                </TD>
                            </TR>
                        ))}
                    </TBody>
                </Table>
            )}
            {editing ? <EditTokenDialog key={editing.id} ws={ws} overview={overview} client={editing} onClose={() => setEditing(null)} /> : null}
            <Dialog open={confirm !== null} onOpenChange={(open) => !open && setConfirm(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {t('integrations.tokens.revokeTitle', {
                                name: confirm?.name ?? '',
                            })}
                        </DialogTitle>
                        <DialogDescription>{t('integrations.tokens.revokeHint')}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setConfirm(null)}>
                            {t('integrations.cancel')}
                        </Button>
                        <Button
                            variant="destructive"
                            loading={revoke.isPending}
                            onClick={() =>
                                confirm &&
                                revoke.mutate(confirm.id, {
                                    onSuccess: () => {
                                        toast.success(t('integrations.tokens.revokedToast'));
                                        setConfirm(null);
                                    },
                                    onError: (e) => toast.error(errorMessage(e, t)),
                                })
                            }
                        >
                            {t('integrations.tokens.revoke')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Card>
    );
}

function ExpiryBadge({ at }: { at: string }) {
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
        <div className="igr:space-y-1.5">
            <Label htmlFor="token-expires">{t('integrations.tokens.expiresOn')}</Label>
            <Input id="token-expires" type="date" value={value} onChange={(e) => onChange(e.target.value)} aria-describedby="token-expires-help" />
            <p id="token-expires-help" className="igr:text-xs igr:text-muted-foreground">
                {t('integrations.tokens.expiresHelp')}
            </p>
        </div>
    );
}

function ScopesField({ scopes, options, onChange }: { scopes: string[]; options: string[]; onChange: (scopes: string[]) => void }) {
    const { t } = useTranslation();
    return (
        <fieldset className="igr:space-y-1.5">
            <legend className="igr:text-[13px] igr:font-medium">{t('integrations.tokens.scopes')}</legend>
            <div className="igr:grid igr:gap-1.5 igr:sm:grid-cols-2">
                {options.map((s) => (
                    <label key={s} className="igr:flex igr:items-start igr:gap-2 igr:rounded-md igr:border igr:p-2 igr:text-xs">
                        <input
                            type="checkbox"
                            className="igr:mt-0.5"
                            checked={scopes.includes(s)}
                            onChange={(e) => onChange(e.target.checked ? [...scopes, s] : scopes.filter((x) => x !== s))}
                        />
                        <span>
                            <span className="igr:block igr:font-mono">{s}</span>
                            <span className="igr:text-muted-foreground">{t(`integrations.scope.${s.replace(':', '_')}`)}</span>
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
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="token-name">{t('integrations.tokens.name')}</Label>
                        <Input id="token-name" value={name} onChange={(e) => setName(e.target.value)} maxLength={120} required />
                    </div>
                    <ScopesField scopes={scopes} options={overview.scopes.filter((s) => s !== 'mcp')} onChange={setScopes} />
                    <ExpiryField value={expires} onChange={setExpires} />
                    <FieldError message={update.error ? errorMessage(update.error, t) : undefined} />
                </form>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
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
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="token-name">{t('integrations.tokens.name')}</Label>
                            <Input
                                id="token-name"
                                value={name}
                                onChange={(e) => setName(e.target.value)}
                                placeholder={kind === 'mcp' ? 'Claude' : 'Zapier'}
                                maxLength={120}
                                required
                            />
                        </div>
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
                            <Button variant="outline" onClick={close}>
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

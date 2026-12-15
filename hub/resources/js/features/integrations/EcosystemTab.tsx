import { ExternalLink, Plug, Unplug } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type EcosystemPreset, type IntegrationsOverview, useConnectPreset, useDisconnectPreset } from './api';
import { safeConnectUrl } from './ecosystem';
import { SecretReveal } from './SecretReveal';

/**
 * Productos de Imagina La Web (ecosistema primero, 0.34.0, A14): se conectan desde el producto con su flujo de
 * autorización (sin copiar el token; docs/api-publica.md §8.1). Cada tarjeta dice si está conectado, desde cuándo y su
 * último uso, y deja desconectarlo. «Conectar a mano» (un token con sus alcances y, si aplica, su webhook) sigue igual.
 */
export function EcosystemTab({ ws, overview }: { ws: string; overview: IntegrationsOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [connecting, setConnecting] = useState<EcosystemPreset | null>(null);
    const [leaving, setLeaving] = useState<EcosystemPreset | null>(null);
    const disconnect = useDisconnectPreset(ws);
    return (
        <>
            <Callout tone="info" icon={Plug} title={t('integrations.ecosystem.introTitle')} className="igr:mb-4">
                {t('integrations.ecosystem.intro')}
            </Callout>
            <div className="igr:grid igr:gap-4 igr:md:grid-cols-2 igr:xl:grid-cols-3">
                {overview.ecosystem.map((p) => {
                    const url = safeConnectUrl(p.connect_url);
                    return (
                        <Card key={p.key} data-testid={`preset-${p.key}`} className="igr:flex igr:flex-col">
                            <CardHeader>
                                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                                    <Plug className="igr:size-4" aria-hidden />
                                    {p.name}
                                    {p.connected && <Badge variant="success">{t('integrations.ecosystem.connected')}</Badge>}
                                </CardTitle>
                                <CardDescription>{t(`integrations.ecosystem.${p.key}`)}</CardDescription>
                            </CardHeader>
                            <CardContent className="igr:flex-1 igr:space-y-2 igr:text-xs igr:text-muted-foreground">
                                {p.connected ? (
                                    <p>
                                        {t('integrations.ecosystem.since', { date: formatDate(p.connected_at, workspace.locale) })}
                                        {' · '}
                                        {p.last_used_at
                                            ? t('integrations.ecosystem.lastUsed', { when: formatRelative(p.last_used_at, workspace.locale) })
                                            : t('integrations.ecosystem.neverUsed')}
                                    </p>
                                ) : null}
                                {/* Los alcances y eventos son para quien programa: a la vista solo si los pide (0.59.0). */}
                                <details className="igr:group">
                                    <summary className="igr:w-fit igr:cursor-pointer igr:rounded igr:outline-none igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring">
                                        {t('integrations.ecosystem.permissions')}
                                    </summary>
                                    <p className="igr:mt-1">
                                        <span className="igr:font-medium igr:text-foreground">{t('integrations.tokens.scopes')}:</span> {p.scopes.join(', ')}
                                    </p>
                                    {p.events.length > 0 && (
                                        <p>
                                            <span className="igr:font-medium igr:text-foreground">{t('integrations.ecosystem.events')}:</span> {p.events.join(', ')}
                                        </p>
                                    )}
                                </details>
                            </CardContent>
                            <CardFooter className="igr:flex-wrap igr:gap-2">
                                {p.connected ? (
                                    <Button variant="outline" size="sm" onClick={() => setLeaving(p)}>
                                        <Unplug aria-hidden />
                                        {t('integrations.ecosystem.disconnect')}
                                    </Button>
                                ) : url !== null ? (
                                    <Button size="sm" asChild disabled={!overview.plan.api}>
                                        <a href={url} target="_blank" rel="noopener noreferrer">
                                            {t('integrations.ecosystem.connect')}
                                            <ExternalLink aria-hidden />
                                        </a>
                                    </Button>
                                ) : null}
                                <Button variant="ghost" size="sm" onClick={() => setConnecting(p)} disabled={!overview.plan.api}>
                                    {p.connected ? t('integrations.ecosystem.newToken') : t('integrations.ecosystem.manual')}
                                </Button>
                            </CardFooter>
                        </Card>
                    );
                })}
            </div>
            {connecting && <ConnectDialog key={connecting.key} ws={ws} preset={connecting} onClose={() => setConnecting(null)} />}
            <ConfirmDialog
                open={leaving !== null}
                onOpenChange={(o) => !o && setLeaving(null)}
                tone="danger"
                title={t('integrations.ecosystem.disconnectTitle', { name: leaving?.name ?? '' })}
                description={t('integrations.ecosystem.disconnectBody', { name: leaving?.name ?? '' })}
                confirmLabel={t('integrations.ecosystem.disconnect')}
                loading={disconnect.isPending}
                onConfirm={() => {
                    if (!leaving) return;
                    disconnect.mutate(leaving.key, {
                        onSuccess: () => {
                            toast.success(t('integrations.ecosystem.disconnected', { name: leaving.name }));
                            setLeaving(null);
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    });
                }}
            />
        </>
    );
}

function ConnectDialog({ ws, preset, onClose }: { ws: string; preset: EcosystemPreset; onClose: () => void }) {
    const { t } = useTranslation();
    const connect = useConnectPreset(ws);
    const [url, setUrl] = useState('');
    const result = connect.data;
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {t('integrations.ecosystem.connectTitle', {
                            name: preset.name,
                        })}
                    </DialogTitle>
                    <DialogDescription>{t('integrations.ecosystem.connectHint')}</DialogDescription>
                </DialogHeader>
                {result ? (
                    <div className="igr:space-y-4">
                        <SecretReveal label={t('integrations.tokens.yourToken')} value={result.token} />
                        {result.secret && <SecretReveal label={t('integrations.webhooks.secret')} value={result.secret} />}
                    </div>
                ) : (
                    <form
                        id="connect-preset"
                        className="igr:space-y-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            connect.mutate({
                                preset: preset.key,
                                webhook_url: url.trim() === '' ? null : url.trim(),
                            });
                        }}
                    >
                        {preset.events.length > 0 && (
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="preset-url">{t('integrations.ecosystem.webhookUrl')}</Label>
                                <Input id="preset-url" type="url" value={url} onChange={(e) => setUrl(e.target.value)} placeholder="https://" />
                                <p className="igr:text-xs igr:text-muted-foreground">{t('integrations.ecosystem.webhookUrlHint')}</p>
                            </div>
                        )}
                        <FieldError message={connect.error ? errorMessage(connect.error, t) : undefined} />
                    </form>
                )}
                <DialogFooter>
                    {result ? (
                        <Button onClick={onClose}>{t('integrations.done')}</Button>
                    ) : (
                        <>
                            <Button variant="outline" onClick={onClose}>
                                {t('integrations.cancel')}
                            </Button>
                            <Button type="submit" form="connect-preset" loading={connect.isPending}>
                                {t('integrations.ecosystem.connect')}
                            </Button>
                        </>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

import { ArrowRight, Database, ExternalLink, TriangleAlert, Unplug } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ICON_TONE_CLASSES } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type EcosystemPreset, type IntegrationsOverview, useConnectPreset, useDisconnectPreset } from './api';
import { connectedProducts, productMark, safeConnectUrl, visibleProducts } from './ecosystem';
import { ProposalsDialog } from './ProposalsDialog';
import { ReportsDialog } from './ReportsDialog';
import { SecretReveal } from './SecretReveal';

/**
 * Productos de Imagina La Web (ecosistema primero, 0.34.0, A14): se conectan desde el producto con su flujo de
 * autorización (sin copiar el token; docs/api-publica.md §8.1). Cada tarjeta dice si está conectado, desde cuándo y su
 * último uso, y deja desconectarlo. Desde la 0.80.0 cada una muestra el camino que funciona hoy: la lista de Base, los
 * pasos de Reports y los avisos de Proposals; los productos que todavía no tienen dónde conectarse no salen.
 */
export function EcosystemTab({ ws, overview }: { ws: string; overview: IntegrationsOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [connecting, setConnecting] = useState<EcosystemPreset | null>(null);
    const [leaving, setLeaving] = useState<EcosystemPreset | null>(null);
    const [setup, setSetup] = useState<'report' | 'signals' | null>(null);
    const disconnect = useDisconnectPreset(ws);
    const products = visibleProducts(overview.ecosystem);
    const connected = connectedProducts(products);
    return (
        <>
            {/* Como los catálogos de Zapier y Make: la marca de cada producto, si está conectado y la acción exacta. */}
            <div className="igr:mb-4 igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <p className="igr:text-support igr:text-muted-foreground">{t('integrations.ecosystem.intro')}</p>
                <Badge variant={connected > 0 ? 'success' : 'secondary'}>{t('integrations.ecosystem.summary', { on: connected, total: products.length })}</Badge>
            </div>
            <div className="igr:grid igr:gap-4 igr:md:grid-cols-2 igr:xl:grid-cols-3">
                {products.map((p) => {
                    const url = safeConnectUrl(p.connect_url);
                    const mark = productMark(p);
                    return (
                        <Card key={p.key} data-testid={`preset-${p.key}`} className="igr:flex igr:flex-col igr:p-5">
                            <div className="igr:flex igr:items-start igr:gap-3">
                                <span aria-hidden className={cn('igr:grid igr:size-10 igr:shrink-0 igr:place-items-center igr:rounded-xl igr:text-[13px] igr:font-bold igr:tracking-tight igr:ring-1 igr:ring-inset', ICON_TONE_CLASSES[mark.tone])}>
                                    {mark.initials}
                                </span>
                                <div className="igr:min-w-0 igr:flex-1">
                                    <h3 className="igr:truncate igr:text-body igr:font-semibold">{p.name}</h3>
                                    <p className={cn('igr:mt-0.5 igr:flex igr:items-center igr:gap-1.5 igr:text-caption', p.connected ? 'igr:text-success' : 'igr:text-muted-foreground')}>
                                        <span aria-hidden className={cn('igr:size-1.5 igr:rounded-full', p.connected ? 'igr:bg-success' : 'igr:bg-muted-foreground/50')} />
                                        {p.connected ? t('integrations.ecosystem.connected') : t('integrations.ecosystem.notConnected')}
                                    </p>
                                </div>
                            </div>
                            <p className="igr:mt-3 igr:text-support igr:text-muted-foreground">{t(`integrations.ecosystem.${p.key}`)}</p>
                            {p.key === 'base' && (
                                // Imagina Base (0.64.0): además de la API, los clientes, leads y pedidos van a una lista.
                                <Link
                                    to={`/w/${ws}/integraciones/imagina-base`}
                                    className="igr:group igr:mt-3 igr:flex igr:items-center igr:gap-2.5 igr:rounded-lg igr:border igr:border-emerald-500/25 igr:bg-emerald-500/8 igr:px-3 igr:py-2.5 igr:outline-none igr:transition-colors igr:hover:bg-emerald-500/12 igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                                >
                                    <Database aria-hidden className="igr:size-4 igr:shrink-0 igr:text-emerald-700 igr:dark:text-emerald-300" />
                                    <span className="igr:min-w-0 igr:flex-1">
                                        <span className="igr:block igr:text-support igr:font-medium igr:text-foreground">{t('integrations.ecosystem.baseSync')}</span>
                                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('integrations.ecosystem.baseSyncHint')}</span>
                                    </span>
                                    <ArrowRight aria-hidden className="igr:size-4 igr:shrink-0 igr:text-muted-foreground igr:transition-transform igr:group-hover:translate-x-0.5" />
                                </Link>
                            )}
                            <div className="igr:mt-3 igr:flex-1 igr:space-y-2 igr:text-caption igr:text-muted-foreground">
                                {p.connected && (
                                    <p>
                                        {t('integrations.ecosystem.since', { date: formatDate(p.connected_at ?? p.link?.since, workspace.locale) })}
                                        {(p.connections ?? 0) > 0 && (
                                            <>
                                                {' · '}
                                                {p.last_used_at
                                                    ? t('integrations.ecosystem.lastUsed', { when: formatRelative(p.last_used_at, workspace.locale) })
                                                    : t('integrations.ecosystem.neverUsed')}
                                            </>
                                        )}
                                    </p>
                                )}
                                <LastStep preset={p} locale={workspace.locale} />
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
                            </div>
                            <div className="igr:mt-4 igr:flex igr:flex-wrap igr:gap-2 igr:border-t igr:pt-3 igr:empty:hidden">
                                {p.way === 'report' || p.way === 'signals' ? (
                                    <Button size="sm" variant={p.connected ? 'outline' : 'default'} onClick={() => setSetup(p.way as 'report' | 'signals')} disabled={p.way === 'report' && !overview.plan.api}>
                                        {t(p.way === 'report' ? 'integrations.ecosystem.reportSteps' : p.connected ? 'integrations.ecosystem.signalsEdit' : 'integrations.ecosystem.signalsSetup')}
                                    </Button>
                                ) : null}
                                {(p.connections ?? 0) > 0 ? (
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
                                {/* Un token a mano solo sirve si el producto tiene dónde pegarlo. */}
                                {p.way == null && (
                                    <Button variant="ghost" size="sm" onClick={() => setConnecting(p)} disabled={!overview.plan.api}>
                                        {p.connected ? t('integrations.ecosystem.newToken') : t('integrations.ecosystem.manual')}
                                    </Button>
                                )}
                            </div>
                        </Card>
                    );
                })}
            </div>
            {setup === 'report' && <ReportsDialog ws={ws} overview={overview} onClose={() => setSetup(null)} />}
            {setup === 'signals' && <ProposalsDialog ws={ws} onClose={() => setSetup(null)} />}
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

/** El último paso de lo que se conecta sin token (0.80.0): cuándo sincronizó Base o llegó un aviso de Proposals, o qué falló. */
function LastStep({ preset, locale }: { preset: EcosystemPreset; locale: string }) {
    const { t } = useTranslation();
    const link = preset.link;
    if (!link) return null;
    const of = preset.way === 'signals' ? 'signals' : 'sync';
    if (link.status === 'error') {
        return (
            <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-destructive">
                <TriangleAlert aria-hidden className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" />
                {t('integrations.ecosystem.sync.error', { error: link.detail ?? t('integrations.ecosystem.sync.errorUnknown') })}
            </p>
        );
    }
    return <p>{t(`integrations.ecosystem.${of}.${link.status}`, { when: formatRelative(link.at, locale), name: link.detail ?? '' })}</p>;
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

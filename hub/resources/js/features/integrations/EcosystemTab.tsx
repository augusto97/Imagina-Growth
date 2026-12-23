import { ExternalLink, KeyRound, TriangleAlert, Unplug } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { Fold } from '@/components/ui/fold';
import { ICON_TONE_CLASSES } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type EcosystemPreset, type IntegrationsOverview, useConnectPreset, useDisconnectPreset } from './api';
import { connectedProducts, eventGroups, productMark, safeConnectUrl, visibleProducts } from './ecosystem';
import { ProposalsDialog } from './ProposalsDialog';
import { ReportsDialog } from './ReportsDialog';
import { SecretReveal } from './SecretReveal';

/**
 * Productos de Imagina La Web (ecosistema primero, 0.34.0, A14): se conectan desde el producto con su flujo de
 * autorización (sin copiar el token; docs/api-publica.md §8.1). Desde la 0.80.0 cada uno muestra el camino que funciona hoy: la
 * lista de Base, los pasos de Reports y los avisos de Proposals; los que todavía no tienen dónde conectarse no salen. Desde la
 * 0.84.0 van en una lista: la marca, si está conectado y un solo botón; lo demás, en «Más», y los permisos una vez al final.
 */
export function EcosystemTab({ ws, overview }: { ws: string; overview: IntegrationsOverview }) {
    const { t } = useTranslation();
    const [connecting, setConnecting] = useState<EcosystemPreset | null>(null);
    const [leaving, setLeaving] = useState<EcosystemPreset | null>(null);
    const [setup, setSetup] = useState<'report' | 'signals' | null>(null);
    const disconnect = useDisconnectPreset(ws);
    const products = visibleProducts(overview.ecosystem);
    const connected = connectedProducts(products);
    return (
        <>
            <Card className="igr:overflow-hidden">
                <CardHeading
                    title={t('integrations.ecosystem.title')}
                    description={connected > 0 ? t('integrations.ecosystem.summary', { on: connected, total: products.length }) : t('integrations.ecosystem.intro')}
                />
                <ul className={CARD_ROWS}>
                    {products.map((p) => (
                        <ProductRow key={p.key} ws={ws} product={p} hasApi={overview.plan.api} onSetup={setSetup} onConnect={() => setConnecting(p)} onLeave={() => setLeaving(p)} />
                    ))}
                </ul>
                {/* Para quien quiere saberlo antes de conectar: una vez, no en cada producto. */}
                <Fold label={t('integrations.ecosystem.permissions')} className="igr:border-t">
                    <dl className="igr:grid igr:gap-x-8 igr:gap-y-4 igr:px-4 igr:pt-1 igr:pb-5 igr:text-support igr:sm:px-5 igr:md:grid-cols-2 igr:xl:grid-cols-3">
                        {products.map((p) => {
                            const groups = eventGroups(overview.events, p.events);
                            return (
                                <div key={p.key} className="igr:min-w-0">
                                    <dt className="igr:font-medium">{p.name}</dt>
                                    <dd className="igr:mt-1 igr:text-muted-foreground">
                                        <ul className="igr:list-disc igr:space-y-0.5 igr:pl-4">
                                            {p.scopes.map((s) => (
                                                <li key={s}>{t(`integrations.scope.${s.replace(':', '_')}`)}</li>
                                            ))}
                                            {groups.length > 0 ? <li>{t('integrations.ecosystem.listens', { list: groups.map((g) => t(`integrations.groups.${g}`)).join(', ') })}</li> : null}
                                        </ul>
                                    </dd>
                                </div>
                            );
                        })}
                    </dl>
                </Fold>
            </Card>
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

/** Un producto en una fila: su marca, si está conectado, para qué sirve, su último paso y lo siguiente que se puede hacer. */
function ProductRow({
    ws,
    product: p,
    hasApi,
    onSetup,
    onConnect,
    onLeave,
}: {
    ws: string;
    product: EcosystemPreset;
    hasApi: boolean;
    onSetup: (way: 'report' | 'signals') => void;
    onConnect: () => void;
    onLeave: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const mark = productMark(p);
    const url = safeConnectUrl(p.connect_url);
    const way = p.way;
    const linked = (p.connections ?? 0) > 0;
    // Una clave a mano solo sirve si el producto tiene dónde pegarla.
    const byHand = way == null;
    return (
        <li data-testid={`preset-${p.key}`} className="igr:flex igr:gap-3 igr:px-4 igr:py-3.5 igr:sm:px-5">
            <span aria-hidden className={cn('igr:grid igr:size-10 igr:shrink-0 igr:place-items-center igr:rounded-xl igr:text-support igr:font-bold igr:tracking-tight igr:ring-1 igr:ring-inset', ICON_TONE_CLASSES[mark.tone])}>
                {mark.initials}
            </span>
            <div className="igr:flex igr:min-w-0 igr:flex-1 igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-2.5 igr:text-support">
                <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2.5 igr:gap-y-0.5">
                        <h3 className="igr:text-body igr:font-medium">{p.name}</h3>
                        <span className="igr:inline-flex igr:items-center igr:gap-2 igr:text-muted-foreground">
                            <StatusDot tone={p.connected ? 'success' : 'muted'} />
                            {p.connected ? t('integrations.ecosystem.connected') : t('integrations.ecosystem.notConnected')}
                        </span>
                    </div>
                    <p className="igr:text-muted-foreground">{t(`integrations.ecosystem.${p.key}`)}</p>
                    {p.connected ? (
                        <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                            {t('integrations.ecosystem.since', { date: formatDate(p.connected_at ?? p.link?.since, workspace.locale) })}
                            {linked ? ` · ${p.last_used_at ? t('integrations.ecosystem.lastUsed', { when: formatRelative(p.last_used_at, workspace.locale) }) : t('integrations.ecosystem.neverUsed')}` : null}
                        </p>
                    ) : null}
                    <LastStep preset={p} locale={workspace.locale} />
                </div>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                    {way === 'sync' ? (
                        <Button size="sm" variant="outline" asChild>
                            <Link to={`/w/${ws}/integraciones/imagina-base`}>{t(p.connected ? 'integrations.ecosystem.baseSee' : 'integrations.ecosystem.baseSync')}</Link>
                        </Button>
                    ) : way === 'report' || way === 'signals' ? (
                        <Button size="sm" variant="outline" onClick={() => onSetup(way)} disabled={way === 'report' && !hasApi}>
                            {t(way === 'report' ? 'integrations.ecosystem.reportSteps' : p.connected ? 'integrations.ecosystem.signalsEdit' : 'integrations.ecosystem.signalsSetup')}
                        </Button>
                    ) : url !== null && !linked ? (
                        <Button size="sm" variant="outline" asChild>
                            <a href={url} target="_blank" rel="noopener noreferrer" aria-label={t('integrations.ecosystem.connectTitle', { name: p.name })}>
                                {t('integrations.ecosystem.connect')}
                                <ExternalLink aria-hidden />
                            </a>
                        </Button>
                    ) : null}
                    {linked || byHand ? (
                        <MoreMenu size="sm" label={t('integrations.ecosystem.more', { name: p.name })}>
                            {byHand ? (
                                <DropdownMenuItem onSelect={onConnect} disabled={!hasApi}>
                                    <KeyRound aria-hidden />
                                    {p.connected ? t('integrations.ecosystem.newToken') : t('integrations.ecosystem.manual')}
                                </DropdownMenuItem>
                            ) : null}
                            {linked ? (
                                <DropdownMenuItem className="igr:text-destructive igr:[&_svg]:text-destructive" onSelect={onLeave}>
                                    <Unplug aria-hidden />
                                    {t('integrations.ecosystem.disconnect')}
                                </DropdownMenuItem>
                            ) : null}
                        </MoreMenu>
                    ) : null}
                </div>
            </div>
        </li>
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
            <p className="igr:mt-1 igr:flex igr:items-start igr:gap-1.5 igr:text-destructive">
                <TriangleAlert aria-hidden className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" />
                {t('integrations.ecosystem.sync.error', { error: link.detail ?? t('integrations.ecosystem.sync.errorUnknown') })}
            </p>
        );
    }
    return <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t(`integrations.ecosystem.${of}.${link.status}`, { when: formatRelative(link.at, locale), name: link.detail ?? '' })}</p>;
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
                    <DialogTitle>{t('integrations.ecosystem.connectTitle', { name: preset.name })}</DialogTitle>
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
                            connect.mutate({ preset: preset.key, webhook_url: url.trim() === '' ? null : url.trim() });
                        }}
                    >
                        {preset.events.length > 0 && (
                            <Field label={t('integrations.ecosystem.webhookUrl')} hint={t('integrations.ecosystem.webhookUrlHint')} optional>
                                {(field) => <Input {...field} type="url" value={url} onChange={(e) => setUrl(e.target.value)} placeholder="https://" />}
                            </Field>
                        )}
                        <FieldError message={connect.error ? errorMessage(connect.error, t) : undefined} />
                    </form>
                )}
                <DialogFooter>
                    {result ? (
                        <Button onClick={onClose}>{t('integrations.done')}</Button>
                    ) : (
                        <>
                            <Button variant="ghost" onClick={onClose}>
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

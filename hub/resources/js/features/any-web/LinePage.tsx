import { ExternalLink, Trash2, Unplug } from 'lucide-react';
import { type ReactNode, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router';
import { keys, wsPath } from '@/api/queries';
import type { SiteDetail, SitePlatform } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { InlineFold } from '@/components/ui/fold';
import { MoreMenu } from '@/components/ui/more-menu';
import { PageHeader } from '@/components/ui/page-header';
import { PickMenu } from '@/components/ui/pick-menu';
import { TOUCH_LINE } from '@/components/ui/touch';
import { AskWho } from '@/features/connections/AskWho';
import { RemoveSiteDialog } from '@/features/sites/RemoveSite';
import { ProductsCard } from '@/features/product-feed/ProductsCard';
import { SiteHealthBadge } from '@/features/sites/SiteHealth';
import { SiteMark } from '@/features/sites/SiteMark';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { Abilities } from './Abilities';
import { AddressesCard, AddressQuestion } from './Addresses';
import { said, useChangeWeb, useConnectWeb, useRefreshAround } from './api';
import { CheckLine } from './CheckLine';
import { InstallGuide } from './InstallGuide';
import { guideFor, isWordPress, PLATFORMS } from './logic';
import { NextSteps, useWebChat } from './NextSteps';
import { PluginDialog } from './PluginDialog';
import type { WebLine } from './types';

/**
 * La página de una web con la línea de código (0.95.0): cómo está, los pasos si falta o si ya no está, lo que sigue, qué funciona ahí y sus
 * direcciones. No habla de plugins, importaciones ni claves: aquí no hay.
 */
export function LinePage({ site, web, canManage, onRemoved }: { site: SiteDetail; web: WebLine; canManage: boolean; onRemoved: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { state } = web.line;
    const works = state === 'ok';
    const [before] = useState(state);
    const just = works && before !== 'ok';
    const refresh = useRefreshAround(workspace.id);
    const told = useRef(false);
    useEffect(() => {
        if (!just || told.current) return;
        told.current = true;
        refresh();
    }, [just, refresh]);
    const chat = useWebChat(workspace.id);
    const question = web.addresses.find((a) => a.status === 'pending');
    return (
        <>
            <PageHeader
                title={
                    <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-2.5">
                        <SiteMark site={site} />
                        <span className="igr:min-w-0 igr:break-words">{site.name ?? site.host}</span>
                    </span>
                }
                meta={<SiteHealthBadge site={site} />}
                description={
                    // Sin nombre propio, el título ya es la dirección.
                    site.name !== null && site.name !== site.host ? (
                        <a href={site.url} target="_blank" rel="noopener noreferrer" className={cn('igr:inline-flex igr:items-center igr:gap-1 igr:hover:text-foreground', TOUCH_LINE)}>
                            {site.host}
                            <ExternalLink className="igr:size-3.5" aria-hidden />
                        </a>
                    ) : undefined
                }
                actions={canManage ? <Actions site={site} off={state === 'off'} onRemoved={onRemoved} /> : undefined}
            />
            {question ? <AddressQuestion key={question.id} site={site} address={question} canManage={canManage} /> : null}
            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_22rem] igr:lg:items-start">
                <div className="igr:min-w-0 igr:space-y-4">
                    <State site={site} web={web} just={just} back={before === 'off'} canManage={canManage} />
                    {works && (just || (!chat.loading && !chat.on)) ? (
                        <Card className="igr:overflow-hidden">
                            <CardHeading className="igr:grid-cols-1" title={t('anyWeb.done.nextTitle')} />
                            <NextSteps className="igr:border-t" />
                        </Card>
                    ) : null}
                    <ProductsCard site={site} />
                </div>
                <div className="igr:min-w-0 igr:space-y-4">
                    <Platform site={site} canManage={canManage} />
                    <AddressesCard site={site} web={web} canManage={canManage} />
                    {web.reads_consent ? null : (
                        <Callout
                            tone="neutral"
                            title={t('anyWeb.cookies.title')}
                            action={
                                <Button asChild size="sm" variant="outline">
                                    <Link to={`/w/${workspace.id}/consentimiento`}>{t('anyWeb.cookies.link')}</Link>
                                </Button>
                            }
                        >
                            {t('anyWeb.cookies.body')}
                        </Callout>
                    )}
                    <Card>
                        <CardHeading className="igr:grid-cols-1" title={t('anyWeb.page.abilities')} />
                        <Abilities
                            abilities={web}
                            works={t('anyWeb.abilities.yes')}
                            missing={t(isWordPress(site.platform) ? 'anyWeb.abilities.withPlugin' : 'anyWeb.abilities.no')}
                            className="igr:px-4 igr:pb-4 igr:sm:grid-cols-1 igr:sm:px-5 igr:sm:pb-5"
                        />
                    </Card>
                </div>
            </div>
        </>
    );
}

/** Cómo está, y qué hacer si falta, si ya no está o si su web no la deja cargar. */
function State({ site, web, just, back, canManage }: { site: SiteDetail; web: WebLine; just: boolean; /** La acaba de volver a conectar: puede tener el código puesto. */ back: boolean; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const now = useNow();
    const { state, visit_at: visit, html_seen_at: html } = web.line;
    const ago = (iso: string) => formatRelative(iso, workspace.locale, now);
    const heading = (title: string, description: ReactNode) => <CardHeading className="igr:grid-cols-1" title={title} description={description} />;
    const body = (children: ReactNode) => <div className="igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">{children}</div>;
    const guide = canManage ? (
        <InstallGuide site={site} web={web} look={back} />
    ) : (
        <p className="igr:text-support igr:text-muted-foreground">
            <AskWho what="site" />
        </p>
    );
    const fold = canManage ? (
        <InlineFold label={t('anyWeb.page.showCode')} className="igr:mt-4 igr:border-t igr:pt-3">
            <div className="igr:pt-4">
                <InstallGuide site={site} web={web} checks={false} />
            </div>
        </InlineFold>
    ) : null;
    if (state === 'off') return <Off site={site} canManage={canManage} />;
    if (state === 'pending') {
        return (
            <Card>
                {canManage ? heading(t('anyWeb.install.title', { address: site.host }), t('anyWeb.install.body')) : heading(t('sites.health.causes.line_missing.title'), null)}
                {body(guide)}
            </Card>
        );
    }
    if (state === 'gone') {
        return (
            <Card>
                {heading(t('anyWeb.page.gone.title'), `${t('anyWeb.page.gone.body')} ${guideFor(web, site.platform)?.gone ?? ''}`)}
                {body(guide)}
            </Card>
        );
    }
    if (state === 'blocked') {
        return (
            <Card>
                {heading(t('anyWeb.page.blocked.title'), t('anyWeb.page.blocked.body'))}
                {body(
                    <>
                        <CheckLine site={site} last={web.line.check} />
                        {fold}
                    </>,
                )}
            </Card>
        );
    }
    return (
        <Card>
            {just
                ? heading(t('anyWeb.done.title'), t('anyWeb.done.body'))
                : heading(visit !== null ? t('anyWeb.page.status.visit', { when: ago(visit) }) : t('anyWeb.page.status.none'), html !== null ? t('anyWeb.page.status.seen', { when: ago(html) }) : null)}
            {canManage
                ? body(
                      <>
                          <CheckLine site={site} last={just ? null : worthSaying(web)} waiting={false} primary={false} />
                          {fold}
                      </>,
                  )
                : null}
        </Card>
    );
}

/** De lo último que se comprobó, solo lo que hay que arreglar: que funciona ya se dice arriba. */
function worthSaying(web: WebLine) {
    const { check } = web.line;
    return check !== null && check.says.tone === 'warning' ? check : null;
}

function Off({ site, canManage }: { site: SiteDetail; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const connect = useConnectWeb(workspace.id);
    const again = () =>
        connect.mutate(
            { address: site.url, platform: site.platform },
            { onSuccess: () => toast.success(t('anyWeb.page.reconnected')), onError: (e) => toast.error(t('anyWeb.failed'), said(e, t('errors.generic'))) },
        );
    return (
        <Callout
            tone="warning"
            title={t('anyWeb.page.off.title')}
            action={
                canManage ? (
                    <Button size="sm" loading={connect.isPending} onClick={again}>
                        {t('anyWeb.page.reconnect')}
                    </Button>
                ) : undefined
            }
        >
            {t('anyWeb.page.off.body')}
        </Callout>
    );
}

/** Con qué está hecha: de eso salen los pasos. En un WordPress, el paso al plugin. */
function Platform({ site, canManage }: { site: SiteDetail; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const change = useChangeWeb(workspace.id, site.id);
    const [plugin, setPlugin] = useState(false);
    const pick = (platform: string) =>
        change.mutate(
            { platform: platform as SitePlatform },
            { onSuccess: () => toast.success(t('anyWeb.page.platformChanged')), onError: (e) => toast.error(t('anyWeb.failed'), said(e, t('errors.generic'))) },
        );
    return (
        <Card>
            <CardHeading className="igr:grid-cols-1" title={t('anyWeb.page.about')} />
            <div className="igr:space-y-4 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                <PickMenu
                    label={t('anyWeb.page.platform')}
                    value={change.isPending ? (change.variables.platform ?? site.platform) : site.platform}
                    options={PLATFORMS.map((p) => ({ value: p, label: t(`anyWeb.names.${p}`) }))}
                    disabled={!canManage}
                    onPick={pick}
                />
                {isWordPress(site.platform) && canManage ? (
                    <>
                        <Button size="sm" variant="outline" onClick={() => setPlugin(true)}>
                            {t('anyWeb.plugin.switch')}
                        </Button>
                        <PluginDialog site={site} open={plugin} onOpenChange={setPlugin} />
                    </>
                ) : null}
            </div>
        </Card>
    );
}

function Actions({ site, off, onRemoved }: { site: SiteDetail; off: boolean; onRemoved: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const [asking, setAsking] = useState<'disconnect' | 'remove' | null>(null);
    const disconnect = useMutation({
        mutationFn: () => api.post(`${wsPath(workspace.id)}/sites/${encodeURIComponent(site.id)}/disconnect`),
        onSuccess: () => {
            setAsking(null);
            toast.success(t('anyWeb.page.disconnected', { address: site.host }));
            void qc.invalidateQueries({ queryKey: keys.sites(workspace.id) });
        },
        onError: (e) => toast.error(t('anyWeb.failed'), said(e, t('errors.generic'))),
    });
    const danger = 'igr:text-destructive igr:[&_svg]:text-destructive-icon';
    return (
        <>
            <MoreMenu label={t('sites.actions.title')}>
                {off ? null : (
                    <DropdownMenuItem onSelect={() => setAsking('disconnect')} className={danger}>
                        <Unplug aria-hidden />
                        {t('sites.actions.disconnect')}
                    </DropdownMenuItem>
                )}
                <DropdownMenuItem onSelect={() => setAsking('remove')} className={danger}>
                    <Trash2 aria-hidden />
                    {t('anyWeb.page.remove')}
                </DropdownMenuItem>
            </MoreMenu>
            <ConfirmDialog
                open={asking === 'disconnect'}
                onOpenChange={(open) => setAsking(open ? 'disconnect' : null)}
                title={t('anyWeb.page.disconnectTitle', { address: site.host })}
                description={t('anyWeb.page.disconnectBody')}
                confirmLabel={t('sites.actions.disconnect')}
                tone="danger"
                loading={disconnect.isPending}
                onConfirm={() => disconnect.mutate()}
            />
            <RemoveSiteDialog workspaceId={workspace.id} site={site} open={asking === 'remove'} onOpenChange={(open) => setAsking(open ? 'remove' : null)} onRemoved={onRemoved} locale={workspace.locale} />
        </>
    );
}

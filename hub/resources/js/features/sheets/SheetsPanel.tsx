import { ExternalLink, LogIn, Plus, Unplug } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import type { ProviderInfo } from '@/features/connections/api';
import { ProviderUnavailable } from '@/features/connections/ProviderParts';
import { Allows, SheetSection } from '@/features/connections/Sheets';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { sheetMessage, type SheetsOverview, useConnectSheets, useDisconnectSheets, useSheets } from './api';
import { dropDraft, readDraft, type SheetExport, useSheetExports } from './exports';
import { SaveToSheetDialog } from './SaveToSheetDialog';
import { SheetRow } from './SheetRow';

/**
 * La tarjeta de Google Sheets en Conexiones (0.90.0, docs/diseno/conexiones-abiertas.md §2): la cuenta, lo que se guarda en cada hoja y
 * cómo va. Al volver de Google sigue lo que se estaba armando (`readDraft`). `highlight` es la hoja que trae el enlace de un aviso.
 */
export function SheetsPanel({ google, highlight }: { google: ProviderInfo | undefined; highlight: string | null }) {
    const { workspace } = useWorkspace();
    const overview = useSheets(workspace.id);
    if (blockedByError(overview)) return <ErrorState error={overview.error} onRetry={() => void overview.refetch()} />;
    if (overview.data === undefined) return <Skeleton className="igr:h-40 igr:w-full" />;
    // Sin los datos de Google en la plataforma no hay nada que conectar; a quien la administra se le dice dónde ponerlos.
    if (!overview.data.configured && overview.data.status === 'none') return google ? <ProviderUnavailable info={google} /> : null;
    return (
        <>
            <StaleLine query={overview} />
            <Panel overview={overview.data} highlight={highlight} />
        </>
    );
}

function Panel({ overview, highlight }: { overview: SheetsOverview; highlight: string | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const saved = useSheetExports(workspace.id);
    const connect = useConnect();
    const [draft, setDraft] = useState(() => (overview.connected ? readDraft(workspace.id) : null));
    const [saving, setSaving] = useState(draft !== null);
    const [left, setLeft] = useState<{ codes: string[]; url: string } | null>(null);
    const active = overview.status === 'active';
    // Nunca se ha usado: primero, para qué sirve. Después, aunque se desconecte, primero lo que se guarda.
    const first = overview.status === 'none' && overview.files.length === 0;
    const sheets = saved.data?.data ?? [];
    const max = saved.data?.max ?? 0;
    const full = max > 0 && sheets.length >= max;
    const start = () => {
        setDraft(null);
        setSaving(true);
    };
    const stopped = (sheet: SheetExport, codes: string[]) => {
        if (codes.length > 0) setLeft({ codes, url: sheet.url });
        else toast.success(t('sheets.panel.stop.done', { what: sheet.what }));
    };

    return (
        <>
            {first ? (
                <SheetSection title={t('connections.hub.sheet.allows')}>
                    <Allows card="sheets" />
                    <div className="igr:flex igr:flex-wrap igr:gap-2 igr:pt-1">
                        <Button type="button" onClick={connect.open} loading={connect.opening}>
                            {connect.opening ? null : <LogIn aria-hidden />}
                            {t('sheets.save.connect')}
                        </Button>
                        <Button type="button" variant="outline" onClick={start} aria-haspopup="dialog">
                            {t('sheets.panel.preview')}
                        </Button>
                    </div>
                    <p className="igr:text-support igr:text-muted-foreground">{t('sheets.panel.scope')}</p>
                </SheetSection>
            ) : null}
            {!first && !active ? (
                <Callout
                    tone="warning"
                    title={t(`sheets.panel.again.${overview.status === 'none' ? 'none' : 'expired'}`)}
                    className="igr:my-5"
                    action={
                        <Button type="button" size="sm" onClick={connect.open} loading={connect.opening}>
                            {connect.opening ? null : <LogIn aria-hidden />}
                            {t('sheets.panel.fix.connect')}
                        </Button>
                    }
                >
                    {t('sheets.panel.again.body')}
                </Callout>
            ) : null}
            {!first ? (
                <SheetSection
                    title={t('sheets.panel.saved')}
                    action={
                        // Con varias hojas, arriba: al final de la lista parecería parte de la última.
                        sheets.length > 0 && !full ? (
                            <Button type="button" size="sm" variant="outline" onClick={start} aria-haspopup="dialog">
                                <Plus aria-hidden />
                                {t('sheets.panel.another')}
                            </Button>
                        ) : undefined
                    }
                >
                    <StaleLine query={saved} />
                    {blockedByError(saved) ? (
                        <ErrorState error={saved.error} onRetry={() => void saved.refetch()} />
                    ) : saved.data === undefined ? (
                        <Skeleton className="igr:h-28 igr:w-full" />
                    ) : (
                        <>
                            {sheets.length > 0 ? (
                                <ul className="igr:divide-y igr:divide-border/70">
                                    {sheets.map((sheet) => (
                                        <SheetRow key={sheet.id} sheet={sheet} overview={overview} highlighted={sheet.id === highlight} onStopped={stopped} />
                                    ))}
                                </ul>
                            ) : (
                                <p className="igr:text-support igr:text-muted-foreground">{t('sheets.panel.empty')}</p>
                            )}
                            {full ? <p className="igr:text-support igr:text-muted-foreground">{t('sheets.panel.full', { count: max })}</p> : null}
                            {sheets.length === 0 ? (
                                <Button type="button" variant={active ? 'default' : 'outline'} onClick={start} aria-haspopup="dialog">
                                    <Plus aria-hidden />
                                    {t('sheets.save.open')}
                                </Button>
                            ) : null}
                        </>
                    )}
                </SheetSection>
            ) : null}
            {overview.status !== 'none' ? <Account overview={overview} /> : null}
            <SaveToSheetDialog
                open={saving}
                draft={draft}
                onOpenChange={(open) => {
                    setSaving(open);
                    // Lo que se cerró sin terminar no vuelve a abrirse solo.
                    if (!open) dropDraft(workspace.id);
                }}
            />
            <LeftBehind left={left} onClose={() => setLeft(null)} />
        </>
    );
}

/** Abre la página de Google para conectar la cuenta, o para cambiarla. */
function useConnect(): { open: () => void; opening: boolean } {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const connect = useConnectSheets(workspace.id);
    return { open: () => connect.mutate(undefined, { onError: (e) => toast.error(t('connections.toast.startError'), sheetMessage(e)) }), opening: connect.isPending };
}

/** Con qué cuenta se guarda, y qué pasa al cambiarla o desconectarla. */
function Account({ overview }: { overview: SheetsOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const disconnect = useDisconnectSheets(workspace.id);
    const change = useConnect();
    const [asking, setAsking] = useState<'change' | 'disconnect' | null>(null);
    const { exports, actions } = overview.uses;
    const close = (open: boolean) => (open ? undefined : setAsking(null));
    const stops = [exports > 0 ? t('sheets.panel.account.stopsExports', { count: exports }) : null, actions > 0 ? t('sheets.panel.account.stopsActions', { count: actions }) : null].filter(Boolean);
    return (
        <SheetSection title={t('sheets.panel.account.title')}>
            <div>
                <p className="igr:text-body igr:font-medium igr:break-words">{overview.account ?? t('sheets.panel.account.unnamed')}</p>
                <p className="igr:text-support igr:text-muted-foreground">{t('sheets.panel.scope')}</p>
            </div>
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                <Button type="button" size="sm" variant="outline" loading={change.opening} onClick={() => (exports > 0 ? setAsking('change') : change.open())}>
                    {t('sheets.panel.account.change')}
                </Button>
                <Button type="button" size="sm" variant="ghost" onClick={() => setAsking('disconnect')}>
                    <Unplug aria-hidden />
                    {t('connections.actions.disconnect')}
                </Button>
            </div>
            <ConfirmDialog
                open={asking === 'change'}
                onOpenChange={close}
                title={t('sheets.panel.account.changeTitle')}
                description={t('sheets.panel.account.changeBody')}
                confirmLabel={t('sheets.panel.account.change')}
                loading={change.opening}
                onConfirm={change.open}
            />
            <ConfirmDialog
                open={asking === 'disconnect'}
                onOpenChange={close}
                title={t('sheets.panel.account.disconnectTitle')}
                description={[...stops, t('sheets.panel.account.disconnectBody')].join(' ')}
                confirmLabel={t('connections.actions.disconnect')}
                tone="danger"
                loading={disconnect.isPending}
                onConfirm={() =>
                    disconnect.mutate(undefined, {
                        onSuccess: () => {
                            setAsking(null);
                            toast.success(t('connections.toast.disconnected'));
                        },
                        onError: (e) => toast.error(t('sheets.panel.failed'), sheetMessage(e)),
                    })
                }
            />
        </SheetSection>
    );
}

/** Filas de personas que pidieron borrar sus datos y Google no dejó quitar: se dice cuáles son, porque ya nadie más va a tocar esa hoja. */
function LeftBehind({ left, onClose }: { left: { codes: string[]; url: string } | null; onClose: () => void }) {
    const { t } = useTranslation();
    return (
        <Dialog open={left !== null} onOpenChange={(open) => (open ? undefined : onClose())}>
            <DialogContent className="igr:max-w-md" role="alertdialog">
                <DialogHeader>
                    <DialogTitle>{t('sheets.panel.left.title')}</DialogTitle>
                    <DialogDescription>{t('sheets.panel.left.description')}</DialogDescription>
                </DialogHeader>
                <p className="igr:text-support igr:font-medium igr:break-words igr:select-all">{left?.codes.join(', ')}</p>
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.close')}
                    </Button>
                    <Button asChild>
                        <a href={left?.url} target="_blank" rel="noopener noreferrer">
                            <ExternalLink aria-hidden />
                            {t('sheets.open')}
                        </a>
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

import { ArrowLeft, ArrowRight, ChevronRight } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { NoAccess } from '@/app/NoAccess';
import { lockResolution } from '@/components/layout/LockedPage';
import type { NavLock } from '@/components/layout/nav';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROW_LINK, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { dropUnsaved, leaveFor } from '@/lib/unsaved';
import { blockedByError } from '@/lib/staleQuery';
import { useKits } from './api';
import { kitIcon } from './icons';
import { KitFlow, type KitFrameProps } from './KitFlow';
import { KitSearch } from './KitSearch';
import { closest, searchKits, suggestedKit } from './logic';
import type { KitOption } from './types';
import { useLockAt } from './usePlaces';

/** Cada pantalla del recorrido dentro de la página: al cambiar, arriba del todo y el foco en su título. */
function Frame({ title, description, onBack, onNext, nextLabel, busy = false, footerNote, children }: KitFrameProps) {
    const { t } = useTranslation();
    const top = useRef<HTMLDivElement>(null);
    useEffect(() => {
        document.getElementById('igr-main')?.scrollTo({ top: 0 });
        top.current?.focus({ preventScroll: true });
    }, []);
    return (
        <div ref={top} tabIndex={-1} className="igr:max-w-3xl igr:outline-none">
            <PageHeader title={title} description={description} />
            {children}
            {onBack || onNext ? (
                <footer className="igr:mt-6 igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                    {onBack ? (
                        <Button variant="ghost" onClick={onBack} disabled={busy}>
                            <ArrowLeft aria-hidden />
                            {t('kits.page.back')}
                        </Button>
                    ) : null}
                    {footerNote ? <span className="igr:text-caption igr:text-muted-foreground igr:max-sm:hidden">{footerNote}</span> : null}
                    {onNext ? (
                        <Button size="lg" onClick={onNext} loading={busy} className="igr:ml-auto igr:max-sm:grow">
                            {nextLabel}
                            <ArrowRight aria-hidden />
                        </Button>
                    ) : null}
                </footer>
            ) : null}
        </div>
    );
}

/** Una fila por oficio, con para quién es. `wide`: en dos columnas donde quepan, para los que no son de su tipo de negocio. */
function KitRows({ title, kits, applied, suggested, wide = false }: { title: string; kits: KitOption[]; applied: string | null; suggested: string | null; wide?: boolean }) {
    const { t } = useTranslation();
    if (kits.length === 0) return null;
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={title} />
            <ul className={wide ? 'igr:sm:grid igr:sm:grid-cols-2' : CARD_ROWS}>
                {kits.map((kit) => (
                    <li key={kit.key} className={cn(wide && 'igr:border-t igr:sm:even:border-l')}>
                        <Link to={`?oficio=${encodeURIComponent(kit.key)}`} className={cn(CARD_ROW, CARD_ROW_LINK, wide && 'igr:h-full')}>
                            <IconTile icon={kitIcon(kit.icon)} />
                            <span className="igr:min-w-0 igr:flex-1">
                                <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:text-support igr:font-semibold igr:text-foreground">
                                    {kit.name}
                                    {kit.key === applied ? <Badge variant="success">{t('kits.pick.applied')}</Badge> : kit.key === suggested ? <Badge variant="brand">{t('kits.pick.suggested')}</Badge> : null}
                                </span>
                                <span className="igr:mt-0.5 igr:block igr:text-support igr:text-muted-foreground">{kit.examples}</span>
                            </span>
                            <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                        </Link>
                    </li>
                ))}
            </ul>
        </Card>
    );
}

const STUDIO = 'bandeja/agente?seccion=conocimiento&parte=instrucciones';

/** El último botón: el agente si ya se puede abrir; sin un canal, conectarlo; y sin agente en el plan, de vuelta a «Tu negocio». */
function finishAt(lock: NavLock | null): { to: string; labelKey: string } {
    if (lock === null) return { to: STUDIO, labelKey: 'kits.done.studio' };
    return lock.kind === 'channel' ? lockResolution(lock) : { to: 'ajustes#oficio', labelKey: 'kits.done.close' };
}

/** Configuración → Tu negocio → «Dejar todo listo para mi oficio» (0.89.0): el buscador, los de su tipo de negocio, los demás y, con `?oficio=`, su recorrido. */
export function KitPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const [params, setParams] = useSearchParams();
    const canManage = useCan('manageWorkspace');
    const kits = useKits(workspace.id, canManage);
    const base = `/w/${workspace.id}`;
    const kit = params.get('oficio');
    const [query, setQuery] = useState('');
    const end = finishAt(useLockAt(base)(STUDIO));
    if (!canManage) return <NoAccess />;
    if (kit !== null) {
        return (
            <KitFlow
                key={kit}
                kit={kit}
                start={params.get('paso') === 'datos' ? 'blanks' : 'review'}
                base={base}
                frame={({ view, ...frame }) => <Frame key={view} view={view} {...frame} />}
                onBack={() => leaveFor(() => { dropUnsaved(); setParams({}); })}
                onFinish={() => void navigate(`${base}/${end.to}`)}
                finishLabel={t(end.labelKey)}
            />
        );
    }
    const all = kits.data?.kits ?? [];
    const mine = all.filter((k) => k.fits).sort(closest);
    const found = searchKits(all, query);
    const applied = kits.data?.applied?.kit ?? null;
    const suggested = applied === null ? suggestedKit(mine) : null;
    return (
        <div className="igr:max-w-3xl">
            <PageHeader title={t('kits.page.title')} description={t('kits.page.description')} />
            <StaleLine query={kits} />
            {blockedByError(kits) ? (
                <ErrorState error={kits.error} onRetry={() => void kits.refetch()} />
            ) : kits.isPending ? (
                <Skeleton className="igr:h-72 igr:rounded-xl" />
            ) : (
                <div className="igr:space-y-5">
                    <KitSearch value={query} onChange={setQuery} found={found?.length ?? null} />
                    {found?.length ? (
                        <KitRows title={t('kits.search.results', { count: found.length })} kits={found} applied={applied} suggested={suggested} />
                    ) : (
                        <>
                            <KitRows title={t('kits.page.mine')} kits={mine} applied={applied} suggested={suggested} />
                            <KitRows title={t(mine.length > 0 ? 'kits.page.others' : 'kits.page.all')} kits={all.filter((k) => !k.fits)} applied={applied} suggested={null} wide />
                        </>
                    )}
                </div>
            )}
        </div>
    );
}

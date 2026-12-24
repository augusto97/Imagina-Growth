import { CircleCheck, Hourglass, MoreHorizontal } from 'lucide-react';
import { useEffect, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation, useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { WHOLE_LIST } from '@/features/brief/api';
import { PointRow } from '@/features/brief/PointRow';
import { type BriefPoint, DISMISS_REASONS, type DismissReason } from '@/features/brief/types';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatPercent } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useDismissToday } from './api';
import type { Home } from './types';

/*
 * «Para hoy» (0.89.0, docs/diseno/se-mantiene-solo.md §2.1): tres puntos como mucho, ya en orden, cada uno con lo que pasa, por qué importa y un
 * botón que abre el arreglo listo. Son los mismos del resumen de la mañana y de «Pregúntale a la IA». Un punto se quita con su motivo, sin
 * preguntar: sale de la lista y el aviso dice cuándo vuelve y trae «Deshacer»; lo que está fallando no se quita. Sin nada por arreglar, una
 * línea de cómo fue ayer; y a un negocio nuevo, que todavía no tiene un ayer, lo que sigue se lo dice la tarjeta de su configuración.
 */

/** Quitar un punto: «Más tarde», «Ya lo hice» o «No me interesa». */
function DismissMenu({ point, onDismiss }: { point: BriefPoint; onDismiss: (point: BriefPoint, reason: DismissReason) => void }) {
    const { t } = useTranslation();
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="ghost" size="icon" className="igr:-mt-1 igr:-mr-1.5 igr:size-7 igr:shrink-0 igr:text-muted-foreground igr:@2xl:mt-0" aria-label={t('brief.dismiss.label', { title: point.title })}>
                    <MoreHorizontal aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                {DISMISS_REASONS.map((reason) => (
                    <DropdownMenuItem key={reason} onSelect={() => onDismiss(point, reason)}>
                        {t(`brief.dismiss.${reason}`)}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Los días que faltan para que vuelva. */
function daysUntil(until: string): number {
    return Math.max(1, Math.round((new Date(until).getTime() - Date.now()) / 86_400_000));
}

/**
 * La lista, plegada o entera. Quien toca «Ver los otros 2» en «Pregúntale a la IA» llega con el ancla: `Arrival` la deja a la vista, queda abierta
 * y el ancla se quita de la dirección. Si se quedara, al cerrar un arreglo el navegador bajaría otra vez al comienzo de la lista.
 */
function useWholeList() {
    const { pathname, search, hash } = useLocation();
    const navigate = useNavigate();
    const asked = hash === `#${WHOLE_LIST}`;
    const [all, setAll] = useState(asked);
    if (asked && !all) setAll(true);
    useEffect(() => {
        if (!asked) return;
        // Un paso después de pintarla: `Arrival` baja hasta ella apenas aparece.
        const timer = window.setTimeout(() => void navigate({ pathname, search }, { replace: true }), 0);
        return () => window.clearTimeout(timer);
    }, [asked, navigate, pathname, search]);
    return [all, setAll] as const;
}

export function ForToday({ home, base, className }: { home: Pick<Home, 'today' | 'setup'>; base: string; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { dismiss, undo } = useDismissToday(workspace.id);
    const [all, setAll] = useWholeList();
    const list = useId();
    const { points, more, quiet, importing } = home.today;
    if (points.length === 0 && importing === null && home.setup.visible && !quiet?.text) {
        return null;
    }
    const onDismiss = (point: BriefPoint, reason: DismissReason) =>
        dismiss.mutate(
            { point, reason },
            {
                onSuccess: ({ until }) => toast.undo(t(`brief.dismiss.gone.${reason}`, { count: daysUntil(until) }), t('common.undo'), () => undo.mutate(point)),
                onError: () => toast.error(t('brief.dismiss.failed')),
            },
        );
    return (
        <Card id={WHOLE_LIST} className={cn('igr:@container igr:flex igr:scroll-mt-4 igr:flex-col igr:overflow-hidden', className)}>
            <CardHeading className="igr:pb-3 igr:sm:pb-3" title={t('brief.title')} />
            {points.length === 0 ? (
                <div className="igr:flex igr:flex-1 igr:items-center igr:gap-3.5 igr:border-t igr:px-4 igr:py-5 igr:sm:px-5">
                    <span className="igr:flex igr:size-9 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-success-soft igr:text-success-icon">
                        <CircleCheck className="igr:size-4.5" aria-hidden />
                    </span>
                    <div className="igr:min-w-0">
                        <p className="igr:text-body igr:font-medium igr:text-foreground">{t('brief.empty')}</p>
                        <p className="igr:text-support igr:text-pretty igr:text-muted-foreground">{quiet?.text ? quiet.text : t('brief.emptyHelp')}</p>
                    </div>
                </div>
            ) : (
                <ul id={list} className={CARD_ROWS}>
                    {(all ? [...points, ...more] : points).map((point, i) => (
                        <PointRow key={point.key} point={point} base={base} lead={i === 0} menu={point.dismissible ? <DismissMenu point={point} onDismiss={onDismiss} /> : null} />
                    ))}
                </ul>
            )}
            {points.length > 0 && more.length > 0 ? (
                <div className="igr:border-t igr:px-2 igr:py-1.5">
                    <Button variant="ghost" size="sm" className="igr:w-full igr:text-muted-foreground" aria-expanded={all} aria-controls={list} onClick={() => setAll(!all)}>
                        {all ? t('brief.less') : t('brief.more', { count: more.length })}
                    </Button>
                </div>
            ) : null}
            {importing === null ? null : (
                <div className={cn(CARD_ROW, 'igr:border-t igr:text-support igr:text-muted-foreground')}>
                    <Hourglass className="igr:size-4 igr:shrink-0" aria-hidden />
                    <p className="igr:min-w-0 igr:flex-1">{t('brief.importing', { pct: formatPercent(importing.progress / 100, workspace.locale, 0) })}</p>
                    <Link to={`${base}/${importing.to}`} className="igr:shrink-0 igr:font-medium igr:text-primary igr:underline-offset-2 igr:hover:underline">
                        {t('brief.importingLink')}
                    </Link>
                </div>
            )}
        </Card>
    );
}

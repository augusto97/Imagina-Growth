import { ChevronDown, CircleAlert, CircleCheck, Clock } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { metaOf } from '../catalog';
import type { GraphNode } from '../types';

interface Props {
    issues: Record<string, string[]>;
    nodes: GraphNode[];
    /** Lo único que falta es que Meta apruebe sus mensajes (0.84.0): no hay nada que corregir. */
    waits?: boolean;
    /** Hay algo por publicar: sin cambios, no dice «Listo para publicar» (0.84.0). */
    ready?: boolean;
    onFocus: (nodeId: string) => void;
}

/**
 * Validación en la barra: «Listo para publicar» o cuántos pendientes hay. Con pendientes abre la
 * lista con el motivo de cada uno y lleva al paso. En una en blanco guía en vez de regañar (0.84.0): qué va primero.
 */
export function IssuesMenu({ issues, nodes, waits = false, ready = true, onFocus }: Props) {
    const { t } = useTranslation();
    const count = Object.values(issues).reduce((acc, list) => acc + list.length, 0);
    if (nodes.length <= 1) {
        const start = nodes[0]?.id ?? 'trigger';
        return (issues[start] ?? []).length > 0 ? (
            <button type="button" className="igr:shrink-0 igr:rounded-md igr:px-2 igr:py-1 igr:text-caption igr:font-medium igr:text-primary igr:hover:underline" onClick={() => onFocus(start)}>
                {t('flows.canvas.firstStart')}
            </button>
        ) : (
            <span className="igr:shrink-0 igr:px-1 igr:text-caption igr:text-muted-foreground">{t('flows.canvas.firstStep')}</span>
        );
    }
    if (waits) {
        return (
            <span className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground" title={t('flows.library.waitingHint')}>
                <Clock className="igr:size-3.5" aria-hidden />
                {t('flows.activate.inReview')}
            </span>
        );
    }
    if (count === 0 && !ready) {
        return null;
    }
    if (count === 0) {
        return (
            // En una barra angosta (tableta) solo el ícono: el nombre del flujo necesita el espacio.
            <span className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1 igr:text-caption igr:text-success" title={t('flows.builder.noIssues')}>
                <CircleCheck className="igr:size-3.5" aria-hidden />
                <span className="igr:sr-only igr:@4xl:not-sr-only">{t('flows.builder.noIssues')}</span>
            </span>
        );
    }
    const byId = new Map(nodes.map((n) => [n.id, n]));
    const entries = Object.entries(issues).filter(([, list]) => list.length > 0);
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button
                    type="button"
                    className="igr:inline-flex igr:h-7 igr:shrink-0 igr:items-center igr:gap-1 igr:rounded-md igr:px-2 igr:text-caption igr:font-medium igr:text-destructive igr:hover:bg-destructive-soft igr:data-[state=open]:bg-destructive/10"
                >
                    <CircleAlert className="igr:size-3.5" aria-hidden />
                    {t('flows.builder.issues', { count })}
                    <ChevronDown className="igr:size-3.5" aria-hidden />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="igr:max-h-[60vh] igr:w-80 igr:overflow-y-auto">
                <DropdownMenuLabel>{t('flows.canvas.issuesHelp')}</DropdownMenuLabel>
                <DropdownMenuSeparator />
                {entries.map(([id, list]) => {
                    const node = byId.get(id);
                    const Icon = node ? metaOf(node.type).icon : CircleAlert;
                    const name = id === '' ? t('flows.canvas.wholeFlow') : node ? t(`flows.nodes.${node.type}`, { defaultValue: node.type }) : t('flows.canvas.deletedStep');
                    return (
                        <DropdownMenuItem key={id || 'graph'} disabled={id !== '' && !node} onSelect={() => onFocus(id === '' ? 'trigger' : id)} className="igr:items-start">
                            <Icon aria-hidden className="igr:mt-0.5" />
                            <span className="igr:min-w-0 igr:flex-1">
                                <span className="igr:block igr:font-medium">{name}</span>
                                {list.map((m) => (
                                    <span key={m} className="igr:block igr:text-caption igr:text-destructive">
                                        {m}
                                    </span>
                                ))}
                            </span>
                        </DropdownMenuItem>
                    );
                })}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

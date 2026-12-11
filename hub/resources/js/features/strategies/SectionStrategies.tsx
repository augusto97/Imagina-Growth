import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { IconTile } from '@/components/ui/icon-tile';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { sectionSuggestions, useDismissSectionStrategy, useSectionStrategies } from './api';
import { strategyStyle } from './presentation';
import { preloadShowcase } from './showcase/lazy';
import { StrategySheet } from './StrategySheet';
import type { SectionStrategy, StrategySection } from './types';

/*
 * Estrategias sugeridas por sección (0.20.0, investigación de competencia #13; docs/diseno/enfoque-v3.md §2.2): en
 * Conversaciones y Clientes, una franja discreta con 1 o 2 tarjetas compactas de la estrategia que más ayuda ahí y lo
 * que hay en juego con los datos del negocio. «Activar» abre la hoja de la estrategia sin salir de la página; «Ahora no»
 * la deja de mostrar 30 días a esta persona (lo guarda el servidor) con «Deshacer».
 *
 * Qué se sugiere lo decide el hub (`App\Domain\Strategies\Queries\SectionStrategies`): sin las prendidas, las de «Para
 * hoy» ni las descartadas. Aquí solo se quitan las que la persona no puede activar y la que ya propone «Empieza por
 * aquí». Si no queda ninguna, no se pinta nada (lo que no se usa no aparece).
 *
 * Desde la 0.34.0 (revisión de módulos M8) también en Automatizaciones, debajo de la lista: hasta tres (recuperar ventas,
 * que vuelvan a comprar y cuidar al cliente), en columnas con los botones abajo.
 */
export function SectionStrategies({
    section,
    sectionName,
    nextTo,
    max = 2,
    title,
    className = 'igr:mb-8',
}: {
    section: StrategySection;
    sectionName: string;
    nextTo: string | null;
    /** Cuántas como máximo; con 3 van en tres columnas. */
    max?: number;
    title?: string;
    className?: string;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const allowed = workspace.abilities.includes('manageMarketing');
    const query = useSectionStrategies(workspace.id, section, allowed);
    const { dismiss, undo } = useDismissSectionStrategy(workspace.id, section);
    const [open, setOpen] = useState<SectionStrategy | null>(null);
    const items = allowed && query.data ? sectionSuggestions(query.data.data, workspace.abilities, nextTo, max) : [];
    const stacked = max >= 3;

    const later = (strategy: SectionStrategy) =>
        dismiss.mutate(strategy.key, {
            onSuccess: () => toast.undo(t('strategySteps.section.dismissed'), t('strategySteps.section.undo'), () => undo.mutate(strategy.key)),
        });

    // La hoja va siempre en el mismo lugar: al activar, la estrategia sale de la lista y la hoja sigue abierta con su «Listo».
    return (
        <>
            {items.length > 0 ? (
                <section aria-label={t('strategySteps.section.label', { section: sectionName })} className={className}>
                    <h2 className="igr:mb-2 igr:text-caption igr:font-semibold igr:tracking-wide igr:text-muted-foreground igr:uppercase">{title ?? t('strategySteps.section.title')}</h2>
                    <ul className={stacked ? 'igr:grid igr:gap-3 igr:md:grid-cols-3' : 'igr:grid igr:gap-3 igr:lg:grid-cols-2'}>
                        {items.map((strategy) => (
                            <SuggestionCard key={strategy.key} strategy={strategy} stacked={stacked} onActivate={() => setOpen(strategy)} onLater={() => later(strategy)} />
                        ))}
                    </ul>
                </section>
            ) : null}
            {open ? (
                <StrategySheet
                    strategyKey={open.key}
                    summary={open}
                    open
                    onOpenChange={(next) => {
                        if (!next) setOpen(null);
                    }}
                    base={`/w/${workspace.id}`}
                />
            ) : null}
        </>
    );
}

/** Una tarjeta compacta: para qué sirve en esta sección, el nombre, lo que hay en juego (o su promesa) y los dos botones. */
function SuggestionCard({ strategy, stacked, onActivate, onLater }: { strategy: SectionStrategy; stacked: boolean; onActivate: () => void; onLater: () => void }) {
    const { t } = useTranslation();
    const { icon, tone } = strategyStyle(strategy);
    const effect = strategy.potential?.summary ?? strategy.promise;
    return (
        <li
            className={cn(
                'igr:flex igr:min-w-0 igr:flex-col igr:gap-3 igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs',
                !stacked && 'igr:sm:flex-row igr:sm:items-center',
            )}
        >
            <div className="igr:flex igr:min-w-0 igr:flex-1 igr:items-start igr:gap-3">
                <IconTile icon={icon} tone={tone} size="sm" className="igr:mt-0.5" />
                <div className="igr:min-w-0">
                    <p className="igr:text-caption igr:text-muted-foreground">{t(`strategySteps.section.slot.${strategy.slot}`)}</p>
                    <h3 className="igr:text-support igr:font-semibold igr:text-foreground">{strategy.name}</h3>
                    <p className="igr:mt-0.5 igr:line-clamp-2 igr:text-caption igr:text-muted-foreground">{effect}</p>
                </div>
            </div>
            <div className={cn('igr:flex igr:shrink-0 igr:items-center igr:gap-2 igr:pl-10', stacked ? 'igr:mt-auto igr:justify-end' : 'igr:sm:pl-0')}>
                <Button size="sm" variant="ghost" onClick={onLater} aria-label={t('strategySteps.section.laterLabel', { name: strategy.name })}>
                    {t('strategySteps.section.later')}
                </Button>
                {/* La hoja abre con la vista previa de lo que pone a funcionar: se baja antes, al acercarse. */}
                <Button size="sm" variant="outline" onClick={onActivate} onPointerEnter={preloadShowcase} onFocus={preloadShowcase}>
                    {t('strategySteps.section.activate')}
                </Button>
            </div>
        </li>
    );
}

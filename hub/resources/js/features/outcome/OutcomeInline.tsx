import { useId } from 'react';
import { OutcomeQuestions } from './OutcomeQuestions';
import type { OutcomeAsk } from './types';

/** «¿Cómo te fue?» debajo de la tarea que se acaba de marcar (0.92.0): en la ficha de una venta, donde la ventana de la esquina quedaría detrás. */
export function OutcomeInline({ ask, onClose }: { ask: OutcomeAsk; onClose: () => void }) {
    const titleId = useId();
    return (
        <section
            aria-labelledby={titleId}
            onKeyDown={(e) => {
                if (e.key !== 'Escape' || e.defaultPrevented) return;
                // Cierra la pregunta, no la ficha.
                e.stopPropagation();
                onClose();
            }}
            className="igr:mb-3 igr:rounded-lg igr:bg-muted/50 igr:p-3"
        >
            <OutcomeQuestions ask={ask} titleId={titleId} onClose={onClose} />
        </section>
    );
}

import { type ReactNode, useId } from 'react';
import { Checkbox } from '@/components/ui/input';

/**
 * Algo más que se decide dentro de una confirmación (0.87.0): la casilla con su nombre y, debajo, lo que va a pasar según esté encendida o
 * no. Se toca en toda la línea; el lector de pantalla lee el nombre y después lo que pasa.
 */
export function CheckLine({ checked, onChange, title, help }: { checked: boolean; onChange: (checked: boolean) => void; title: ReactNode; help?: ReactNode }) {
    const id = useId();
    return (
        <label className="igr:flex igr:cursor-pointer igr:items-start igr:gap-3 igr:rounded-lg igr:bg-muted/60 igr:p-3 igr:text-support">
            <Checkbox className="igr:mt-0.5" checked={checked} onChange={(e) => onChange(e.target.checked)} aria-labelledby={`${id}-title`} aria-describedby={help ? `${id}-help` : undefined} />
            <span className="igr:min-w-0">
                <span id={`${id}-title`} className="igr:block igr:font-medium">
                    {title}
                </span>
                {help ? (
                    <span id={`${id}-help`} className="igr:mt-0.5 igr:block igr:text-muted-foreground">
                        {help}
                    </span>
                ) : null}
            </span>
        </label>
    );
}

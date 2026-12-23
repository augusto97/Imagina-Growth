import type { ReactNode } from 'react';
import { useId } from 'react';
import { InlineFold } from '@/components/ui/fold';
import { Checkbox } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/cn';

/* Piezas de formulario del constructor de widgets. */

export function Field({ label, help, children, className }: { label: ReactNode; help?: ReactNode; children: (id: string) => ReactNode; className?: string }) {
    const id = useId();
    return (
        <div className={cn('igr:space-y-1.5', className)}>
            <Label htmlFor={id}>{label}</Label>
            {children(id)}
            {help ? <p className="igr:text-caption igr:text-muted-foreground">{help}</p> : null}
        </div>
    );
}

export function Check({ checked, onChange, children, help }: { checked: boolean; onChange: (v: boolean) => void; children: ReactNode; help?: ReactNode }) {
    return (
        <label className="igr:flex igr:items-start igr:gap-2 igr:text-support">
            <Checkbox className="igr:mt-0.5" checked={checked} onChange={(e) => onChange(e.target.checked)} />
            <span className="igr:min-w-0">
                {children}
                {help ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{help}</span> : null}
            </span>
        </label>
    );
}

/** Un grupo del editor con su título (sin título, solo el bloque: cuando la pestaña o la parte ya lo nombra). */
export function Section({ title, description, children }: { title?: ReactNode; description?: ReactNode; children: ReactNode }) {
    return (
        <section className="igr:space-y-3 igr:border-b igr:pb-5 igr:last:border-b-0">
            {title || description ? (
                <div>
                    {title ? <h2 className="igr:text-heading igr:font-semibold">{title}</h2> : null}
                    {description ? <p className="igr:text-support igr:text-muted-foreground">{description}</p> : null}
                </div>
            ) : null}
            {children}
        </section>
    );
}

/** Lo que casi nadie cambia, plegado detrás de su nombre; con algo ya puesto llega abierto (v5: lo avanzado, plegado). */
export function More({ title, open = false, children }: { title: ReactNode; open?: boolean; children: ReactNode }) {
    return (
        <InlineFold defaultOpen={open} label={<span className="igr:font-medium igr:text-muted-foreground igr:hover:text-foreground">{title}</span>}>
            <div className="igr:mt-3 igr:space-y-4">{children}</div>
        </InlineFold>
    );
}

/** Lista de casillas para elegir varios valores. */
export function MultiCheck<T extends string>({ values, selected, onChange, label }: { values: T[]; selected: T[]; onChange: (v: T[]) => void; label: (v: T) => ReactNode }) {
    return (
        <div className="igr:flex igr:flex-wrap igr:gap-x-4 igr:gap-y-2 igr:pointer-coarse:gap-y-4">
            {values.map((v) => (
                <Check key={v} checked={selected.includes(v)} onChange={(on) => onChange(on ? [...selected, v] : selected.filter((s) => s !== v))}>
                    {label(v)}
                </Check>
            ))}
        </div>
    );
}

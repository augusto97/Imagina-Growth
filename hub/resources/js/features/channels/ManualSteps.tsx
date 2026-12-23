import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';

/** «Dónde sacar los datos»: los pasos para conectar algo a mano, en orden, en un recuadro encima de los campos. */
export function ManualSteps({ title, steps, className }: { title: string; steps: ReactNode[]; className?: string }) {
    return (
        <div className={cn('igr:rounded-xl igr:bg-muted/60 igr:p-3.5', className)}>
            <p className="igr:text-support igr:font-medium">{title}</p>
            <ol className="igr:mt-1.5 igr:list-decimal igr:space-y-1.5 igr:pl-4 igr:text-support igr:text-muted-foreground igr:[overflow-wrap:anywhere]">
                {steps.map((step, i) => (
                    <li key={i}>{step}</li>
                ))}
            </ol>
        </div>
    );
}

/** Los permisos que hay que marcar, uno por ficha. Pasan de línea en el celular en vez de cortarse. */
export function ScopeList({ label, scopes }: { label: string; scopes: string[] }) {
    if (scopes.length === 0) return null;
    return (
        <span className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-center igr:gap-1">
            <span className="igr:mr-0.5">{label}</span>
            {scopes.map((s) => (
                <Scope key={s}>{s}</Scope>
            ))}
        </span>
    );
}

export function Scope({ children }: { children: string }) {
    return <code className="igr:rounded igr:border igr:bg-background igr:px-1 igr:py-0.5 igr:text-caption igr:text-foreground">{children}</code>;
}

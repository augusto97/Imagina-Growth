import { TriangleAlert } from 'lucide-react';
import { InlineFold } from '@/components/ui/fold';

/** Lo que hay que revisar después de copiar una plantilla o un kit: una línea que se abre (0.84.0: era el triángulo del navegador). */
export function Warnings({ label, items, className }: { label: string; items: string[]; className?: string }) {
    if (items.length === 0) return null;
    return (
        <InlineFold
            className={className}
            label={
                <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-warning">
                    <TriangleAlert className="igr:size-3.5" aria-hidden />
                    {label}
                </span>
            }
        >
            <ul className="igr:mt-1 igr:list-disc igr:space-y-0.5 igr:pl-5 igr:text-muted-foreground">
                {items.map((w) => (
                    <li key={w}>{w}</li>
                ))}
            </ul>
        </InlineFold>
    );
}

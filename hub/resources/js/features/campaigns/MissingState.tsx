import { ArrowLeft, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';

/**
 * «No encontramos esta campaña» (0.61.0): una dirección con un ID que no existe, que se eliminó o que es de otro espacio
 * de trabajo. Dice qué pasó, cómo seguir y lleva de vuelta a la lista; nunca «Algo salió mal» por un 404. Lo usan
 * campañas y plantillas.
 */
export function MissingState({ icon, title, description, backTo, backLabel, extra }: { icon: LucideIcon; title: string; description: string; backTo: string; backLabel: string; extra?: ReactNode }) {
    return (
        <Card className="igr:mx-auto igr:mt-6 igr:flex igr:max-w-lg igr:flex-col igr:items-center igr:px-6 igr:py-10 igr:text-center" role="status">
            <IconTile icon={icon} tone="slate" size="lg" />
            <h1 className="igr:mt-4 igr:text-section igr:font-semibold igr:tracking-tight">{title}</h1>
            <p className="igr:mt-1.5 igr:max-w-sm igr:text-support igr:text-muted-foreground">{description}</p>
            <div className="igr:mt-6 igr:flex igr:flex-wrap igr:justify-center igr:gap-2">
                <Button asChild>
                    <Link to={backTo}>
                        <ArrowLeft />
                        {backLabel}
                    </Link>
                </Button>
                {extra}
            </div>
        </Card>
    );
}

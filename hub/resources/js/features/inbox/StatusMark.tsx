import { CircleAlert, Coffee, type LucideIcon, Users, Utensils } from 'lucide-react';
import { cn } from '@/lib/cn';
import { useStatusClock } from './statusClock';
import { type PersonStatus, statusText, type TeamStatus } from './teamStatus';

const ICONS: Partial<Record<TeamStatus, LucideIcon>> = { pause: Coffee, lunch: Utensils, meeting: Users, absent: CircleAlert };

/**
 * El estado de una persona en 16 px (0.88.0): punto verde si puede recibir un chat, la taza, los cubiertos o la reunión si dijo por qué no
 * está, y un aro gris si no está. Decorativo: el estado va escrito al lado. `alert`: pide algo (ya es la hora de volver).
 */
export function StatusMark({ status, online, alert = false, className }: { status: TeamStatus | null; online: boolean; alert?: boolean; className?: string }) {
    const Icon = status === null ? undefined : ICONS[status];
    return (
        <span aria-hidden className={cn('igr:flex igr:size-4 igr:shrink-0 igr:items-center igr:justify-center', className)}>
            {Icon ? (
                <Icon className={cn('igr:size-4', alert || status === 'absent' ? 'igr:text-warning-icon' : 'igr:text-muted-foreground')} />
            ) : (
                <span className={cn('igr:size-2.5 igr:rounded-full', online ? 'igr:bg-success-icon' : 'igr:border-2 igr:border-muted-foreground/60')} />
            )}
        </span>
    );
}

/** En qué anda otra persona, para decidir a quién darle un chat: «Disponible», «Almuerzo, vuelve a las 2:00 p. m.» o «Con la app cerrada». */
export function PersonStatusLine({ person, className }: { person: PersonStatus; className?: string }) {
    const clock = useStatusClock();
    return (
        <span className={cn('igr:flex igr:min-w-0 igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground', className)}>
            <StatusMark status={person.status} online={person.online} />
            <span className="igr:min-w-0">{statusText(person, clock)}</span>
        </span>
    );
}

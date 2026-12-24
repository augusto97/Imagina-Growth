import { Check, ChevronsUpDown, CircleOff, type LucideIcon, MessageCircleQuestion, UsersRound, Zap } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { cn } from '@/lib/cn';
import type { ActionMode } from '../actions';

/** De qué habla: una que consulta, una que cambia algo o lo que el agente ya sabía hacer. Las palabras no son las mismas. */
export type PermissionAbout = 'read' | 'write' | 'own';

export const MODE_ICON: Record<ActionMode, LucideIcon> = { alone: Zap, customer: MessageCircleQuestion, team: UsersRound, off: CircleOff };

/**
 * «La usa sola», «Le pide confirmación al cliente», «Le pregunta a tu equipo» o «Apagada» (0.90.0): el mismo selector en cada cosa que
 * hace el agente. Es un menú y no una lista del navegador porque cambia en el momento: con las flechas se leen las cuatro, con lo que
 * significa cada una, y nada cambia hasta elegir.
 */
export function PermissionSelect({
    id,
    labelledBy,
    value,
    modes,
    about,
    note,
    disabled,
    loading = false,
    onPick,
}: {
    id: string;
    /** El `id` de lo que la nombra («Dar un cupón»). */
    labelledBy: string;
    value: ActionMode;
    modes: readonly ActionMode[];
    about: PermissionAbout;
    /** Algo que hay que saber antes que lo que significa la elegida: por qué hoy no la usa o por qué todavía no se puede elegir. */
    note?: string;
    disabled?: boolean;
    loading?: boolean;
    onPick: (mode: ActionMode) => void;
}) {
    const { t } = useTranslation();
    const Icon = MODE_ICON[value];
    return (
        <div className="igr:min-w-0">
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        type="button"
                        id={id}
                        variant="outline"
                        disabled={disabled || loading}
                        aria-busy={loading || undefined}
                        aria-labelledby={`${labelledBy} ${id}`}
                        aria-describedby={`${id}-help`}
                        className="igr:w-full igr:justify-between igr:font-medium"
                    >
                        <span className={cn('igr:flex igr:min-w-0 igr:items-center igr:gap-2', value === 'off' && 'igr:text-muted-foreground')}>
                            <Icon className="igr:text-muted-foreground" aria-hidden />
                            <span className="igr:truncate">{t(`actionPermission.modes.${value}.name`)}</span>
                        </span>
                        <ChevronsUpDown className="igr:text-muted-foreground" aria-hidden />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="igr:w-[min(22rem,calc(100vw-2rem))]">
                    {modes.map((m) => {
                        const Mode = MODE_ICON[m];
                        return (
                            <DropdownMenuItem key={m} role="menuitemradio" aria-checked={m === value} onSelect={() => (m !== value ? onPick(m) : undefined)} className="igr:items-start igr:py-2">
                                <Mode className="igr:mt-0.5" aria-hidden />
                                <span className="igr:min-w-0 igr:flex-1">
                                    <span className="igr:block igr:font-medium">{t(`actionPermission.modes.${m}.name`)}</span>
                                    <span className="igr:mt-0.5 igr:block igr:text-caption igr:text-muted-foreground">{t(`actionPermission.modes.${m}.${about}`)}</span>
                                </span>
                                <Check className={cn('igr:mt-0.5', m !== value && 'igr:opacity-0')} aria-hidden />
                            </DropdownMenuItem>
                        );
                    })}
                </DropdownMenuContent>
            </DropdownMenu>
            <p id={`${id}-help`} className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">
                {note ?? t(`actionPermission.modes.${value}.${about}`)}
            </p>
        </div>
    );
}

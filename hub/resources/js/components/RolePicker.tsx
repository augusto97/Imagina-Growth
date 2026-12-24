import * as Menu from '@radix-ui/react-dropdown-menu';
import { Check, ChevronsUpDown } from 'lucide-react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import type { WorkspaceRole } from '@/api/types';
import { fieldClass } from '@/components/ui/input';
import { TOUCH_TALL } from '@/components/ui/touch';
import { cn } from '@/lib/cn';

export const WORKSPACE_ROLES: readonly WorkspaceRole[] = ['owner', 'admin', 'marketing', 'agent', 'viewer'];

export interface ProfileOption<V extends string> {
    value: V;
    label: string;
    /** Qué puede hacer: sale debajo de su nombre. */
    help: string;
}

/**
 * Elegir el perfil de una persona con lo que puede hacer cada uno debajo de su nombre (0.67.2). Un `<select>` nativo no deja
 * poner esa línea, y en el celular solo mostraba los nombres. `RolePicker` lo usa con los perfiles de un negocio; Agencia →
 * Equipo (0.87.0), con los de la agencia.
 */
export function ProfilePicker<V extends string>({
    value,
    onChange,
    options,
    id,
    'aria-label': ariaLabel,
    'aria-describedby': describedBy,
    invalid = false,
    disabled,
    size = 'md',
    className,
    fallback,
}: {
    value: V | '';
    onChange: (value: V) => void;
    options: readonly ProfileOption<V>[];
    id?: string;
    'aria-label'?: string;
    'aria-describedby'?: string | undefined;
    /** Falta elegirlo: el borde en rojo, como los campos. */
    invalid?: boolean;
    disabled?: boolean;
    size?: 'sm' | 'md';
    className?: string;
    /** El nombre de lo elegido cuando no está entre las opciones. */
    fallback?: string;
}) {
    const { t } = useTranslation();
    const chosen = useId();
    return (
        <Menu.Root modal={false}>
            <Menu.Trigger asChild disabled={disabled}>
                <button
                    type="button"
                    id={id}
                    aria-label={ariaLabel}
                    // Su nombre es la etiqueta («Rol»); lo elegido se lee después, con el error si lo hay.
                    aria-describedby={[chosen, describedBy].filter(Boolean).join(' ')}
                    className={cn(
                        fieldClass,
                        'igr:items-center igr:justify-between igr:gap-2 igr:text-left',
                        size === 'sm' ? 'igr:h-7 igr:w-auto igr:px-2.5 igr:text-caption' : 'igr:h-9',
                        TOUCH_TALL,
                        disabled ? 'igr:cursor-not-allowed igr:opacity-60' : 'igr:cursor-pointer',
                        invalid && 'igr:border-destructive igr:hover:border-destructive igr:focus-visible:border-destructive igr:focus-visible:ring-destructive/15',
                        className,
                    )}
                >
                    <span id={chosen} className={cn('igr:truncate', value === '' && 'igr:text-muted-foreground')}>
                        {value === '' ? t('roles.choose') : (options.find((o) => o.value === value)?.label ?? fallback ?? value)}
                    </span>
                    <ChevronsUpDown aria-hidden className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" />
                </button>
            </Menu.Trigger>
            <Menu.Portal>
                <Menu.Content
                    align="start"
                    sideOffset={6}
                    collisionPadding={12}
                    className="igr-pop igr:z-50 igr:w-[min(22rem,calc(100vw-1.5rem))] igr:overflow-hidden igr:rounded-xl igr:border igr:bg-popover igr:p-1 igr:text-popover-foreground igr:shadow-lg"
                >
                    <Menu.RadioGroup value={value} onValueChange={(next) => next !== value && onChange(next as V)}>
                        {options.map((option) => (
                            <Menu.RadioItem
                                key={option.value}
                                value={option.value}
                                className="igr:flex igr:cursor-default igr:items-start igr:gap-2.5 igr:rounded-lg igr:px-2.5 igr:py-2 igr:outline-none igr:select-none igr:data-[highlighted]:bg-accent igr:data-[state=checked]:bg-primary/5"
                            >
                                <span className="igr:mt-0.5 igr:flex igr:size-4 igr:shrink-0 igr:items-center igr:justify-center">
                                    <Menu.ItemIndicator>
                                        <Check aria-hidden className="igr:size-4 igr:text-primary" />
                                    </Menu.ItemIndicator>
                                </span>
                                <span className="igr:min-w-0">
                                    <span className="igr:block igr:text-support igr:font-medium">{option.label}</span>
                                    <span className="igr:block igr:text-caption igr:text-muted-foreground">{option.help}</span>
                                </span>
                            </Menu.RadioItem>
                        ))}
                    </Menu.RadioGroup>
                </Menu.Content>
            </Menu.Portal>
        </Menu.Root>
    );
}

/**
 * El perfil de una persona en un negocio. Los textos son los de siempre (`roles.*` y `roleHelp.*`), los mismos de «Qué puede hacer
 * cada perfil» en Equipo. Lo usan Equipo (invitar y cambiar el perfil) y Plataforma y la agencia (crear un cliente y la ficha del cliente).
 */
export function RolePicker<R extends WorkspaceRole>({ value, options, ...props }: Omit<Parameters<typeof ProfilePicker<R>>[0], 'options' | 'fallback'> & { options: readonly R[] }) {
    const { t } = useTranslation();
    const name = (role: WorkspaceRole) => t(`roles.${role}`);
    const help = (role: WorkspaceRole) => t(`roleHelp.${role}`);
    // El de ahora puede no estar entre los que se pueden elegir: se lee igual.
    return <ProfilePicker {...props} value={value} options={options.map((role) => ({ value: role, label: name(role), help: help(role) }))} fallback={value === '' ? undefined : name(value)} />;
}

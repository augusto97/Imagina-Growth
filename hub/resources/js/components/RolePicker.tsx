import * as Menu from '@radix-ui/react-dropdown-menu';
import { Check, ChevronsUpDown } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { WorkspaceRole } from '@/api/types';
import { fieldClass } from '@/components/ui/input';
import { cn } from '@/lib/cn';

export const WORKSPACE_ROLES: readonly WorkspaceRole[] = ['owner', 'admin', 'marketing', 'agent', 'viewer'];

/**
 * Elegir el perfil de una persona en un negocio con lo que puede hacer cada uno debajo de su nombre (0.67.2). Un
 * `<select>` nativo no deja poner esa línea, y en el celular solo mostraba los nombres. Los textos son los de siempre
 * (`roles.*` y `roleHelp.*`), los mismos de «Qué puede hacer cada perfil» en Equipo. Lo usan Equipo (invitar y cambiar
 * el perfil) y Plataforma y la agencia (crear un cliente y la ficha del cliente).
 */
export function RolePicker<R extends WorkspaceRole>({
    value,
    onChange,
    options,
    id,
    'aria-label': ariaLabel,
    disabled,
    size = 'md',
    className,
}: {
    value: R | '';
    onChange: (role: R) => void;
    options: readonly R[];
    id?: string;
    'aria-label'?: string;
    disabled?: boolean;
    size?: 'sm' | 'md';
    className?: string;
}) {
    const { t } = useTranslation();
    const name = (role: WorkspaceRole) => t(`roles.${role}`);
    const help = (role: WorkspaceRole) => t(`roleHelp.${role}`);
    return (
        <Menu.Root modal={false}>
            <Menu.Trigger asChild disabled={disabled}>
                <button
                    type="button"
                    id={id}
                    aria-label={ariaLabel}
                    className={cn(
                        fieldClass,
                        'igr:items-center igr:justify-between igr:gap-2 igr:text-left',
                        size === 'sm' ? 'igr:h-7 igr:w-auto igr:px-2.5 igr:text-xs' : 'igr:h-9',
                        disabled ? 'igr:cursor-not-allowed igr:opacity-60' : 'igr:cursor-pointer',
                        className,
                    )}
                >
                    <span className="igr:truncate">{value ? name(value) : t('roles.choose')}</span>
                    <ChevronsUpDown aria-hidden className="igr:size-3.5 igr:shrink-0 igr:opacity-60" />
                </button>
            </Menu.Trigger>
            <Menu.Portal>
                <Menu.Content
                    align="start"
                    sideOffset={6}
                    collisionPadding={12}
                    className="igr:z-50 igr:w-[min(22rem,calc(100vw-1.5rem))] igr:overflow-hidden igr:rounded-xl igr:border igr:bg-popover igr:p-1 igr:text-popover-foreground igr:shadow-lg"
                >
                    <Menu.RadioGroup value={value} onValueChange={(next) => next !== value && onChange(next as R)}>
                        {options.map((role) => (
                            <Menu.RadioItem
                                key={role}
                                value={role}
                                className="igr:flex igr:cursor-default igr:items-start igr:gap-2.5 igr:rounded-lg igr:px-2.5 igr:py-2 igr:outline-none igr:select-none igr:data-[highlighted]:bg-accent igr:data-[state=checked]:bg-primary/5"
                            >
                                <span className="igr:mt-0.5 igr:flex igr:size-4 igr:shrink-0 igr:items-center igr:justify-center">
                                    <Menu.ItemIndicator>
                                        <Check aria-hidden className="igr:size-4 igr:text-primary" />
                                    </Menu.ItemIndicator>
                                </span>
                                <span className="igr:min-w-0">
                                    <span className="igr:block igr:text-[13px] igr:font-medium igr:leading-5">{name(role)}</span>
                                    <span className="igr:block igr:text-xs igr:leading-snug igr:text-muted-foreground">{help(role)}</span>
                                </span>
                            </Menu.RadioItem>
                        ))}
                    </Menu.RadioGroup>
                </Menu.Content>
            </Menu.Portal>
        </Menu.Root>
    );
}

import { ChevronDown, CircleSlash, UserX } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button, type ButtonProps } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { RELATIONSHIP_ICON, relationshipIcon } from '@/features/contacts/RelationshipMenu';
import { NON_BUSINESS, type NonBusiness, useRelationshipTypes } from '@/features/contacts/relationship';
import { useWorkspace } from '@/hooks/useWorkspace';

/**
 * «No es lead»: elige qué es la persona (familia o amigo, del equipo, proveedor) y, si `onOnlyThis` existe, «solo
 * quitar este lead» sin marcar al contacto. Lo usan la ficha del lead y la revisión de leads de chats.
 */
export function NotLeadMenu({
    onPick,
    onOnlyThis,
    label,
    disabled,
    loading,
    size = 'sm',
    variant = 'outline',
    align = 'end',
}: {
    onPick: (relationship: NonBusiness) => void;
    onOnlyThis?: () => void;
    label?: ReactNode;
    disabled?: boolean;
    loading?: boolean;
    size?: ButtonProps['size'];
    variant?: ButtonProps['variant'];
    align?: 'start' | 'end';
}) {
    const { t } = useTranslation();
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button size={size} variant={variant} disabled={disabled} loading={loading}>
                    <UserX aria-hidden />
                    {label ?? t('leads.notLead.button')}
                    <ChevronDown aria-hidden className="igr:opacity-60" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align={align} className="igr:w-72">
                <NotLeadItems onPick={onPick} onOnlyThis={onOnlyThis} />
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/**
 * Las opciones de «No es lead» sin su botón (0.59.0): la ficha del lead las pone dentro de su «Más», junto a «No
 * continuó», para que sus acciones quepan en una línea.
 */
export function NotLeadItems({ onPick, onOnlyThis }: { onPick: (relationship: NonBusiness) => void; onOnlyThis?: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const types = useRelationshipTypes(workspace.id).data?.data;
    // Los tipos propios que no son clientes (0.11.0) también sacan el lead del embudo.
    const custom = (types ?? []).filter((x) => !x.builtin && !x.business);
    return (
        <>
            <DropdownMenuLabel>{t('leads.notLead.who')}</DropdownMenuLabel>
            {NON_BUSINESS.map((r) => {
                const Icon = RELATIONSHIP_ICON[r];
                return (
                    <DropdownMenuItem key={r} onSelect={() => onPick(r)}>
                        <Icon aria-hidden />
                        {t(`contacts.relationship.mark.${r}`)}
                    </DropdownMenuItem>
                );
            })}
            {custom.map((type) => {
                const Icon = relationshipIcon(type.key, types);
                return (
                    <DropdownMenuItem key={type.key} onSelect={() => onPick(type.key)}>
                        <Icon aria-hidden />
                        {t('contacts.relationship.markCustom', { name: type.name })}
                    </DropdownMenuItem>
                );
            })}
            {onOnlyThis ? (
                <>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem onSelect={onOnlyThis}>
                        <CircleSlash aria-hidden />
                        <span>
                            {t('leads.notLead.onlyThis')}
                            <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('leads.notLead.onlyThisHelp')}</span>
                        </span>
                    </DropdownMenuItem>
                </>
            ) : null}
            <DropdownMenuSeparator />
            <p className="igr:px-2 igr:py-1.5 igr:text-caption igr:text-muted-foreground">{t('leads.notLead.help')}</p>
        </>
    );
}

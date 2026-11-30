import { ChevronDown, CircleSlash, UserX } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button, type ButtonProps } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { RELATIONSHIP_ICON } from '@/features/contacts/RelationshipMenu';
import { NON_BUSINESS, type NonBusiness } from '@/features/contacts/relationship';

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
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

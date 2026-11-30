import { Check, Heart, Truck, UserCheck, UserRoundSearch, UsersRound, X, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from './errors';
import { type Relationship, RELATIONSHIPS, isNonBusiness, useSetRelationship } from './relationship';

export const RELATIONSHIP_ICON: Record<Relationship, LucideIcon> = {
    customer: UserCheck,
    personal: Heart,
    team: UsersRound,
    supplier: Truck,
};

/**
 * Marca la relación de un contacto y lo dice en un aviso (con los leads que salieron del embudo). La usan el menú, la
 * bandeja (el aviso de «parece personal») y el lead.
 */
export function useMarkRelationship() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const set = useSetRelationship(workspace.id);
    const mark = (contactId: string, relationship: Relationship | null, onDone?: () => void) =>
        set.mutate(
            { contactId, relationship },
            {
                onSuccess: (result) => {
                    toast.success(
                        t(`contacts.relationship.saved.${result.relationship ?? 'none'}`),
                        result.dismissed_leads > 0 ? t('contacts.relationship.dismissedLeads', { count: result.dismissed_leads }) : undefined,
                    );
                    onDone?.();
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    return { mark, pending: set.isPending };
}

/** La relación como insignia (listas y encabezados). Sin marcar no se pinta nada. */
export function RelationshipBadge({ value, className }: { value: Relationship | null | undefined; className?: string }) {
    const { t } = useTranslation();
    if (!value) return null;
    const Icon = RELATIONSHIP_ICON[value];
    return (
        <Badge variant={value === 'customer' ? 'success' : 'secondary'} className={className}>
            <Icon className="igr:size-3" aria-hidden />
            {t(`contacts.relationship.value.${value}`)}
        </Badge>
    );
}

/**
 * «¿Quién es?»: un clic para decir que el contacto es cliente, familia o un amigo, del equipo o proveedor, y para quitar
 * la marca. Si tiene un lead abierto, antes de marcarlo como no comercial pregunta (el lead sale del embudo sin contar
 * como perdido y no vuelve al quitar la marca).
 */
export function RelationshipMenu({
    contactId,
    value,
    hasOpenLead = false,
    align = 'end',
    className,
    compact = false,
}: {
    contactId: string;
    value: Relationship | null | undefined;
    hasOpenLead?: boolean;
    align?: 'start' | 'end';
    className?: string;
    /** Solo el ícono con el nombre para el lector de pantalla (cabeceras estrechas). */
    compact?: boolean;
}) {
    const { t } = useTranslation();
    const { mark, pending } = useMarkRelationship();
    const [confirm, setConfirm] = useState<Relationship | null>(null);
    const current = value ?? null;
    const Icon = current ? RELATIONSHIP_ICON[current] : UserRoundSearch;
    const label = current ? t(`contacts.relationship.value.${current}`) : t('contacts.relationship.trigger');
    const choose = (next: Relationship | null) => {
        if (next === current) return;
        if (next !== null && isNonBusiness(next) && hasOpenLead) {
            setConfirm(next);
            return;
        }
        mark(contactId, next);
    };

    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        variant="outline"
                        size={compact ? 'icon' : 'sm'}
                        loading={pending}
                        className={cn(isNonBusiness(current) && 'igr:border-dashed', className)}
                        aria-label={compact ? `${t('contacts.relationship.label')}: ${label}` : undefined}
                        title={compact ? label : undefined}
                    >
                        <Icon aria-hidden />
                        {compact ? null : label}
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align={align} className="igr:w-72">
                    <DropdownMenuLabel>{t('contacts.relationship.label')}</DropdownMenuLabel>
                    {RELATIONSHIPS.map((r) => {
                        const ItemIcon = RELATIONSHIP_ICON[r];
                        return (
                            <DropdownMenuItem key={r} onSelect={() => choose(r)}>
                                <ItemIcon aria-hidden />
                                <span className="igr:flex-1">{t(`contacts.relationship.mark.${r}`)}</span>
                                {current === r ? <Check className="igr:text-primary" aria-label={t('contacts.relationship.current')} /> : null}
                            </DropdownMenuItem>
                        );
                    })}
                    {current !== null ? (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem onSelect={() => choose(null)}>
                                <X aria-hidden />
                                {t('contacts.relationship.clear')}
                            </DropdownMenuItem>
                        </>
                    ) : null}
                    <DropdownMenuSeparator />
                    <p className="igr:px-2 igr:py-1.5 igr:text-caption igr:text-muted-foreground">{t('contacts.relationship.menuHelp')}</p>
                </DropdownMenuContent>
            </DropdownMenu>
            {confirm !== null ? (
                <ConfirmDialog
                    open
                    onOpenChange={(open) => !open && setConfirm(null)}
                    title={t('contacts.relationship.confirm.title')}
                    description={t('contacts.relationship.confirm.description', { relationship: t(`contacts.relationship.value.${confirm}`) })}
                    confirmLabel={t(`contacts.relationship.mark.${confirm}`)}
                    loading={pending}
                    onConfirm={() => mark(contactId, confirm, () => setConfirm(null))}
                />
            ) : null}
        </>
    );
}

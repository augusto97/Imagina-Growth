import {
    Briefcase,
    Building2,
    Check,
    GraduationCap,
    Handshake,
    Heart,
    Megaphone,
    Plus,
    Settings2,
    Shield,
    Sparkles,
    Star,
    Store,
    Tag,
    Truck,
    UserCheck,
    UserRoundSearch,
    UsersRound,
    X,
    type LucideIcon,
} from 'lucide-react';
import { useQueryClient } from '@tanstack/react-query';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { TFunction } from 'i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from './errors';
import {
    type BuiltinRelationship,
    type Relationship,
    type RelationshipType,
    type RelationshipTypesResponse,
    RELATIONSHIPS,
    customType,
    isBuiltin,
    isNonBusiness,
    relationshipTypesKey,
    useRelationshipTypes,
    useSetRelationship,
} from './relationship';

const RelationshipTypeDialogs = lazy(() => import('./RelationshipTypeDialogs'));

export const RELATIONSHIP_ICON: Record<BuiltinRelationship, LucideIcon> = {
    customer: UserCheck,
    personal: Heart,
    team: UsersRound,
    supplier: Truck,
};

/** Los íconos que se pueden elegir para un tipo propio (el hub guarda la misma lista en `ContactRelationshipType::ICONS`). */
export const RELATIONSHIP_TYPE_ICONS: Record<string, LucideIcon> = {
    tag: Tag,
    star: Star,
    briefcase: Briefcase,
    handshake: Handshake,
    store: Store,
    graduation: GraduationCap,
    heart: Heart,
    shield: Shield,
    truck: Truck,
    building: Building2,
    megaphone: Megaphone,
    sparkles: Sparkles,
};

/** Todos los íconos por clave: los de fábrica por su relación y los que se eligen para un tipo propio. */
const ICONS_BY_KEY: Record<string, LucideIcon> = { ...RELATIONSHIP_TYPE_ICONS, ...RELATIONSHIP_ICON };

/** La clave del ícono de una relación (de fábrica o propia). */
export function relationshipIconKey(relationship: Relationship, types?: readonly RelationshipType[]): string {
    return isBuiltin(relationship) ? relationship : (customType(relationship, types)?.icon ?? 'tag');
}

/** El ícono de una relación (de fábrica o propia), para pasarlo a otro componente (`Callout`, menús). */
export function relationshipIcon(relationship: Relationship, types?: readonly RelationshipType[]): LucideIcon {
    return ICONS_BY_KEY[relationshipIconKey(relationship, types)] ?? Tag;
}

/** El ícono de una relación, pintado. */
export function RelationshipIcon({ value, types, className }: { value: Relationship | null; types?: readonly RelationshipType[]; className?: string }) {
    const Icon = value === null ? UserRoundSearch : (ICONS_BY_KEY[relationshipIconKey(value, types)] ?? Tag);
    return <Icon className={className} aria-hidden />;
}

/** El nombre de una relación: el texto de las de fábrica o el nombre que le puso el negocio a la suya. */
export function relationshipLabel(t: TFunction, relationship: Relationship, types?: readonly RelationshipType[]): string {
    if (isBuiltin(relationship)) return t(`contacts.relationship.value.${relationship}`);
    return customType(relationship, types)?.name ?? t('contacts.relationship.unknown');
}

/**
 * Marca la relación de un contacto y lo dice en un aviso (con los leads que salieron del embudo). La usan el menú, la
 * bandeja (el aviso de «parece personal») y el lead.
 */
export function useMarkRelationship() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const set = useSetRelationship(workspace.id);
    const mark = (contactId: string, relationship: Relationship | null, onDone?: () => void) =>
        set.mutate(
            { contactId, relationship },
            {
                onSuccess: (result) => {
                    const value = result.relationship;
                    // Los tipos de ese momento (uno recién creado ya está en la caché), no los de cuando se pintó el menú.
                    const types = qc.getQueryData<RelationshipTypesResponse>(relationshipTypesKey(workspace.id))?.data;
                    toast.success(
                        value === null
                            ? t('contacts.relationship.saved.none')
                            : isBuiltin(value)
                              ? t(`contacts.relationship.saved.${value}`)
                              : t('contacts.relationship.savedCustom', { name: relationshipLabel(t, value, types) }),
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
    const { workspace } = useWorkspace();
    const types = useRelationshipTypes(workspace.id).data?.data;
    if (!value) return null;
    return (
        <Badge variant={value === 'customer' ? 'success' : 'secondary'} className={className}>
            <RelationshipIcon value={value} types={types} className="igr:size-3" />
            {relationshipLabel(t, value, types)}
        </Badge>
    );
}

/**
 * «¿Quién es?»: un clic para decir que el contacto es cliente, familia o un amigo, del equipo, proveedor o un tipo
 * propio del negocio (0.11.0), y para quitar la marca. Quien administra el espacio de trabajo crea y administra los
 * tipos propios desde aquí mismo. Si tiene un lead abierto, antes de marcarlo como algo que no es cliente pregunta (el
 * lead sale del embudo sin contar como perdido y no vuelve al quitar la marca).
 */
export function RelationshipMenu({
    contactId,
    value,
    hasOpenLead = false,
    align = 'end',
    className,
    compact = false,
    quiet = false,
}: {
    contactId: string;
    value: Relationship | null | undefined;
    hasOpenLead?: boolean;
    align?: 'start' | 'end';
    className?: string;
    /** Solo el ícono con el nombre para el lector de pantalla (cabeceras estrechas). */
    compact?: boolean;
    /** Sin borde y bajito, junto a las insignias de la persona (0.84.0). */
    quiet?: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { mark, pending } = useMarkRelationship();
    const typesQuery = useRelationshipTypes(workspace.id);
    const types = typesQuery.data?.data;
    const custom = (types ?? []).filter((x) => !x.builtin);
    const canManage = typesQuery.data?.can_manage ?? false;
    const [confirm, setConfirm] = useState<Relationship | null>(null);
    const [dialog, setDialog] = useState<'create' | 'manage' | null>(null);
    const current = value ?? null;
    const label = current ? relationshipLabel(t, current, types) : t('contacts.relationship.trigger');
    const choose = (next: Relationship | null) => {
        if (next === current) return;
        if (next !== null && isNonBusiness(next, types) && hasOpenLead) {
            setConfirm(next);
            return;
        }
        mark(contactId, next);
    };
    const item = (key: Relationship, text: string, ItemIcon: LucideIcon) => (
        <DropdownMenuItem key={key} onSelect={() => choose(key)}>
            <ItemIcon aria-hidden />
            <span className="igr:flex-1">{text}</span>
            {current === key ? <Check className="igr:text-primary" aria-label={t('contacts.relationship.current')} /> : null}
        </DropdownMenuItem>
    );

    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        variant={quiet ? 'ghost' : 'outline'}
                        size={compact ? 'icon' : 'sm'}
                        loading={pending}
                        className={cn(quiet ? 'igr:h-7 igr:px-2' : isNonBusiness(current, types) && 'igr:border-dashed', className)}
                        aria-label={compact ? `${t('contacts.relationship.label')}: ${label}` : undefined}
                        title={compact ? label : undefined}
                    >
                        <RelationshipIcon value={current} types={types} />
                        {compact ? null : label}
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align={align} className="igr:w-72">
                    <DropdownMenuLabel>{t('contacts.relationship.label')}</DropdownMenuLabel>
                    {RELATIONSHIPS.map((r) => item(r, t(`contacts.relationship.mark.${r}`), RELATIONSHIP_ICON[r]))}
                    {custom.length > 0 ? (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuLabel className="igr:text-caption igr:font-normal igr:text-muted-foreground">{t('contacts.relationship.yourTypes')}</DropdownMenuLabel>
                            {custom.map((type) => item(type.key, type.name ?? '', relationshipIcon(type.key, types)))}
                        </>
                    ) : null}
                    {current !== null ? (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem onSelect={() => choose(null)}>
                                <X aria-hidden />
                                {t('contacts.relationship.clear')}
                            </DropdownMenuItem>
                        </>
                    ) : null}
                    {canManage ? (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem onSelect={() => setDialog('create')}>
                                <Plus aria-hidden />
                                {t('contacts.relationship.createType')}
                            </DropdownMenuItem>
                            {custom.length > 0 ? (
                                <DropdownMenuItem onSelect={() => setDialog('manage')}>
                                    <Settings2 aria-hidden />
                                    {t('contacts.relationship.manageTypes')}
                                </DropdownMenuItem>
                            ) : null}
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
                    description={t('contacts.relationship.confirm.description', { relationship: relationshipLabel(t, confirm, types) })}
                    confirmLabel={isBuiltin(confirm) ? t(`contacts.relationship.mark.${confirm}`) : t('contacts.relationship.markCustom', { name: relationshipLabel(t, confirm, types) })}
                    loading={pending}
                    onConfirm={() => mark(contactId, confirm, () => setConfirm(null))}
                />
            ) : null}
            {dialog !== null ? (
                <Suspense fallback={null}>
                    <RelationshipTypeDialogs
                        mode={dialog}
                        onClose={() => setDialog(null)}
                        onCreated={(type) => {
                            // Lo que crea se usa en este contacto; si no es cliente y tiene un lead abierto, primero pregunta.
                            setDialog(null);
                            if (!type.business && hasOpenLead) setConfirm(type.key);
                            else mark(contactId, type.key);
                        }}
                    />
                </Suspense>
            ) : null}
        </>
    );
}

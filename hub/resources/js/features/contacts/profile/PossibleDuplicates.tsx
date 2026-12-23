import { GitMerge, Users } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type ContactProfile, type DuplicateRow, useDismissDuplicate, usePossibleDuplicates } from '../api';
import { errorMessage } from '../errors';
import { MergeDialog } from './MergeDialog';

/** Cuántos posibles duplicados se muestran a la vez; al resolver uno aparece el siguiente. */
const SHOWN = 3;

/**
 * «¿Es la misma persona?» (0.33.0, revisión de módulos K15): en el perfil, las personas con el mismo nombre y otro
 * dato (la que escribió por WhatsApp y la que compró con su correo), con «Fusionar» —el mismo diálogo de siempre, ya
 * en la confirmación— y «No es la misma», que no la vuelve a sugerir. Solo para quien puede fusionar.
 */
export function PossibleDuplicates({ profile }: { profile: ContactProfile }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const duplicates = usePossibleDuplicates(workspace.id, profile.id, true);
    const dismiss = useDismissDuplicate(workspace.id, profile.id);
    const [merging, setMerging] = useState<DuplicateRow | null>(null);
    const rows = duplicates.data?.data ?? [];
    // Solo se sugieren personas con nombre y apellido: el nombre nunca está vacío.
    const name = (row: DuplicateRow) => row.name;

    return (
        <>
            {rows.length > 0 ? (
                <Callout tone="info" icon={Users} title={t('contacts.duplicates.title', { count: rows.length })} className="igr:mb-4">
                    <p>{t('contacts.duplicates.help')}</p>
                    <ul className="igr:mt-2 igr:space-y-2" aria-label={t('contacts.duplicates.list')}>
                        {rows.slice(0, SHOWN).map((row) => (
                            <li key={row.id} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                                <Link to={`/w/${workspace.id}/contactos/${row.id}`} className="igr:font-medium igr:text-foreground igr:hover:underline">
                                    {name(row)}
                                </Link>
                                <span className="igr:text-caption">
                                    {[row.phone, row.email, row.city, t('contacts.merge.orders', { count: row.orders_count, formatted: formatNumber(row.orders_count, workspace.locale) })]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </span>
                                {row.same_city ? <Badge variant="info">{t('contacts.duplicates.sameCity')}</Badge> : null}
                                <span className="igr:flex igr:gap-1.5 igr:sm:ml-auto">
                                    <Button size="sm" variant="outline" onClick={() => setMerging(row)} aria-label={t('contacts.duplicates.mergeWith', { name: name(row) })}>
                                        <GitMerge />
                                        {t('contacts.duplicates.merge')}
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        loading={dismiss.isPending && dismiss.variables === row.id}
                                        aria-label={t('contacts.duplicates.notSameAs', { name: name(row) })}
                                        onClick={() =>
                                            dismiss.mutate(row.id, {
                                                onSuccess: () => toast.success(t('contacts.duplicates.dismissed', { name: name(row) })),
                                                onError: (error) => toast.error(errorMessage(error, t)),
                                            })
                                        }
                                    >
                                        {t('contacts.duplicates.notSame')}
                                    </Button>
                                </span>
                            </li>
                        ))}
                    </ul>
                </Callout>
            ) : null}
            {merging ? (
                <MergeDialog
                    profile={profile}
                    open
                    preset={merging}
                    onOpenChange={(open) => {
                        if (!open) {
                            setMerging(null);
                        }
                    }}
                />
            ) : null}
        </>
    );
}

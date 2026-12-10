import { UserPlus } from 'lucide-react';
import { useQuery } from '@tanstack/react-query';
import { Suspense, lazy, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useDebounced } from '@/hooks/useDebounced';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { prefillFromQuery } from './manual';

const NewContactDialog = lazy(() => import('./NewContactDialog'));

export interface ContactHit {
    id: string;
    name: string;
    email: string | null;
    phone: string | null;
}

/**
 * Elegir a la persona de una cita o un lead (K1): busca por nombre, WhatsApp o correo y, si no aparece, «Agregar persona
 * nueva» abre «Nueva persona» con lo que se escribió en el campo que corresponde. Quien no puede agregar personas solo busca.
 */
export function ContactPicker({ id, value, onChange, canAdd }: { id: string; value: ContactHit | null; onChange: (contact: ContactHit | null) => void; canAdd: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [q, setQ] = useState('');
    const [adding, setAdding] = useState(false);
    const query = useDebounced(q.trim(), 250);
    const search = useQuery({
        queryKey: ['ws', workspace.id, 'contacts', 'picker', query],
        queryFn: ({ signal }) => api.get<{ data: ContactHit[] }>(`${wsPath(workspace.id)}/contacts?q=${encodeURIComponent(query)}&per_page=6`, signal),
        enabled: query.length >= 2,
        staleTime: 30_000,
    });
    const active = query.length >= 2 && q.trim().length >= 2;
    const hits = active ? (search.data?.data ?? []) : [];
    const searched = active && (search.isSuccess || search.isError);

    if (value !== null) {
        return (
            <div className="igr:mt-1 igr:flex igr:items-center igr:justify-between igr:gap-2 igr:rounded-md igr:bg-muted/60 igr:px-3 igr:py-2 igr:text-support">
                <span className="igr:min-w-0 igr:truncate">
                    {value.name || value.phone || value.email}
                    {value.name && (value.phone ?? value.email) ? <span className="igr:ml-2 igr:text-muted-foreground">{value.phone ?? value.email}</span> : null}
                </span>
                <Button type="button" variant="link" size="sm" onClick={() => onChange(null)}>
                    {t('contacts.manual.picker.change')}
                </Button>
            </div>
        );
    }

    return (
        <>
            <Input id={id} className="igr:mt-1" value={q} placeholder={t('contacts.manual.picker.placeholder')} onChange={(e) => setQ(e.target.value)} autoComplete="off" />
            {hits.length > 0 || (searched && canAdd) ? (
                <ul className="igr:mt-1 igr:max-h-48 igr:overflow-y-auto igr:rounded-md igr:border">
                    {hits.map((h) => (
                        <li key={h.id}>
                            <button type="button" className="igr:w-full igr:px-3 igr:py-1.5 igr:text-left igr:text-support igr:hover:bg-accent" onClick={() => onChange(h)}>
                                {h.name || '—'} <span className="igr:text-muted-foreground">{h.phone ?? h.email}</span>
                            </button>
                        </li>
                    ))}
                    {canAdd ? (
                        <li>
                            <button
                                type="button"
                                className="igr:flex igr:w-full igr:items-center igr:gap-2 igr:border-t igr:px-3 igr:py-2 igr:text-left igr:text-support igr:font-medium igr:text-primary igr:hover:bg-accent"
                                onClick={() => setAdding(true)}
                            >
                                <UserPlus className="igr:size-4" aria-hidden />
                                {hits.length === 0 ? t('contacts.manual.picker.addNamed', { query: q.trim() }) : t('contacts.manual.picker.add')}
                            </button>
                        </li>
                    ) : null}
                </ul>
            ) : null}
            {searched && hits.length === 0 && !canAdd ? <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('contacts.manual.picker.none')}</p> : null}
            {canAdd && !searched ? (
                <Button type="button" variant="link" size="sm" className="igr:mt-1 igr:px-0" onClick={() => setAdding(true)}>
                    <UserPlus aria-hidden />
                    {t('contacts.manual.picker.add')}
                </Button>
            ) : null}
            {adding ? (
                <Suspense fallback={null}>
                    <NewContactDialog
                        open
                        onOpenChange={setAdding}
                        initial={prefillFromQuery(q)}
                        onSaved={(c) => {
                            onChange({ id: c.id, name: c.name, email: c.email, phone: c.phone });
                            setQ('');
                        }}
                    />
                </Suspense>
            ) : null}
        </>
    );
}

import { UserPlus } from 'lucide-react';
import { useQuery } from '@tanstack/react-query';
import { Suspense, lazy, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useDebounced } from '@/hooks/useDebounced';
import { useSuggestions } from '@/hooks/useSuggestions';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { formatNumber } from '@/lib/format';
import { prefillFromQuery } from './manual';

const NewContactDialog = lazy(() => import('./NewContactDialog'));

export interface ContactHit {
    id: string;
    name: string;
    email: string | null;
    phone: string | null;
}

/**
 * Elegir a la persona de una cita, un lead, un chat o un cobro (K1): busca por nombre, WhatsApp o correo y, si no aparece, «Agregar
 * persona nueva» abre «Nueva persona» con lo que se escribió en el campo que corresponde. Quien no puede agregar personas solo busca.
 * También con el teclado (0.84.0): flechas y Enter, sin salir del campo.
 */
export function ContactPicker({ id, value, onChange, canAdd }: { id: string; value: ContactHit | null; onChange: (contact: ContactHit | null) => void; canAdd: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [q, setQ] = useState('');
    const [adding, setAdding] = useState(false);
    // Al elegir o cambiar, el foco pasa a lo que quedó en su lugar.
    const [used, setUsed] = useState(false);
    const query = useDebounced(q.trim(), 250);
    const search = useQuery({
        queryKey: ['ws', workspace.id, 'contacts', 'picker', query],
        queryFn: ({ signal }) => api.get<{ data: ContactHit[]; meta?: { total: number } }>(`${wsPath(workspace.id)}/contacts?q=${encodeURIComponent(query)}&per_page=6`, signal),
        enabled: query.length >= 2,
        staleTime: 30_000,
    });
    const active = query.length >= 2 && q.trim().length >= 2;
    const hits = active ? (search.data?.data ?? []) : [];
    const searched = active && !search.isPending;
    const choose = (contact: ContactHit | null) => {
        setUsed(true);
        setQ('');
        onChange(contact);
    };
    const offerNew = searched && canAdd;
    // Cuántas hay, para quien no ve la lista; si no salieron todas, a la vista de todos (0.84.0).
    const settled = searched && query === q.trim() && !search.isFetching;
    const total = Math.max(search.data?.meta?.total ?? 0, hits.length);
    const partial = settled && total > hits.length && hits.length > 0;
    const found = !settled
        ? ''
        : hits.length === 0
          ? t('contacts.manual.picker.none')
          : partial
            ? t('contacts.manual.picker.more', { shown: hits.length, total: formatNumber(total, workspace.locale) })
            : t('contacts.manual.picker.found', { count: total });
    const list = useSuggestions({
        // Mientras llegan los de lo último que se escribió, Enter no elige a alguien de la búsqueda anterior.
        count: settled ? hits.length + (offerNew ? 1 : 0) : 0,
        inline: true,
        ready: hits.length > 0 || offerNew,
        onPick: (i) => {
            const hit = hits[i];
            if (hit) choose(hit);
            else setAdding(true);
        },
    });

    if (value !== null) {
        return (
            <div className="igr:mt-1 igr:flex igr:items-center igr:justify-between igr:gap-2 igr:rounded-md igr:bg-muted/60 igr:px-3 igr:py-2 igr:text-support">
                <span className="igr:min-w-0 igr:truncate">
                    {value.name || value.phone || value.email}
                    {value.name && (value.phone ?? value.email) ? <span className="igr:ml-2 igr:text-muted-foreground">{value.phone ?? value.email}</span> : null}
                </span>
                <Button type="button" variant="link" size="sm" autoFocus={used} onClick={() => choose(null)}>
                    {t('contacts.manual.picker.change')}
                </Button>
            </div>
        );
    }

    return (
        <>
            <Input
                {...list.field}
                id={id}
                type="search"
                autoFocus={used}
                className="igr:mt-1"
                value={q}
                placeholder={t('contacts.manual.picker.placeholder')}
                onChange={(e) => setQ(e.target.value)}
            />
            {list.open ? (
                <ul {...list.list} aria-label={t('contacts.manual.picker.results')} className="igr:mt-1 igr:max-h-48 igr:overflow-y-auto igr:rounded-md igr:border">
                    {hits.map((h, i) => (
                        <li key={h.id} {...list.option(i)} className="igr:cursor-pointer igr:px-3 igr:py-1.5 igr:text-support igr:aria-selected:bg-accent igr:pointer-coarse:py-2.5">
                            {h.name || '—'} <span className="igr:text-muted-foreground">{h.phone ?? h.email}</span>
                        </li>
                    ))}
                    {offerNew ? (
                        <li
                            {...list.option(hits.length)}
                            className="igr:flex igr:cursor-pointer igr:items-center igr:gap-2 igr:border-t igr:px-3 igr:py-2 igr:text-support igr:font-medium igr:text-primary igr:aria-selected:bg-accent igr:pointer-coarse:py-2.5"
                        >
                            <UserPlus className="igr:size-4 igr:shrink-0" aria-hidden />
                            {hits.length === 0 ? t('contacts.manual.picker.addNamed', { query: q.trim() }) : t('contacts.manual.picker.add')}
                        </li>
                    ) : null}
                </ul>
            ) : null}
            <p role="status" className={partial || (settled && hits.length === 0 && !canAdd) ? 'igr:mt-1 igr:text-caption igr:text-muted-foreground' : 'igr:sr-only'}>
                {found}
            </p>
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
                        onSaved={(c) => choose({ id: c.id, name: c.name, email: c.email, phone: c.phone })}
                    />
                </Suspense>
            ) : null}
        </>
    );
}

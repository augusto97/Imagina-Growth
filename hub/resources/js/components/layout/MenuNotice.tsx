import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Compass, X } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { keys, useMe } from '@/api/queries';
import type { Me } from '@/api/types';
import { Button } from '@/components/ui/button';
import { api } from '@/lib/api';

/*
 * El aviso de que el menú cambió (0.20.0, docs/diseno/enfoque-v3.md §3): una tarjeta discreta abajo a la derecha, una
 * sola vez por persona y solo para quien usó el menú de antes de la 0.15.0 (`me.user.menu_notice`, que decide el hub con
 * `MenuNotice`). «Ver qué cambió» dice en cuatro líneas dónde quedó cada cosa; «Entendido» o la X la cierran para
 * siempre (`POST me/menu-notice`). Se esconde en el momento, sin esperar al servidor.
 */

/** Dónde quedó cada cosa, en el orden en que se lee (`sections.menuNotice.items.<clave>`). */
const CHANGES = ['conversations', 'customers', 'tools', 'search'] as const;

function withoutNotice(me: Me | null | undefined): Me | null | undefined {
    return me ? { ...me, user: { ...me.user, menu_notice: false } } : me;
}

export function useDismissMenuNotice() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ menu_notice: boolean }>('/api/me/menu-notice', {}),
        onMutate: () => {
            qc.setQueryData<Me | null | undefined>(keys.me, withoutNotice);
        },
    });
}

export function MenuNotice() {
    const { t } = useTranslation();
    const { data: me } = useMe();
    const dismiss = useDismissMenuNotice();
    const [open, setOpen] = useState(false);
    const titleId = useId();
    const listId = useId();

    if (me?.user.menu_notice !== true) {
        return null;
    }

    return (
        <section
            aria-labelledby={titleId}
            className="igr:fixed igr:right-4 igr:bottom-[calc(1rem+env(safe-area-inset-bottom))] igr:left-4 igr:z-40 igr:rounded-2xl igr:border igr:bg-card igr:p-4 igr:shadow-lg igr:sm:left-auto igr:sm:w-[360px]"
        >
            <div className="igr:flex igr:items-start igr:gap-3">
                <span className="igr:flex igr:size-9 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-xl igr:bg-brand-soft igr:text-brand-soft-foreground" aria-hidden>
                    <Compass className="igr:size-4.5" />
                </span>
                <div className="igr:min-w-0 igr:flex-1">
                    <h2 id={titleId} className="igr:text-body igr:font-semibold igr:text-foreground">
                        {t('sections.menuNotice.title')}
                    </h2>
                    <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('sections.menuNotice.body')}</p>
                </div>
                <Button variant="ghost" size="icon" className="igr:-mt-1 igr:-mr-1 igr:shrink-0" aria-label={t('sections.menuNotice.close')} onClick={() => dismiss.mutate()}>
                    <X aria-hidden />
                </Button>
            </div>
            {open ? (
                <ul id={listId} className="igr:mt-3 igr:list-disc igr:space-y-1.5 igr:pl-5 igr:text-support igr:text-foreground">
                    {CHANGES.map((key) => (
                        <li key={key}>{t(`sections.menuNotice.items.${key}`)}</li>
                    ))}
                </ul>
            ) : null}
            <div className="igr:mt-3 igr:flex igr:flex-wrap igr:justify-end igr:gap-2">
                <Button variant="ghost" size="sm" aria-expanded={open} aria-controls={open ? listId : undefined} onClick={() => setOpen((v) => !v)}>
                    {t(open ? 'sections.menuNotice.less' : 'sections.menuNotice.more')}
                </Button>
                <Button size="sm" onClick={() => dismiss.mutate()}>
                    {t('sections.menuNotice.ok')}
                </Button>
            </div>
        </section>
    );
}

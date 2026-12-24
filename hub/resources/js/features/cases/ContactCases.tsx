import { ChevronRight, Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardHeading } from '@/components/ui/card';
import { SIDE_ACTION, SideSection } from '@/components/ui/side-section';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { useCasesOf } from './api';
import { isOpen } from './cases';
import { useCaseDoor } from './door';
import type { CaseBrief } from './types';
import { CaseDeadline, CaseStatusBadge } from './words';

/**
 * Los casos de una persona (0.91.0): en su ficha y al lado del chat, los abiertos primero y los demás detrás de un botón. Quien no ha tenido ninguno
 * no ve el apartado. `framed` lo pone en una tarjeta, como las demás de la ficha; `onNew`, con «Abrir un caso» al lado del título.
 */
export function ContactCases({ contact, framed = false, onNew }: { contact: string; framed?: boolean; onNew?: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canSee = useCan('useInbox');
    const cases = useCasesOf(workspace.id, contact, canSee && workspace.connections?.cases === true);
    const [all, setAll] = useState(false);
    const list = cases.data ?? [];
    if (list.length === 0) return null;

    // A la vista, los abiertos. Si no hay, el último: es de lo que va a preguntar.
    const live = list.filter((c) => isOpen(c.status));
    const shown = live.length > 0 ? live : list.slice(0, 1);
    const rest = list.filter((c) => !shown.includes(c));
    const action =
        onNew !== undefined ? (
            <Button variant="ghost" size="sm" className={SIDE_ACTION} onClick={onNew}>
                <Plus aria-hidden />
                {t('cases.new.open')}
            </Button>
        ) : undefined;
    const body = (
        <>
            <ul className="igr:-mx-2">
                {[...shown, ...(all ? rest : [])].map((c) => (
                    <li key={c.number}>
                        <CaseLine c={c} />
                    </li>
                ))}
            </ul>
            {rest.length > 0 ? (
                <Button variant="link" size="sm" className="igr:h-8 igr:text-caption igr:pointer-coarse:h-10" aria-expanded={all} onClick={() => setAll(!all)}>
                    {all ? t('cases.seeLess') : t('cases.history.all', { count: rest.length })}
                </Button>
            ) : null}
        </>
    );
    if (framed) {
        return (
            <Card data-testid="contact-cases">
                <CardHeading as="h3" title={t('cases.title')} action={action} className="igr:pb-1 igr:sm:pb-1" />
                <div className="igr:px-4 igr:pb-3 igr:sm:px-5 igr:sm:pb-4">{body}</div>
            </Card>
        );
    }
    return (
        <SideSection title={t('cases.title')} data-testid="contact-cases" action={action}>
            {body}
        </SideSection>
    );
}

/** Uno: su número, de qué es, para cuándo y en qué va. El que no se puede ver dice quién lo tiene y no se abre. */
function CaseLine({ c }: { c: CaseBrief }) {
    const { t } = useTranslation();
    const [, look] = useCaseDoor();
    const id = c.id;
    const line = (
        <>
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:block igr:truncate igr:font-medium">
                    {t('cases.number', { number: c.number })}
                    {c.title !== '' ? ` · ${c.title}` : ` · ${t(`cases.kinds.${c.kind}`)}`}
                </span>
                <span className="igr:block igr:text-caption">{id === null && c.owner?.name ? <span className="igr:text-muted-foreground">{t('cases.ownerIs', { name: c.owner.name })}</span> : <CaseDeadline c={c} />}</span>
            </span>
            <CaseStatusBadge c={c} className="igr:shrink-0" />
            {id !== null ? <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden /> : null}
        </>
    );
    const shape = 'igr:flex igr:min-h-11 igr:w-full igr:items-center igr:gap-2 igr:rounded-md igr:px-2 igr:py-1.5 igr:text-left igr:text-support';
    if (id === null) return <p className={shape}>{line}</p>;
    return (
        <button type="button" onClick={() => look(id)} className={cn(shape, 'igr:transition-colors igr:outline-none igr:hover:bg-accent/60 igr:focus-visible:ring-2 igr:focus-visible:ring-ring')}>
            {line}
        </button>
    );
}

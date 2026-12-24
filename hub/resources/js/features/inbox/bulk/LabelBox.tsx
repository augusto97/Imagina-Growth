import { Check, Loader2, Minus, Plus } from 'lucide-react';
import { type KeyboardEvent, type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DropdownMenuContent } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { MAYBE_PERSONAL_LABEL } from '@/features/contacts/relationship';
import { useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { useInboxLabels } from '../api';
import { labelChoices } from '../lib';

const ROW = 'igr:flex igr:min-h-9 igr:w-full igr:items-center igr:gap-2 igr:rounded-md igr:px-2 igr:py-1.5 igr:text-left igr:text-support igr:outline-none igr:hover:bg-accent igr:focus-visible:bg-accent igr:disabled:opacity-60 igr:pointer-coarse:min-h-10';

/** Una etiqueta como se lee: la que pone la app sola tiene su propio nombre. */
export function useLabelName(): (label: string) => string {
    const { t } = useTranslation();
    return (label) => (label === MAYBE_PERSONAL_LABEL ? t('inbox.personal.maybeBadge') : label);
}

/**
 * El cuadro para elegir varias etiquetas antes de guardar (0.88.0): las que ya usa el equipo, con un buscador que también crea la que falte.
 * Quien lo usa dice cómo está cada una y qué hace un toque. Es un cuadro, no un menú: las teclas son suyas, salvo Escape.
 */
export function LabelBox({
    title,
    side = 'bottom',
    first,
    state,
    note,
    blocked,
    canAdd,
    onToggle,
    onAdd,
    onDone,
    children,
}: {
    title: string;
    side?: 'top' | 'bottom';
    /** Las que salen de primeras: las que tienen los chats o las que se acaban de elegir. */
    first: readonly string[];
    state: (label: string) => boolean | 'mixed';
    note?: (label: string) => string | null;
    /** No se puede tocar: se está guardando o ya no cabe otra. */
    blocked: (label: string) => boolean;
    /** Cabe una más. */
    canAdd: boolean;
    onToggle: (label: string) => void;
    onAdd: (label: string) => void;
    /** Enter sin nada escrito. */
    onDone: () => void;
    children?: ReactNode;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const touch = useMedia('(pointer: coarse)');
    const name = useLabelName();
    const [text, setText] = useState('');
    const known = useInboxLabels(workspace.id, true);
    const { options, create } = labelChoices(first, known.data ?? [], text);
    const add = (label: string) => {
        onAdd(label);
        setText('');
    };
    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key !== 'Enter' || e.nativeEvent.isComposing) return;
        e.preventDefault();
        // Enter pone la que se escribió; sin nada escrito, termina.
        if (text.trim() === '') onDone();
        else if (!canAdd) return;
        else if (create !== null) add(create);
        else if (options[0] !== undefined && state(options[0]) !== true) add(options[0]);
    };
    return (
        <DropdownMenuContent side={side} align="start" role="dialog" aria-labelledby={undefined} aria-label={title} collisionPadding={8} className="igr:w-72 igr:max-w-[calc(100vw-1rem)] igr:p-2">
            <div onKeyDown={(e) => (e.key === 'Escape' ? undefined : e.stopPropagation())} className="igr:flex igr:flex-col igr:gap-1.5">
                {/* Con el dedo, el teclado taparía las etiquetas: casi siempre se elige una de las que ya hay. */}
                <Input autoFocus={!touch} aria-label={t('inbox.labels.field')} placeholder={t('inbox.labels.placeholder')} maxLength={32} value={text} onChange={(e) => setText(e.target.value)} onKeyDown={onKeyDown} className="igr:h-9" />
                <div role="group" aria-label={t('inbox.chat.labels')} className="igr:max-h-60 igr:overflow-y-auto">
                    {options.map((label) => {
                        const on = state(label);
                        const more = note?.(label) ?? null;
                        return (
                            <button key={label} type="button" role="checkbox" aria-checked={on} disabled={blocked(label)} onClick={() => onToggle(label)} className={ROW}>
                                <span aria-hidden className={cn('igr:flex igr:size-4 igr:shrink-0 igr:items-center igr:justify-center igr:rounded igr:border', on === false ? 'igr:border-input' : 'igr:border-primary igr:bg-primary igr:text-primary-foreground')}>
                                    {on === true ? <Check className="igr:size-3" /> : on === 'mixed' ? <Minus className="igr:size-3" /> : null}
                                </span>
                                <span className="igr:min-w-0 igr:flex-1">
                                    <span className="igr:block igr:truncate">{name(label)}</span>
                                    {more !== null ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{more}</span> : null}
                                </span>
                            </button>
                        );
                    })}
                    {create !== null && canAdd ? (
                        <button type="button" onClick={() => add(create)} className={cn(ROW, 'igr:font-medium igr:text-primary')}>
                            <Plus className="igr:size-4 igr:shrink-0" aria-hidden />
                            <span className="igr:min-w-0 igr:truncate">{t('inbox.labels.create', { label: create })}</span>
                        </button>
                    ) : null}
                    {known.isPending ? (
                        <p className="igr:flex igr:items-center igr:gap-2 igr:px-2 igr:py-1.5 igr:text-caption igr:text-muted-foreground">
                            <Loader2 className="igr:size-3.5 igr:animate-spin" aria-hidden />
                            {t('inbox.labels.loading')}
                        </p>
                    ) : options.length === 0 && create === null ? (
                        <p className="igr:px-2 igr:py-1.5 igr:text-caption igr:text-muted-foreground">{t('inbox.labels.empty')}</p>
                    ) : null}
                </div>
                {children}
            </div>
        </DropdownMenuContent>
    );
}

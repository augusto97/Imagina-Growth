import { Check, Loader2, Minus, Plus } from 'lucide-react';
import { type KeyboardEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DropdownMenuContent } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { MAYBE_PERSONAL_LABEL } from '@/features/contacts/relationship';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { useInboxLabels } from '../api';
import { labelChoices } from '../lib';
import { type LabelChange, labelCounts, labelsBody, labelState, nextChange } from './labels';
import type { PicksControl } from './usePicks';

/** Lo más que se pone de una vez (`labels_add` del hub). */
const MAX_ADD = 10;

/**
 * Las etiquetas de los chats elegidos: se ve cuál tienen todos, cuál algunos y cuál ninguno, se cambian varias y se guardan de una vez. En
 * un solo chat cada toque guarda (`LabelsMenu`); aquí cada uno sería otra vuelta por todos.
 */
export function BulkLabels({ bulk }: { bulk: PicksControl }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { chosen, count, run, busy } = bulk;
    const [text, setText] = useState('');
    const [changes, setChanges] = useState<ReadonlyMap<string, LabelChange>>(new Map());
    const known = useInboxLabels(workspace.id, true);
    const counts = labelCounts(chosen);
    const fresh = [...changes.keys()].filter((l) => !counts.has(l));
    const { options, create } = labelChoices([...fresh, ...counts.keys()], known.data ?? [], text);
    const name = (label: string) => (label === MAYBE_PERSONAL_LABEL ? t('inbox.personal.maybeBadge') : label);
    const saving = busy === 'labels';
    const full = [...changes.values()].filter((c) => c === 'add').length >= MAX_ADD;
    const put = (label: string, change: LabelChange | undefined) => {
        const next = new Map(changes);
        if (change === undefined) next.delete(label);
        else next.set(label, change);
        setChanges(next);
    };
    const add = (label: string) => {
        put(label, 'add');
        setText('');
    };
    const save = () => (changes.size > 0 ? run({ action: 'labels', ...labelsBody(changes) }) : undefined);
    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key !== 'Enter' || e.nativeEvent.isComposing) return;
        e.preventDefault();
        // Enter pone la que se escribió; sin nada escrito, guarda.
        if (text.trim() === '') save();
        else if (create !== null) add(create);
        else if (options[0] !== undefined && labelState(counts.get(options[0]) ?? 0, chosen.length, changes.get(options[0])) !== true) add(options[0]);
    };
    return (
        // Es un cuadro con buscador, no un menú: las teclas son suyas, salvo Escape.
        <DropdownMenuContent side="top" align="start" role="dialog" aria-labelledby={undefined} aria-label={t('inboxBulk.labels.title', { count })} className="igr:w-72 igr:max-w-[calc(100vw-1rem)] igr:p-2">
            <div onKeyDown={(e) => (e.key === 'Escape' ? undefined : e.stopPropagation())} className="igr:flex igr:flex-col igr:gap-1.5">
                {/* Con el dedo, el teclado taparía las etiquetas: casi siempre se elige una de las que ya hay. */}
                <Input autoFocus={!bulk.touch} aria-label={t('inbox.labels.field')} placeholder={t('inbox.labels.placeholder')} maxLength={32} value={text} onChange={(e) => setText(e.target.value)} onKeyDown={onKeyDown} className="igr:h-9" />
                <div role="group" aria-label={t('inbox.chat.labels')} className="igr:max-h-60 igr:overflow-y-auto">
                    {options.map((label) => {
                        const has = counts.get(label) ?? 0;
                        const change = changes.get(label);
                        const state = labelState(has, chosen.length, change);
                        return (
                            <button
                                key={label}
                                type="button"
                                role="checkbox"
                                aria-checked={state}
                                disabled={saving || (full && nextChange(has, chosen.length, change) === 'add')}
                                onClick={() => put(label, nextChange(has, chosen.length, change))}
                                className="igr:flex igr:min-h-9 igr:w-full igr:items-center igr:gap-2 igr:rounded-md igr:px-2 igr:py-1.5 igr:text-left igr:text-support igr:outline-none igr:hover:bg-accent igr:focus-visible:bg-accent igr:disabled:opacity-60 igr:pointer-coarse:min-h-10"
                            >
                                <span
                                    aria-hidden
                                    className={cn(
                                        'igr:flex igr:size-4 igr:shrink-0 igr:items-center igr:justify-center igr:rounded igr:border',
                                        state === false ? 'igr:border-input' : 'igr:border-primary igr:bg-primary igr:text-primary-foreground',
                                    )}
                                >
                                    {state === true ? <Check className="igr:size-3" /> : state === 'mixed' ? <Minus className="igr:size-3" /> : null}
                                </span>
                                <span className="igr:min-w-0 igr:flex-1">
                                    <span className="igr:block igr:truncate">{name(label)}</span>
                                    {state === 'mixed' ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('inboxBulk.labels.some', { count: has, total: chosen.length })}</span> : null}
                                </span>
                            </button>
                        );
                    })}
                    {create !== null && !full ? (
                        <button
                            type="button"
                            disabled={saving}
                            onClick={() => add(create)}
                            className="igr:flex igr:min-h-9 igr:w-full igr:items-center igr:gap-2 igr:rounded-md igr:px-2 igr:py-1.5 igr:text-left igr:text-support igr:font-medium igr:text-primary igr:outline-none igr:hover:bg-accent igr:focus-visible:bg-accent igr:disabled:opacity-60 igr:pointer-coarse:min-h-10"
                        >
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
                <Button size="sm" disabled={changes.size === 0} loading={saving} onClick={save}>
                    {t('inboxBulk.labels.save')}
                </Button>
            </div>
        </DropdownMenuContent>
    );
}

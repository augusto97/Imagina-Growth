import { Check, Loader2, Plus, Tag } from 'lucide-react';
import { type KeyboardEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DropdownMenu, DropdownMenuContent, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { MAYBE_PERSONAL_LABEL } from '@/features/contacts/relationship';
import { useConversationActions, useInboxLabels } from './api';
import { labelChoices, MAX_LABELS } from './lib';
import type { ConversationDetail } from './types';

/**
 * Las etiquetas del chat (0.81.0; antes, un campo separado por comas): las que tiene, las que ya usa tu equipo para no
 * escribirlas otra vez y crear una nueva. Cada toque manda solo ese cambio, así dos personas a la vez no se borran las
 * suyas.
 */
export function LabelsMenu({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { labels } = useConversationActions(workspace.id, c.id);
    const [open, setOpen] = useState(false);
    const [text, setText] = useState('');
    const known = useInboxLabels(workspace.id, open);
    const name = (label: string) => (label === MAYBE_PERSONAL_LABEL ? t('inbox.personal.maybeBadge') : label);
    const { options, create } = labelChoices(c.labels, known.data ?? [], text);
    const full = c.labels.length >= MAX_LABELS;
    const change = (body: { add?: string[]; remove?: string[] }) => labels.mutate(body, { onSuccess: () => setText(''), onError: (e) => toast.error(errorMessage(e, t)) });
    const toggle = (label: string) => change(c.labels.includes(label) ? { remove: [label] } : { add: [label] });
    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key !== 'Enter' || e.nativeEvent.isComposing) return;
        e.preventDefault();
        if (labels.isPending || text.trim() === '') return;
        // Enter pone lo que se escribió; con una que ya tiene, no hace nada (quitarla es un toque a propósito).
        if (create !== null) change({ add: [create] });
        else if (options[0] !== undefined && !c.labels.includes(options[0])) change({ add: [options[0]] });
    };
    return (
        <DropdownMenu open={open} onOpenChange={setOpen}>
            <DropdownMenuTrigger asChild aria-haspopup="dialog">
                <button
                    type="button"
                    aria-label={c.labels.length > 0 ? `${t('inbox.chat.labels')}: ${c.labels.map(name).join(', ')}` : t('inbox.chat.labelsPlaceholder')}
                    className={cn(
                        'igr:flex igr:h-6 igr:max-w-72 igr:min-w-0 igr:items-center igr:gap-1 igr:rounded-md igr:px-1.5 igr:text-caption igr:font-medium igr:outline-none igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:ring-inset',
                        c.labels.length === 0 && 'igr:text-muted-foreground igr:hover:text-foreground',
                    )}
                >
                    <Tag className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                    <span className="igr:truncate">{c.labels.length > 0 ? c.labels.map(name).join(', ') : t('inbox.chat.labelsPlaceholder')}</span>
                </button>
            </DropdownMenuTrigger>
            {/* Es un cuadro con buscador, no un menú: las teclas son suyas, salvo Escape. */}
            <DropdownMenuContent align="start" role="dialog" aria-labelledby={undefined} aria-label={t('inbox.chat.labels')} collisionPadding={8} className="igr:w-72 igr:max-w-[calc(100vw-1rem)] igr:p-2">
                <div onKeyDown={(e) => (e.key === 'Escape' ? undefined : e.stopPropagation())}>
                    <Input
                        autoFocus
                        aria-label={t('inbox.labels.field')}
                        placeholder={t('inbox.labels.placeholder')}
                        maxLength={32}
                        value={text}
                        onChange={(e) => setText(e.target.value)}
                        onKeyDown={onKeyDown}
                        className="igr:h-9"
                    />
                    <div role="group" aria-label={t('inbox.chat.labels')} aria-busy={labels.isPending} className="igr:mt-1.5 igr:max-h-60 igr:overflow-y-auto">
                        {options.map((label) => {
                            const on = c.labels.includes(label);
                            return (
                                <button
                                    key={label}
                                    type="button"
                                    role="checkbox"
                                    aria-checked={on}
                                    disabled={labels.isPending || (full && !on)}
                                    onClick={() => toggle(label)}
                                    className="igr:flex igr:min-h-9 igr:w-full igr:items-center igr:gap-2 igr:rounded-md igr:px-2 igr:py-1.5 igr:text-left igr:text-support igr:outline-none igr:hover:bg-accent igr:focus-visible:bg-accent igr:disabled:opacity-60"
                                >
                                    <span aria-hidden className={cn('igr:flex igr:size-4 igr:shrink-0 igr:items-center igr:justify-center igr:rounded igr:border', on ? 'igr:border-primary igr:bg-primary igr:text-primary-foreground' : 'igr:border-input')}>
                                        {on ? <Check className="igr:size-3" /> : null}
                                    </span>
                                    <span className="igr:min-w-0 igr:flex-1 igr:truncate">{name(label)}</span>
                                </button>
                            );
                        })}
                        {create !== null && !full ? (
                            <button
                                type="button"
                                disabled={labels.isPending}
                                onClick={() => change({ add: [create] })}
                                className="igr:flex igr:min-h-9 igr:w-full igr:items-center igr:gap-2 igr:rounded-md igr:px-2 igr:py-1.5 igr:text-left igr:text-support igr:font-medium igr:text-primary igr:outline-none igr:hover:bg-accent igr:focus-visible:bg-accent igr:disabled:opacity-60"
                            >
                                <Plus className="igr:size-4 igr:shrink-0" aria-hidden />
                                <span className="igr:min-w-0 igr:truncate">{t('inbox.labels.create', { label: create })}</span>
                            </button>
                        ) : null}
                        {known.isPending && open ? (
                            <p className="igr:flex igr:items-center igr:gap-2 igr:px-2 igr:py-1.5 igr:text-caption igr:text-muted-foreground">
                                <Loader2 className="igr:size-3.5 igr:animate-spin" aria-hidden />
                                {t('inbox.labels.loading')}
                            </p>
                        ) : options.length === 0 && create === null ? (
                            <p className="igr:px-2 igr:py-1.5 igr:text-caption igr:text-muted-foreground">{t('inbox.labels.empty')}</p>
                        ) : null}
                    </div>
                    {full ? <p className="igr:px-2 igr:pt-1.5 igr:text-caption igr:text-muted-foreground">{t('inbox.labels.full', { count: MAX_LABELS })}</p> : null}
                </div>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

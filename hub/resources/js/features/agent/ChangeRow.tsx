import { Check, Pencil, Undo2, X } from 'lucide-react';
import { type ReactNode, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input, Textarea } from '@/components/ui/input';
import { cn } from '@/lib/cn';
import { changeShape } from './logic';
import { type ChangeDraft, type ChangeDrafts, draftedChange, editableQuestion } from './training';
import type { ProposalChange } from './types';
import { type DiffPart, wordDiff } from './wordDiff';

/*
 * Un cambio en lo que sabe el agente, con el antes y el después. Lo usan «Por revisar», «Entrenar» y «Corregir» en el chat (0.87.0):
 * va aparte para que el chat no baje las pantallas del agente.
 */

/** Dónde, cómo está y cómo quedaría, con las palabras que cambian resaltadas. */
export function ChangeRow({ change: c }: { change: ProposalChange }) {
    const { t } = useTranslation();
    const shape = changeShape(c);
    const diff = useMemo(() => (shape === 'edit' ? wordDiff(c.before ?? '', c.after ?? '') : null), [shape, c.before, c.after]);
    return (
        <div className="igr:overflow-hidden igr:rounded-lg igr:border">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:bg-muted/40 igr:px-3 igr:py-1.5 igr:text-caption">
                <Badge variant={shape === 'delete' ? 'destructive' : shape === 'create' ? 'success' : 'info'}>{t(`agent.proposals.op.${shape}`)}</Badge>
                <span className="igr:text-muted-foreground">{t(`agent.items.${c.type}`, { defaultValue: t('agent.items.other') })}</span>
                {c.label && c.type !== 'rule' ? <span className="igr:min-w-0 igr:truncate igr:font-medium">{c.label}</span> : null}
            </div>
            {c.question && c.question !== c.label ? <p className="igr:px-3 igr:pt-2 igr:text-caption igr:font-medium">{c.question}</p> : null}
            {c.before !== null && shape !== 'create' ? (
                <p className="igr:flex igr:gap-2 igr:bg-destructive-soft igr:px-3 igr:py-2 igr:text-support igr:text-muted-foreground">
                    <span className="igr:font-mono igr:text-destructive" aria-hidden>
                        −
                    </span>
                    <span className="igr:sr-only">{t('agent.proposals.before')}</span>
                    <span className={cn('igr:min-w-0 igr:whitespace-pre-line igr:break-words', shape === 'delete' && 'igr:line-through igr:decoration-destructive-line')}>
                        {diff ? <Marked parts={diff.before} className="igr:bg-destructive/15" /> : c.before}
                    </span>
                </p>
            ) : null}
            {c.after !== null && shape !== 'delete' ? (
                <p className="igr:flex igr:gap-2 igr:bg-success-soft igr:px-3 igr:py-2 igr:text-support">
                    <span className="igr:font-mono igr:text-success" aria-hidden>
                        +
                    </span>
                    <span className="igr:sr-only">{t('agent.proposals.after')}</span>
                    <span className="igr:min-w-0 igr:whitespace-pre-line igr:break-words">{diff ? <Marked parts={diff.after} className="igr:bg-success/20 igr:font-medium" /> : c.after}</span>
                </p>
            ) : null}
        </div>
    );
}

/** El texto con lo que cambia resaltado. Es un apoyo para la vista: el lector de pantalla ya dice «Antes» y «Después». */
export function Marked({ parts, className }: { parts: DiffPart[]; className: string }): ReactNode {
    return parts.map((p, i) =>
        p.changed ? (
            <span key={i} className={cn('igr:rounded-sm igr:text-foreground', className)}>
                {p.text}
            </span>
        ) : (
            p.text
        ),
    );
}

/** Los cambios que propone la IA: con `editable`, cada uno se corrige o se quita antes de aplicarlos. */
export function ChangeList({ changes, drafts = {}, editable, onDraft }: { changes: ProposalChange[]; drafts?: ChangeDrafts; editable: boolean; onDraft?: (index: number, patch: Partial<ChangeDraft>) => void }) {
    const { t } = useTranslation();
    const [editing, setEditing] = useState<number | null>(null);
    return (
        <ul className="igr:space-y-2">
            {changes.map((c, i) => {
                const d = drafts[i];
                const skipped = Boolean(d?.skip);
                return (
                    <li key={i} className={cn('igr:space-y-1.5', skipped && 'igr:opacity-50')}>
                        <ChangeRow change={draftedChange(c, d)} />
                        {editable && editing === i && !skipped ? (
                            <div className="igr:space-y-1.5 igr:rounded-lg igr:bg-muted/40 igr:p-2">
                                {editableQuestion(c) ? (
                                    <Input
                                        value={d?.question ?? c.question ?? ''}
                                        onChange={(e) => onDraft?.(i, { question: e.target.value })}
                                        maxLength={500}
                                        aria-label={t('agent.train.changes.question')}
                                        placeholder={t('agent.train.changes.question')}
                                    />
                                ) : null}
                                {c.after !== null ? (
                                    <Textarea value={d?.text ?? c.after} onChange={(e) => onDraft?.(i, { text: e.target.value })} rows={3} maxLength={5000} aria-label={t('agent.train.changes.text')} />
                                ) : null}
                                <Button type="button" size="sm" variant="outline" onClick={() => setEditing(null)}>
                                    <Check aria-hidden />
                                    {t('agent.train.changes.doneEditing')}
                                </Button>
                            </div>
                        ) : null}
                        {editable ? (
                            <div className="igr:flex igr:flex-wrap igr:gap-1">
                                {!skipped && c.after !== null && editing !== i ? (
                                    <Button type="button" size="sm" variant="ghost" onClick={() => setEditing(i)}>
                                        <Pencil aria-hidden />
                                        {t('agent.train.changes.edit')}
                                    </Button>
                                ) : null}
                                {changes.length > 1 ? (
                                    <Button type="button" size="sm" variant="ghost" onClick={() => onDraft?.(i, { skip: !skipped })}>
                                        {skipped ? <Undo2 aria-hidden /> : <X aria-hidden />}
                                        {skipped ? t('agent.train.changes.keep') : t('agent.train.changes.skip')}
                                    </Button>
                                ) : null}
                            </div>
                        ) : null}
                    </li>
                );
            })}
        </ul>
    );
}

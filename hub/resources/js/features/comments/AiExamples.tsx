import { BookOpen, CornerDownRight, Pencil, Plus, Trash2, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardFooter, CardHeading } from '@/components/ui/card';
import { ChipGroup } from '@/components/ui/chip';
import { Field } from '@/components/ui/field';
import { Textarea } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { TOUCH_LINE } from '@/components/ui/touch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { type CommentAiPageData, type CommentExample, GROWS, newExample, type PageProblems, unknownFigures, useShown } from './aiPage';
import { Suggestion } from './AiVoice';

/** Lo que sabe el agente: donde se completan la ficha, las preguntas frecuentes y los documentos. */
const knowledgePath = (ws: string) => `/w/${ws}/bandeja/agente?seccion=conocimiento`;

/**
 * «Ejemplos de cómo responder»: se leen como una conversación (lo que comentan y lo que se responde) y se cambian en el mismo lugar.
 * `editing`, los que están abiertos; al guardar vuelven a leerse. Uno a medias dice qué le falta.
 */
export function ExamplesCard({
    data,
    examples,
    problems,
    tried,
    editing,
    onEditing,
    onChange,
}: {
    data: CommentAiPageData;
    examples: CommentExample[];
    problems: PageProblems['examples'];
    tried: boolean;
    editing: string[];
    onEditing: (ids: string[]) => void;
    onChange: (examples: CommentExample[]) => void;
}) {
    const { t } = useTranslation();
    /** El que se acaba de abrir: el cursor va a lo que le falta. */
    const [fresh, setFresh] = useState<string | null>(null);
    const canEdit = data.can_edit;
    const full = examples.length >= data.limits.examples;
    const open = (example: CommentExample) => {
        setFresh(example.id);
        onEditing([...editing, example.id]);
    };
    const add = (comment = '') => {
        const example = newExample(comment);
        onChange([...examples, example]);
        open(example);
    };
    return (
        <Card id="ejemplos" className="igr:scroll-mt-4 igr:overflow-hidden">
            <CardHeading
                title={t('comments.ai.examples.title')}
                description={t('comments.ai.examples.description')}
                action={
                    canEdit && examples.length > 0 && !full ? (
                        <Button type="button" size="sm" variant="outline" onClick={() => add()}>
                            <Plus />
                            {t('comments.ai.examples.add')}
                        </Button>
                    ) : null
                }
            />
            {examples.length > 0 ? (
                <ul className={CARD_ROWS}>
                    {examples.map((example) => {
                        const missing = tried ? problems[example.id] : undefined;
                        return (
                            <li key={example.id} className="igr:px-4 igr:py-3.5 igr:sm:px-5" data-testid="ai-example">
                                {canEdit && (editing.includes(example.id) || missing !== undefined) ? (
                                    <ExampleForm
                                        example={example}
                                        limits={data.limits}
                                        missing={missing}
                                        focus={fresh === example.id}
                                        onChange={(next) => onChange(examples.map((e) => (e.id === next.id ? next : e)))}
                                        onDone={() => onEditing(editing.filter((id) => id !== example.id))}
                                        onRemove={() => onChange(examples.filter((e) => e.id !== example.id))}
                                    />
                                ) : (
                                    <ExampleText example={example} unknown={unknownFigures(data, example)} canEdit={canEdit} onEdit={() => open(example)} onRemove={() => onChange(examples.filter((e) => e.id !== example.id))} />
                                )}
                            </li>
                        );
                    })}
                </ul>
            ) : null}
            {examples.length === 0 && canEdit ? (
                <div className="igr:space-y-2.5 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                    <p className="igr:text-support igr:text-muted-foreground">{t('comments.ai.examples.empty')}</p>
                    <ChipGroup label={t('comments.ai.examples.title')}>
                        {(['praise', 'where', 'price'] as const).map((s) => (
                            <Suggestion key={s} onClick={() => add(t(`comments.ai.examples.starters.${s}`))}>
                                {t(`comments.ai.examples.starters.${s}`)}
                            </Suggestion>
                        ))}
                        <Suggestion onClick={() => add()}>{t('comments.ai.examples.other')}</Suggestion>
                    </ChipGroup>
                </div>
            ) : null}
            {canEdit && full ? <CardFooter className="igr:text-support igr:text-muted-foreground">{t('comments.ai.examples.full', { max: data.limits.examples })}</CardFooter> : null}
        </Card>
    );
}

function ExampleText({ example, unknown, canEdit, onEdit, onRemove }: { example: CommentExample; unknown: string[]; canEdit: boolean; onEdit: () => void; onRemove: () => void }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <div className="igr:flex igr:items-start igr:gap-3">
            <div className="igr:min-w-0 igr:flex-1 igr:space-y-1 igr:text-support">
                <p className="igr:break-words igr:text-muted-foreground">{example.comment}</p>
                <p className="igr:flex igr:gap-2">
                    <CornerDownRight className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                    <span className="igr:min-w-0 igr:font-medium igr:break-words igr:whitespace-pre-line">{example.reply}</span>
                </p>
                {unknown.length > 0 ? (
                    <p className="igr:flex igr:items-start igr:gap-2 igr:pt-1">
                        <TriangleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                        <span>
                            {t('comments.ai.examples.unknown', { figures: new Intl.ListFormat(i18n.language, { type: 'conjunction' }).format(unknown) })}{' '}
                            {canEdit ? (
                                <Link to={knowledgePath(workspace.id)} className={cn('igr:font-medium igr:text-primary igr:hover:underline', TOUCH_LINE)}>
                                    {t('comments.ai.examples.unknownGo')}
                                </Link>
                            ) : null}
                        </span>
                    </p>
                ) : null}
            </div>
            {canEdit ? (
                <div className="igr:-my-1 igr:flex igr:shrink-0">
                    <Button type="button" size="icon" variant="ghost" className="igr:text-muted-foreground" aria-label={t('comments.ai.examples.edit', { comment: example.comment })} title={t('comments.ai.proposal.edit')} onClick={onEdit}>
                        <Pencil />
                    </Button>
                    <Button type="button" size="icon" variant="ghost" className="igr:text-muted-foreground" aria-label={t('comments.ai.examples.remove', { comment: example.comment })} title={t('comments.ai.examples.discard')} onClick={onRemove}>
                        <Trash2 />
                    </Button>
                </div>
            ) : null}
        </div>
    );
}

function ExampleForm({
    example,
    limits,
    missing,
    focus,
    onChange,
    onDone,
    onRemove,
}: {
    example: CommentExample;
    limits: CommentAiPageData['limits'];
    missing: 'comment' | 'reply' | undefined;
    focus: boolean;
    onChange: (example: CommentExample) => void;
    onDone: () => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const box = useShown<HTMLDivElement>(focus);
    const ready = example.comment.trim() !== '' && example.reply.trim() !== '';
    return (
        <div ref={box} className="igr:scroll-mb-32 igr:space-y-3">
            <Field label={t('comments.ai.examples.comment')} error={missing === 'comment' ? t('comments.ai.examples.missing.comment') : undefined}>
                {(field) => <Textarea {...field} rows={2} className={GROWS} maxLength={limits.example_comment} autoFocus={focus && example.comment === ''} value={example.comment} onChange={(e) => onChange({ ...example, comment: e.target.value })} />}
            </Field>
            <Field label={t('comments.ai.examples.reply')} error={missing === 'reply' ? t('comments.ai.examples.missing.reply') : undefined}>
                {(field) => <Textarea {...field} rows={2} className={GROWS} maxLength={limits.example_reply} autoFocus={focus && example.comment !== ''} value={example.reply} onChange={(e) => onChange({ ...example, reply: e.target.value })} />}
            </Field>
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                <Button type="button" size="sm" variant="outline" disabled={!ready} onClick={onDone}>
                    {t('comments.ai.examples.done')}
                </Button>
                <Button type="button" size="sm" variant="ghost" onClick={onRemove}>
                    {t('comments.ai.examples.discard')}
                </Button>
            </div>
        </div>
    );
}

/** «Lo que sabe del negocio»: lo mismo del agente (ficha, preguntas, documentos y productos), o solo la publicación. */
export function KnowsCard({ data, on, onChange }: { data: CommentAiPageData; on: boolean; onChange: (on: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { profile, ...counts } = data.knowledge;
    const list = [
        t('comments.ai.knows.profile', { percent: profile }),
        ...(['faqs', 'documents', 'products'] as const).filter((k) => counts[k] > 0).map((k) => t(`comments.ai.knows.${k}`, { count: counts[k], total: formatNumber(counts[k], workspace.locale) })),
    ];
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('comments.ai.knows.title')} />
            <div className="igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                <Switch checked={on} onCheckedChange={onChange} label={t('comments.ai.knows.use')} description={t(on ? 'comments.ai.knows.on' : 'comments.ai.knows.off')} />
            </div>
            {on ? (
                <CardFooter className="igr:justify-between">
                    <p className="igr:min-w-0 igr:text-support igr:text-muted-foreground igr:tabular-nums">{list.join(' · ')}</p>
                    {data.can_edit ? (
                        <Button asChild size="sm" variant="ghost" className="igr:-my-1 igr:text-primary">
                            <Link to={knowledgePath(workspace.id)}>
                                <BookOpen />
                                {t('comments.ai.knows.complete')}
                            </Link>
                        </Button>
                    ) : null}
                </CardFooter>
            ) : null}
        </Card>
    );
}

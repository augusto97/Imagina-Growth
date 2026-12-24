import { Plus, X } from 'lucide-react';
import { type ReactNode, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ChipGroup } from '@/components/ui/chip';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { Switch } from '@/components/ui/switch';
import { TOUCH_LINE } from '@/components/ui/touch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import {
    addWord,
    ADDRESSES,
    type CommentAiPageLimits,
    type CommentStyle,
    EMOJIS,
    LENGTHS,
    type PageForm,
    PUBLIC_ACTIONS,
    type PublicAction,
    type PublicIntent,
    TONES,
    TOPIC_SUGGESTIONS,
    voiceSample,
} from './aiPage';
import { PublicReply } from './PublicReply';

type Part = { form: PageForm; limits: CommentAiPageLimits; onChange: (next: Partial<CommentStyle>) => void };

const BODY = 'igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5';

/** «Cómo habla en redes»: el tono, el trato, el largo, los emojis y la firma, con una respuesta de muestra que cambia al elegir. */
export function VoiceCard({ form, limits, linkedin, onChange }: Part & { linkedin: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card>
            <CardHeading
                title={t('comments.ai.voice.title')}
                description={
                    <>
                        {t('comments.ai.voice.description')}{' '}
                        <Link to={`/w/${workspace.id}/bandeja/agente?seccion=atiende`} className={cn('igr:font-medium igr:text-primary igr:hover:underline', TOUCH_LINE)}>
                            {t('comments.ai.voice.chat')}
                        </Link>
                    </>
                }
            />
            <div className={cn('igr:space-y-5', BODY)}>
                <figure aria-label={t('comments.ai.sample.title')} className="igr:space-y-2.5 igr:rounded-lg igr:bg-muted/60 igr:p-3 igr:sm:p-4" data-testid="ai-sample">
                    <figcaption className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('comments.ai.sample.title')}</figcaption>
                    <PublicReply comment={t('comments.ai.sample.ask')} reply={voiceSample(t, form)} />
                </figure>
                <fieldset className="igr:min-w-0">
                    <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('comments.ai.voice.tone')}</legend>
                    <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                        {TONES.map((tone) => (
                            <ChoiceCard
                                key={tone}
                                size="sm"
                                name="cai-tone"
                                value={tone}
                                checked={form.tone === tone}
                                onChange={() => onChange({ tone })}
                                title={t(`comments.ai.voice.tones.${tone}`)}
                                description={t(`comments.ai.voice.tonesHelp.${tone}`)}
                            />
                        ))}
                    </div>
                </fieldset>
                {linkedin && form.tone !== 'professional' ? (
                    <Switch size="sm" checked={form.linkedin_formal} onCheckedChange={(linkedin_formal) => onChange({ linkedin_formal })} label={t('comments.ai.voice.linkedinFormal')} description={t('comments.ai.voice.linkedinFormalHelp')} />
                ) : null}
                <div className="igr:space-y-3">
                    <PickRow label={t('comments.ai.voice.address')}>
                        <SegmentedControl size="sm" label={t('comments.ai.voice.address')} value={form.address} onChange={(address) => onChange({ address })} options={ADDRESSES.map((v) => ({ value: v, label: t(`comments.ai.voice.addresses.${v}`) }))} />
                    </PickRow>
                    <PickRow label={t('comments.ai.voice.length')}>
                        <SegmentedControl size="sm" label={t('comments.ai.voice.length')} value={form.length} onChange={(length) => onChange({ length })} options={LENGTHS.map((v) => ({ value: v, label: t(`comments.ai.voice.lengths.${v}`) }))} />
                    </PickRow>
                    <PickRow label={t('comments.ai.voice.emojis')}>
                        <SegmentedControl size="sm" label={t('comments.ai.voice.emojis')} value={form.emojis} onChange={(emojis) => onChange({ emojis })} options={EMOJIS.map((v) => ({ value: v, label: t(`comments.ai.voice.emojiLevels.${v}`) }))} />
                    </PickRow>
                </div>
                <Field label={t('comments.ai.voice.signature')} optional hint={t('comments.ai.voice.signatureHelp')}>
                    {(field) => <Input {...field} className="igr:sm:max-w-72" maxLength={limits.signature} value={form.signature} placeholder={t('comments.ai.voice.signatureExample')} onChange={(e) => onChange({ signature: e.target.value })} />}
                </Field>
            </div>
        </Card>
    );
}

function PickRow({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="igr:flex igr:flex-col igr:gap-1.5 igr:sm:flex-row igr:sm:items-center igr:sm:gap-4">
            <p className="igr:w-24 igr:shrink-0 igr:text-support igr:font-medium">{label}</p>
            {children}
        </div>
    );
}

/** «Qué responde en público»: una fila por clase de comentario. Una queja no se elige: siempre pasa al equipo. */
export function ActionsCard({ form, onChange }: Pick<Part, 'form' | 'onChange'>) {
    const { t } = useTranslation();
    const choice = (intent: PublicIntent, action: PublicAction) => t(`comments.ai.actions.choices.${action === 'answer' && (intent === 'praise' || intent === 'other') ? intent : action}`);
    const row = 'igr:grid igr:gap-x-4 igr:gap-y-2 igr:px-4 igr:py-3 igr:sm:grid-cols-[minmax(0,1fr)_16rem] igr:sm:items-center igr:sm:px-5';
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('comments.ai.actions.title')} description={t('comments.ai.actions.description')} />
            <ul className={CARD_ROWS}>
                {PUBLIC_ACTIONS.map(([intent, actions]) => (
                    <li key={intent} className={row}>
                        <label htmlFor={`cai-action-${intent}`} className="igr:min-w-0">
                            <span className="igr:block igr:text-support igr:font-medium">{t(`comments.ai.actions.intents.${intent}`)}</span>
                            <span className="igr:block igr:text-support igr:text-muted-foreground">{t(`comments.ai.actions.examples.${intent}`)}</span>
                        </label>
                        <Select id={`cai-action-${intent}`} value={form.actions[intent]} onChange={(e) => onChange({ actions: { ...form.actions, [intent]: e.target.value as PublicAction } })}>
                            {actions.map((action) => (
                                <option key={action} value={action}>
                                    {choice(intent, action)}
                                </option>
                            ))}
                        </Select>
                    </li>
                ))}
                <li className={row}>
                    <span className="igr:text-support igr:font-medium">{t('comments.ai.actions.intents.complaint')}</span>
                    <span className="igr:text-support igr:text-muted-foreground">{t('comments.ai.actions.complaint')}</span>
                </li>
            </ul>
        </Card>
    );
}

/** «Lo que evita en público»: temas que no toca, qué hace si aparece uno y las palabras que nunca usa. */
export function AvoidCard({ form, limits, canEdit, onChange }: Part & { canEdit: boolean }) {
    const { t } = useTranslation();
    return (
        <Card>
            <CardHeading title={t('comments.ai.avoid.title')} description={t('comments.ai.avoid.description')} />
            <div className={cn('igr:space-y-6', BODY)}>
                <div className="igr:space-y-4">
                    <WordList
                        label={t('comments.ai.avoid.topics')}
                        example={t('comments.ai.avoid.topicsExample')}
                        words={form.topics}
                        max={limits.topics}
                        length={limits.topic}
                        suggestions={TOPIC_SUGGESTIONS.map((s) => t(`comments.ai.avoid.suggestions.${s}`))}
                        canEdit={canEdit}
                        onChange={(topics) => onChange({ topics })}
                    />
                    {form.topics.length > 0 ? (
                        <div className="igr:flex igr:flex-col igr:gap-1.5 igr:sm:flex-row igr:sm:items-center igr:sm:gap-4">
                            <p className="igr:text-support igr:font-medium">{t('comments.ai.avoid.topicAction')}</p>
                            <SegmentedControl
                                size="sm"
                                label={t('comments.ai.avoid.topicAction')}
                                value={form.topic_action}
                                onChange={(topic_action) => onChange({ topic_action })}
                                options={(['team', 'invite'] as const).map((v) => ({ value: v, label: t(`comments.ai.avoid.topicActions.${v}`) }))}
                            />
                        </div>
                    ) : null}
                </div>
                <WordList
                    label={t('comments.ai.avoid.banned')}
                    hint={t('comments.ai.avoid.bannedHelp')}
                    example={t('comments.ai.avoid.bannedExample')}
                    words={form.banned}
                    max={limits.banned}
                    length={limits.banned_word}
                    canEdit={canEdit}
                    onChange={(banned) => onChange({ banned })}
                />
            </div>
        </Card>
    );
}

/** Una lista corta: se escribe y se agrega con Enter, con el botón o al salir del campo (así no se pierde lo escrito al guardar). */
function WordList({
    label,
    hint,
    example,
    words,
    max,
    length,
    suggestions = [],
    canEdit,
    onChange,
}: {
    label: string;
    hint?: string;
    example: string;
    words: string[];
    max: number;
    length: number;
    suggestions?: string[];
    canEdit: boolean;
    onChange: (words: string[]) => void;
}) {
    const { t } = useTranslation();
    const [text, setText] = useState('');
    const input = useRef<HTMLInputElement>(null);
    const full = words.length >= max;
    const left = full ? [] : suggestions.filter((s) => addWord(words, s, max) !== words);
    const add = () => {
        setText('');
        const next = text.split(',').reduce((list, word) => addWord(list, word, max), words);
        if (next !== words) onChange(next);
    };
    return (
        <div className="igr:space-y-2.5">
            <Field label={label} hint={full ? t('comments.ai.avoid.full', { max }) : hint}>
                {(field) => (
                    <div className="igr:flex igr:gap-2 igr:sm:max-w-md">
                        <Input
                            {...field}
                            ref={input}
                            value={text}
                            maxLength={length}
                            disabled={full}
                            placeholder={example}
                            onChange={(e) => setText(e.target.value)}
                            onBlur={add}
                            onKeyDown={(e) => {
                                if (e.key !== 'Enter') return;
                                e.preventDefault();
                                add();
                            }}
                        />
                        <Button type="button" variant="outline" disabled={text.trim() === ''} onClick={add}>
                            {t('comments.ai.avoid.add')}
                        </Button>
                    </div>
                )}
            </Field>
            {words.length > 0 ? (
                <ul className="igr:flex igr:flex-wrap igr:gap-1.5">
                    {words.map((word) => (
                        <li key={word} className="igr:flex igr:min-w-0 igr:items-center igr:gap-0.5 igr:rounded-full igr:border igr:bg-secondary igr:pr-1 igr:pl-3 igr:text-support igr:font-medium">
                            <span className={cn('igr:min-w-0 igr:py-1 igr:break-words', !canEdit && 'igr:pr-2')}>{word}</span>
                            {canEdit ? (
                                <button
                                    type="button"
                                    aria-label={t('comments.ai.avoid.remove', { word })}
                                    className="igr:relative igr:grid igr:size-6 igr:shrink-0 igr:place-items-center igr:rounded-full igr:text-muted-foreground igr:transition-colors igr:hover:bg-accent igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:pointer-coarse:size-10"
                                    onClick={(e) => {
                                        onChange(words.filter((w) => w !== word));
                                        // Con el teclado, el foco sigue en la lista; con el dedo no se abre el teclado del celular.
                                        if (e.detail === 0) input.current?.focus();
                                    }}
                                >
                                    <X className="igr:size-3.5" aria-hidden />
                                </button>
                            ) : null}
                        </li>
                    ))}
                </ul>
            ) : null}
            {canEdit && left.length > 0 ? (
                <ChipGroup label={t('comments.ai.avoid.suggested')} className="igr:items-center">
                    <span className="igr:text-caption igr:text-muted-foreground" aria-hidden>
                        {t('comments.ai.avoid.suggested')}
                    </span>
                    {left.map((s) => (
                        <Suggestion key={s} onClick={() => onChange(addWord(words, s, max))}>
                            {s}
                        </Suggestion>
                    ))}
                </ChipGroup>
            ) : null}
        </div>
    );
}

/** Algo que se puede sumar con un toque, sin escribirlo. */
export function Suggestion({ children, onClick }: { children: ReactNode; onClick: () => void }) {
    return (
        <Button type="button" size="sm" variant="outline" className="igr:rounded-full igr:font-normal" onClick={onClick}>
            <Plus className="igr:text-muted-foreground" />
            {children}
        </Button>
    );
}

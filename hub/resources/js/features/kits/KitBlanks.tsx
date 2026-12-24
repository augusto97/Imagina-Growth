import { Bot, Check, MessageCircle, Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Field } from '@/components/ui/field';
import { BoxFold } from '@/components/ui/fold';
import { Textarea } from '@/components/ui/input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { Filled, type KitWords } from './Filled';
import { capital, chipsOn, freeText, replyWith, tapChip } from './logic';
import type { KitBlank, KitPart } from './types';

/** El tope de un dato en el servidor (`KitAnswers::MAX`): entra en medio de una frase. */
const MAX = 600;

/** Lo que el dato hace, mientras se escribe: la respuesta que recibirá un cliente, con el dato ya puesto. */
function ReplyPreview({ blank, parts, words }: { blank: KitBlank; parts: KitPart[]; words: KitWords }) {
    const { t } = useTranslation();
    const reply = replyWith(parts, blank.key);
    if (reply === null) return null;
    return (
        <div className="igr:mt-2 igr:rounded-xl igr:bg-muted/60 igr:p-3">
            <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                <Bot className="igr:mt-px igr:size-3.5 igr:shrink-0 igr:text-primary" aria-hidden />
                {reply.question !== null ? t('kits.blanks.replyTo', { question: reply.question }) : t('kits.blanks.reply')}
            </p>
            <p className="igr:mt-1.5 igr:w-fit igr:max-w-full igr:rounded-2xl igr:rounded-tl-md igr:border igr:bg-card igr:px-3 igr:py-2 igr:text-support igr:text-foreground">
                <Filled text={reply.text} words={words} />
            </p>
        </div>
    );
}

/** Lo que más se responde, con un toque: en el celular casi no hay que escribir. */
function Taps({ blank, value, onTap }: { blank: KitBlank; value: string; onTap: (text: string) => void }) {
    const { t } = useTranslation();
    const { locale } = useWorkspace().workspace;
    const on = chipsOn(value, blank.chips);
    // Lo que la persona escribió con sus palabras no se le quita: quedan los que le faltan.
    const shown = freeText(value, blank.chips, locale) ? blank.chips.filter((c) => !on.includes(c)) : blank.chips;
    if (shown.length === 0) return null;
    return (
        <ChipGroup label={t('kits.blanks.taps', { question: blank.question })}>
            {shown.map((chip) => (
                <Chip key={chip} pressed={on.includes(chip)} icon={on.includes(chip) ? Check : Plus} onClick={() => onTap(tapChip(value, chip, blank.chips, locale))} className="igr:h-auto igr:min-h-8 igr:max-w-full igr:py-1 igr:text-left igr:whitespace-normal igr:max-md:min-h-10">
                    {capital(chip)}
                </Chip>
            ))}
        </ChipGroup>
    );
}

function BlankField({ blank, value, onChange, active, onFocus, parts, words }: { blank: KitBlank; value: string; onChange: (text: string) => void; active: boolean; onFocus: () => void; parts: KitPart[]; words: KitWords }) {
    const { t } = useTranslation();
    const tap = (text: string) => {
        onFocus();
        onChange(text);
    };
    // De dónde salió lo que ya se sabe o, si falta, cómo se responde: los toques ya lo muestran.
    const help = blank.value !== '' ? (blank.source ? t(`kits.blanks.source.${blank.source}`) : null) : blank.chips.length === 0 ? t('kits.blanks.example', { example: blank.example }) : null;
    const note = blank.note ? t('kits.blanks.note', { text: blank.note }) : null;
    return (
        <div>
            <Field
                label={blank.question}
                hint={
                    help !== null && note !== null ? (
                        <>
                            {help}
                            <span className="igr:mt-0.5 igr:block">{note}</span>
                        </>
                    ) : (
                        (help ?? note)
                    )
                }
            >
                {(field) => (
                    <>
                        <Textarea {...field} rows={2} maxLength={MAX} value={value} onFocus={onFocus} onChange={(e) => onChange(e.target.value)} className="igr:min-h-11 igr:max-h-60 igr:scroll-mb-32 igr:[field-sizing:content]" />
                        <Taps blank={blank} value={value} onTap={tap} />
                    </>
                )}
            </Field>
            {active && value.trim() !== '' ? <ReplyPreview blank={blank} parts={parts} words={words} /> : null}
        </div>
    );
}

/**
 * «Completa estos 7 datos» (0.89.0): solo lo que nadie más sabe. Se escribe una vez y llena los espacios de todos los textos; debajo
 * de cada uno, la respuesta que va a recibir un cliente. Lo que ya se sabía va plegado, con de dónde salió.
 */
export function KitBlanks({ blanks, asked, typed, onType, parts, words, base }: { blanks: KitBlank[]; asked: ReadonlySet<string>; typed: Record<string, string>; onType: (key: string, text: string) => void; parts: KitPart[]; words: KitWords; base: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [active, setActive] = useState<string | null>(null);
    const pending = blanks.filter((b) => asked.has(b.key));
    const known = blanks.filter((b) => !asked.has(b.key));
    const names = useMemo(() => new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(known.map((b) => b.label.toLocaleLowerCase(workspace.locale))), [known, workspace.locale]);
    const field = (blank: KitBlank) => (
        <BlankField key={blank.key} blank={blank} value={typed[blank.key] ?? blank.value} onChange={(text) => onType(blank.key, text)} active={active === blank.key} onFocus={() => setActive(blank.key)} parts={parts} words={words} />
    );
    const hours = (blank: KitBlank) => (
        <div key={blank.key}>
            <p className="igr:text-support igr:leading-4.5 igr:font-medium">{blank.question}</p>
            <p className="igr:mt-1 igr:text-body igr:whitespace-pre-line igr:text-foreground">{blank.value}</p>
            <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">
                {t('kits.blanks.source.hours')}{' '}
                <Link to={`${base}/ajustes#horario`} className="igr:font-medium igr:text-primary igr:hover:underline">
                    {t('kits.blanks.changeHours')}
                </Link>
            </p>
        </div>
    );
    const fields = known.map((b) => (b.source === 'hours' ? hours(b) : field(b)));
    return (
        <div className="igr:space-y-4">
            {pending.length > 0 ? <Card className="igr:space-y-6 igr:p-4 igr:sm:p-5">{pending.map(field)}</Card> : null}
            {known.length === 0 ? null : pending.length === 0 ? (
                <Card className="igr:space-y-6 igr:p-4 igr:sm:p-5">{fields}</Card>
            ) : (
                <BoxFold icon={MessageCircle} label={t('kits.blanks.known', { count: known.length })} hint={names} className="igr:bg-card" bodyClassName="igr:space-y-6 igr:p-4">
                    {fields}
                </BoxFold>
            )}
        </div>
    );
}

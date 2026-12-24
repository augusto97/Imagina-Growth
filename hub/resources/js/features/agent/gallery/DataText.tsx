import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Field } from '@/components/ui/field';
import { Input, Textarea } from '@/components/ui/input';
import { TOUCH_TALL } from '@/components/ui/touch';
import { cn } from '@/lib/cn';
import { insertText } from '../actions';

/** Un dato que se puede poner en un mensaje: su marca, cómo se llama y uno de ejemplo. */
export interface DataWord {
    key: string;
    label: string;
    sample: string;
}

/** El mensaje como le llegaría a alguien, con datos de ejemplo. */
const seen = (text: string, words: readonly DataWord[]): string => text.replace(/\{\{\s*([^{}]+?)\s*\}\}/g, (mark, key: string) => words.find((w) => w.key === key)?.sample ?? mark);

/**
 * Un mensaje que lleva datos (0.90.0): lo que llega a Slack, lo que confirma el cliente. Cada dato se pone con un botón que dice cómo se llama, y
 * abajo se lee como va a llegar: nadie tiene que saber qué son las llaves.
 */
export function DataText({
    label,
    hint,
    error,
    optional,
    value,
    lines,
    words,
    placeholder,
    onChange,
}: {
    label: string;
    hint?: string;
    error: string | undefined;
    optional?: boolean;
    value: string;
    lines: number;
    words: readonly DataWord[];
    placeholder?: string;
    onChange: (value: string) => void;
}) {
    const { t } = useTranslation();
    const id = useId();
    const put = (key: string) => {
        const box = document.getElementById(id) as HTMLInputElement | HTMLTextAreaElement | null;
        const { text, cursor } = insertText(value, `{{${key}}}`, box?.selectionStart ?? null, box?.selectionEnd ?? null);
        onChange(text);
        window.requestAnimationFrame(() => {
            box?.focus();
            box?.setSelectionRange(cursor, cursor);
        });
    };
    const Control = lines > 1 ? Textarea : Input;
    return (
        <div className="igr:min-w-0 igr:space-y-2">
            <Field id={id} label={label} hint={hint} error={error} optional={optional}>
                {(a) => <Control {...a} {...(lines > 1 ? { rows: lines } : {})} value={value} placeholder={placeholder} onChange={(e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => onChange(e.target.value)} />}
            </Field>
            <div role="group" aria-label={t('actionGallery.words.put')} className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                <span className="igr:text-caption igr:text-muted-foreground" aria-hidden>
                    {t('actionGallery.words.put')}
                </span>
                {words.map((w) => (
                    <button
                        key={w.key}
                        type="button"
                        onClick={() => put(w.key)}
                        aria-label={t('actionGallery.words.putOne', { name: w.label })}
                        className={cn(
                            TOUCH_TALL,
                            'igr:max-w-full igr:truncate igr:rounded-md igr:border igr:bg-muted/40 igr:px-2 igr:py-0.5 igr:text-caption igr:text-foreground igr:transition-colors igr:hover:bg-accent igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:disabled:opacity-50',
                        )}
                    >
                        {w.label}
                    </button>
                ))}
            </div>
            {value.includes('{{') ? (
                <p className="igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2 igr:text-caption igr:break-words igr:whitespace-pre-line igr:text-foreground">
                    <span className="igr:text-muted-foreground">{t('actionGallery.words.seen')}</span> {seen(value, words)}
                </p>
            ) : null}
        </div>
    );
}

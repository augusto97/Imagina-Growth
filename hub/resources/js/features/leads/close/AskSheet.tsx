import type { TFunction } from 'i18next';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field, type FieldProps } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { focusInPlace } from '@/lib/focus';
import { serverProblems } from '@/lib/forms';
import { errorMessage } from '@/features/contacts/errors';
import { askDraft, type AskDraft, askErrorKeys, asksFrom, blankMusts, changed, fillOf, firstBlank } from './asks';
import type { AskField, Asks, StageFill } from './types';

/** Qué se pregunta, y qué hacer con la respuesta. */
export interface AskRequest {
    asks: Asks;
    name: string | null;
    /** `move`: hace falta para pasar de etapa. `complete`: se completa lo que le falta en la etapa donde ya está. */
    mode: 'move' | 'complete';
    /** Repite el envío con lo que se contestó. */
    send: (answer: { fill: StageFill; anyway?: boolean }) => Promise<unknown>;
    done: () => void;
    /** A dónde vuelve el foco al cerrar, si quien lo abrió ya no existe (la tarjeta cambió de columna). */
    back?: ((e: Event) => void) | undefined;
    /** Un error que se resuelve en otra parte (lo ganó un pago mientras tanto): true si ya se encargó y esto se cierra. */
    elsewhere?: (e: unknown, answer: { fill: StageFill; anyway?: boolean }) => boolean;
}

/** Lo más largo que acepta cada dato (`StageFill::rules`). */
const MAX: Record<string, number> = { need: 160, service: 160, city: 80, timing: 80, budget: 80, next_step: 255 };
const OWN_MAX = 120;

/**
 * Lo que falta para pasar a una etapa (0.92.0, docs/diseno/venta-en-el-chat.md §3): sale solo lo que falta, ya escrito con lo que el cliente dijo y su
 * frase debajo. Si todo viene escrito, el foco queda en el botón y se confirma con Enter o un toque. Lo obligatorio que no se sabe no traba:
 * «Moverla sin esto» la mueve, lo anota y la tarjeta sigue diciendo qué falta.
 */
export function AskSheet({ request, onClose }: { request: AskRequest; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [asks, setAsks] = useState(request.asks);
    const [offered, setOffered] = useState(() => askDraft(request.asks.fields, workspace.timezone));
    const [draft, setDraft] = useState(offered);
    const [blank, setBlank] = useState<string[]>([]);
    const [error, setError] = useState<unknown>(null);
    const [busy, setBusy] = useState<'save' | 'anyway' | null>(null);
    const [first] = useState(() => firstBlank(request.asks.fields, offered));
    const move = request.mode === 'move';
    const musts = asks.fields.some((f) => f.must);
    const problems = serverProblems(error, askErrorKeys(asks.fields), t('errors.generic'));
    const name = request.name ?? t('leadClose.ask.someone');
    const whole = firstBlank(asks.fields, offered) === null;
    const set = (key: string, value: string) => {
        setDraft((now) => ({ ...now, [key]: value }));
        setBlank((now) => now.filter((k) => k !== key));
    };

    const submit = async (how: 'save' | 'anyway') => {
        if (busy !== null) return;
        const left = how === 'save' ? blankMusts(asks.fields, draft) : [];
        setBlank(left);
        if (left.length > 0) return;
        setBusy(how);
        setError(null);
        // Quien la mueve sin esto no está confirmando lo que se propuso: va solo lo que cambió.
        const fields = how === 'save' ? asks.fields : asks.fields.filter((f) => changed(f, draft, offered));
        const answer = { fill: fillOf(fields, draft, offered), ...(how === 'anyway' ? { anyway: true } : {}) };
        try {
            await request.send(answer);
            request.done();
            onClose();
        } catch (e) {
            if (request.elsewhere?.(e, answer)) {
                onClose();
                return;
            }
            const again = asksFrom(e);
            if (again !== null) {
                const next = askDraft(again.fields, workspace.timezone);
                setAsks(again);
                setOffered(next);
                setDraft((now) => ({ ...next, ...kept(now, again.fields) }));
            }
            setError(e);
            setBusy(null);
        }
    };

    return (
        <Dialog open onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <DialogContent onCloseAutoFocus={request.back}>
                <DialogHeader>
                    <DialogTitle>{move ? t(musts ? 'leadClose.ask.title' : 'leadClose.ask.titleMaybe', { stage: asks.label }) : t('leadClose.ask.titleComplete')}</DialogTitle>
                    <DialogDescription>{t(whole ? 'leadClose.ask.confirm' : musts ? 'leadClose.ask.help' : 'leadClose.ask.helpMaybe', { name })}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    noValidate
                    onSubmit={(e) => {
                        e.preventDefault();
                        void submit('save');
                    }}
                >
                    {asks.fields.map((f) => (
                        <Field
                            key={f.key}
                            label={f.label}
                            optional={!f.must}
                            hint={said(f, t)}
                            error={blank.includes(f.key) ? t(move ? 'leadClose.ask.blank' : 'leadClose.ask.blankComplete') : (problems.field[`fill.${f.key}`] ?? problems.field[`fill.${f.key}_at`])}
                        >
                            {(field) => <Control field={field} ask={f} draft={draft} autoFocus={f.key === first} set={set} />}
                        </Field>
                    ))}
                    <FieldError message={error !== null && problems.general !== undefined ? errorMessage(error, t) : undefined} />
                    {move && musts ? <p className="igr:text-caption igr:text-muted-foreground">{t('leadClose.ask.anywayHelp')}</p> : null}
                    <DialogFooter>
                        <Button type="button" variant="ghost" disabled={busy !== null} onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        {move && musts ? (
                            <Button type="button" variant="outline" loading={busy === 'anyway'} disabled={busy !== null} onClick={() => void submit('anyway')}>
                                {t('leadClose.ask.anyway')}
                            </Button>
                        ) : null}
                        <Button ref={first === null ? focusInPlace : undefined} type="submit" loading={busy === 'save'} disabled={busy !== null}>
                            {move ? t('leads.move.moveTo', { stage: asks.label }) : t('common.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Lo escrito que sigue sirviendo cuando el servidor vuelve a preguntar (alguien cambió lo que pide la etapa mientras tanto). */
function kept(draft: AskDraft, fields: AskField[]): AskDraft {
    const keys = fields.flatMap((f) => (f.type === 'step' ? [f.key, `${f.key}_at`] : [f.key]));
    return Object.fromEntries(Object.entries(draft).filter(([key, value]) => keys.includes(key) && value.trim() !== ''));
}

/** De dónde salió lo que ya viene escrito. Sin valor pero con la frase (un presupuesto dicho como un rango), la frase ayuda a escribirlo. */
function said(field: AskField, t: TFunction): string | null {
    if (field.from === 'quote' && field.quote !== null) return t('leadClose.ask.fromQuote', { quote: field.quote });
    if (field.quote !== null) return t(field.from === 'customer' ? 'leadClose.ask.said' : 'leadClose.ask.chat', { quote: field.quote });
    return field.from === 'customer' ? t('leadClose.ask.inChat') : null;
}

function Control({ field, ask, draft, autoFocus, set }: { field: FieldProps; ask: AskField; draft: AskDraft; autoFocus: boolean; set: (key: string, value: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const value = draft[ask.key] ?? '';
    const common = { ...field, value, autoFocus, 'aria-required': ask.must || undefined };
    switch (ask.type) {
        case 'money':
            return <MoneyInput {...common} currency={workspace.currency} locale={workspace.locale} onValueChange={(v) => set(ask.key, v)} />;
        case 'step':
            return (
                <div className="igr:grid igr:gap-2 igr:sm:grid-cols-[minmax(0,1fr)_10.5rem]">
                    <Input {...common} maxLength={MAX.next_step} onChange={(e) => set(ask.key, e.target.value)} />
                    <Input type="date" aria-label={t('leadClose.ask.when')} value={draft[`${ask.key}_at`] ?? ''} onChange={(e) => set(`${ask.key}_at`, e.target.value)} />
                </div>
            );
        case 'bool':
        case 'enum': {
            const options = ask.type === 'bool' ? [{ value: 'yes', label: t('leadClose.ask.yes') }, { value: 'no', label: t('leadClose.ask.no') }] : ask.options.map((o) => ({ value: o, label: o }));
            return (
                <Select {...common} onChange={(e) => set(ask.key, e.target.value)}>
                    <option value="">{t('leadClose.ask.noValue')}</option>
                    {options.map((o) => (
                        <option key={o.value} value={o.value}>
                            {o.label}
                        </option>
                    ))}
                </Select>
            );
        }
        case 'date':
            return <Input {...common} type="date" onChange={(e) => set(ask.key, e.target.value)} />;
        case 'number':
            return <Input {...common} inputMode="decimal" onChange={(e) => set(ask.key, e.target.value)} />;
        default:
            return <Input {...common} maxLength={MAX[ask.key] ?? OWN_MAX} onChange={(e) => set(ask.key, e.target.value)} />;
    }
}

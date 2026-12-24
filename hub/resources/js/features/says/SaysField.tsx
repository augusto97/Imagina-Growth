import type { TFunction } from 'i18next';
import { FlaskConical } from 'lucide-react';
import { lazy, type ReactNode, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { samePhrase, type SaysOverview, type SaysUse, useSays } from './api';

const TrySaysSheet = lazy(() => import('./TrySaysSheet').then((m) => ({ default: m.TrySaysSheet })));

/** Letras de una idea: las del hub (`Phrase::MAX`). */
export const PHRASE_MAX = 120;

/**
 * La idea de «Si el cliente dice…» (0.93.0), igual en «Cuándo empieza», en una condición y en el reparto: qué tendría que decir, «Pruébala con tus
 * chats», cuánto gasta y si la IA la está leyendo. `path`: dónde se está editando, para decir solo los *otros* lugares que la usan.
 */
export function SaysField({
    id,
    value,
    path,
    readOnly = false,
    error,
    hint,
    onChange,
}: {
    id: string;
    value: string;
    path: string;
    readOnly?: boolean;
    error?: string | undefined;
    hint?: ReactNode;
    onChange: (phrase: string) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const can = useCan('manageMarketing') && !readOnly;
    const says = useSays(workspace.id, can);
    const [trying, setTrying] = useState(false);
    const [mounted, setMounted] = useState(false);
    const data = says.data;
    const same = data?.ideas.find((i) => samePhrase(i.phrase, value));
    const others = (same?.uses ?? []).filter((u) => u.path !== path);
    // Las que ya tiene, para no escribir la misma dos veces con otras palabras.
    const suggestions = value.trim() === '' ? (data?.ideas ?? []).slice(0, 4) : [];

    return (
        <div className="igr:space-y-2">
            <Field id={id} label={t('says.label')} hint={hint ?? t('says.hint')} error={error}>
                {(field) => <Input {...field} value={value} maxLength={PHRASE_MAX} disabled={readOnly} placeholder={t('says.placeholder')} autoComplete="off" onChange={(e) => onChange(e.target.value)} />}
            </Field>
            {suggestions.length > 0 ? (
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                    <span className="igr:text-caption igr:text-muted-foreground">{t('says.reuse')}</span>
                    {suggestions.map((i) => (
                        <Button key={i.phrase} type="button" size="sm" variant="outline" className="igr:h-auto igr:max-w-full igr:py-1 igr:text-left igr:whitespace-normal" onClick={() => onChange(i.phrase)}>
                            {i.phrase}
                        </Button>
                    ))}
                </div>
            ) : null}
            {others.length > 0 ? <p className="igr:text-caption igr:text-muted-foreground">{t('says.also', { places: others.map((u) => placeText(u, t)).join(' · ') })}</p> : null}
            {can ? (
                <>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={value.trim() === '' || data?.ai?.stops === true}
                        onClick={() => {
                            setMounted(true);
                            setTrying(true);
                        }}
                    >
                        <FlaskConical aria-hidden />
                        {t('says.try.open')}
                    </Button>
                    {data ? <SaysSpend data={data} /> : null}
                    {data?.ai ? <SaysAiCallout ai={data.ai} /> : null}
                </>
            ) : null}
            {mounted ? (
                <Suspense fallback={null}>
                    <TrySaysSheet open={trying} phrase={value} onOpenChange={setTrying} onUse={onChange} />
                </Suspense>
            ) : null}
        </div>
    );
}

/** «cerca de $3.100», o «menos de $1» si son centavos: es un cálculo con lo que han escrito. */
export function aboutMoney(amount: number, currency: string, locale: string, t: TFunction): string {
    return amount < 1 ? t('says.cost.less', { money: formatMoney(1, currency, locale) }) : t('says.cost.about', { money: formatMoney(amount, currency, locale) });
}

function placeText(use: SaysUse, t: TFunction): string {
    return use.kind === 'routing' ? t('says.use.routing') : (use.name ?? t('says.use.flow'));
}

/** Cuánto gasta con los mensajes de este negocio, y cuántas ideas van de las diez. */
export function SaysSpend({ data, className }: { data: SaysOverview; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { cost } = data;
    const money = (amount: number) => aboutMoney(amount, cost.currency, workspace.locale, t);
    const spend =
        cost.monthly !== null
            ? t(cost.own_key ? 'says.cost.monthOwn' : 'says.cost.month', { count: cost.messages, n: formatNumber(cost.messages, workspace.locale), money: money(cost.monthly) })
            : cost.per_thousand !== null
              ? t('says.cost.thousand', { money: money(cost.per_thousand) })
              : t('says.cost.unknown');
    return (
        <p className={cn('igr:text-caption igr:text-muted-foreground', className)}>
            {spend} {t('says.cost.once')} {data.ideas.length > 0 ? t('says.used', { count: data.ideas.length, max: data.max }) : t('says.usedNone', { max: data.max })}
        </p>
    );
}

/** La IA no está leyendo: mientras tanto es «no», y aquí se arregla. */
export function SaysAiCallout({ ai }: { ai: NonNullable<SaysOverview['ai']> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Callout
            tone="warning"
            title={t(ai.stops ? 'says.ai.off' : 'says.ai.late')}
            action={
                <Button asChild size="sm" variant="outline">
                    <Link to={`/w/${workspace.id}/${ai.action.path}`}>{ai.action.label}</Link>
                </Button>
            }
        >
            {ai.message}
        </Callout>
    );
}

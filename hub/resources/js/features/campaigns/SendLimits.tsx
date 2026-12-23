import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Checkbox, Input } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { formatNumber } from '@/lib/format';
import type { MetaLimit } from './types';

/*
 * Hasta cuándo y a cuántas personas por día sale una campaña (0.78.0): «No enviar después de…», para que una oferta de hoy no
 * le llegue a nadie el lunes, y repartirla en días cuando pasa del límite diario de Meta.
 */

/** Por qué no sirve la hora límite (null si sirve): vacía, ya pasó o es antes del envío. */
export function deadlineProblem(until: string | null, sendAt: string | null, filled: boolean, now: Date = new Date()): 'empty' | 'past' | 'before' | null {
    if (until === null) return filled ? 'past' : 'empty';
    if (sendAt !== null && until <= sendAt) return 'before';
    return new Date(until) <= now ? 'past' : null;
}

export function DeadlineField({
    enabled,
    onToggle,
    wall,
    onChange,
    problem,
    disabled,
}: {
    enabled: boolean;
    onToggle: (on: boolean) => void;
    wall: string;
    onChange: (wall: string) => void;
    problem: 'empty' | 'past' | 'before' | null;
    disabled?: boolean;
}) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-2">
            <label className="igr:flex igr:items-start igr:gap-2.5">
                <Checkbox className="igr:mt-0.5" checked={enabled} onChange={(e) => onToggle(e.target.checked)} disabled={disabled} />
                <span>
                    <span className="igr:block igr:text-support igr:font-medium">{t('campaigns.limits.until')}</span>
                    <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('campaigns.limits.untilHelp')}</span>
                </span>
            </label>
            {enabled ? (
                <div className="igr:max-w-xs igr:pl-7">
                    <Input
                        id="send-until"
                        type="datetime-local"
                        aria-label={t('campaigns.limits.untilLabel')}
                        value={wall}
                        onChange={(e) => onChange(e.target.value)}
                        disabled={disabled}
                        aria-invalid={problem !== null && problem !== 'empty'}
                    />
                    <FieldError message={problem !== null ? t(`campaigns.limits.problem.${problem}`) : undefined} />
                </div>
            ) : null}
        </div>
    );
}

/** La campaña pasa del límite diario de Meta: en cuántos días saldría y el botón para repartirla, o para volver atrás. */
export function MetaLimitNotice({ limit, locale, saving, onChange }: { limit: MetaLimit; locale: string; saving: boolean; onChange?: (dailyCap: number | null) => void }) {
    const { t } = useTranslation();
    const numbers = { limit: formatNumber(limit.limit, locale), n: formatNumber(limit.recipients, locale), perDay: formatNumber(limit.per_day, locale) };
    return (
        <Callout
            tone={limit.spread ? 'info' : 'warning'}
            title={limit.spread ? t('campaigns.limits.spreadTitle', { count: limit.days, ...numbers }) : t('campaigns.limits.metaTitle', numbers)}
            action={
                onChange ? (
                    <Button type="button" size="sm" variant="outline" loading={saving} onClick={() => onChange(limit.spread ? null : limit.per_day)}>
                        {limit.spread ? t('campaigns.limits.atOnce') : t('campaigns.limits.spread', { count: limit.days })}
                    </Button>
                ) : undefined
            }
        >
            {limit.spread ? t('campaigns.limits.spreadHelp') : t('campaigns.limits.metaHelp', { count: limit.days, ...numbers })}
        </Callout>
    );
}

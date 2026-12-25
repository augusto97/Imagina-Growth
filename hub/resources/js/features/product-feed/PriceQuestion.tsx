import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Select } from '@/components/ui/input';
import { CURRENCIES } from '@/features/onboarding/workspaceOptions';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { type FeedRun } from './api';
import type { FeedAsk } from './types';

/** Lo que el archivo no dice y solo el dueño sabe. Se pregunta una vez, con un producto suyo. */
export function PriceQuestion({ question, of, run }: { question: FeedAsk; of: 'draft' | 'feed'; run: FeedRun }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [currency, setCurrency] = useState<string>(workspace.currency);
    const busy = run.isPending && run.variables.do === 'answer';
    const name = `«${question.name}»`;
    if (question.kind === 'currency') {
        return (
            <div className="igr:flex igr:flex-wrap igr:items-end igr:gap-2">
                <Field label={t('productFeed.ask.currency')} hint={t('productFeed.ask.currencyHelp', { raw: question.raw, name })} className="igr:max-w-sm igr:flex-1 igr:basis-64">
                    {(field) => (
                        <Select {...field} value={currency} onChange={(e) => setCurrency(e.target.value)}>
                            {[...new Set([workspace.currency, ...CURRENCIES])].map((code) => (
                                <option key={code} value={code}>
                                    {code}
                                </option>
                            ))}
                        </Select>
                    )}
                </Field>
                <Button type="button" loading={busy} className="igr:sm:mb-5.5" onClick={() => run.mutate({ do: 'answer', of, currency })}>
                    {t('productFeed.ask.currencyUse', { currency })}
                </Button>
            </div>
        );
    }
    return (
        <div role="group" aria-labelledby={`${of}-price-question`} className="igr:space-y-2">
            <div className="igr:text-support">
                <p id={`${of}-price-question`} className="igr:font-medium">
                    {t('productFeed.ask.decimal', { name })}
                </p>
                <p className="igr:text-muted-foreground">{t('productFeed.ask.decimalHelp', { raw: question.raw })}</p>
            </div>
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                {question.options.map((option) =>
                    option.price === null ? null : (
                        <Button
                            key={option.value}
                            type="button"
                            variant="outline"
                            loading={busy && 'decimal' in run.variables && run.variables.decimal === option.value}
                            disabled={busy}
                            className="igr:tabular-nums"
                            onClick={() => run.mutate({ do: 'answer', of, decimal: option.value })}
                        >
                            {formatMoney(option.price, option.currency || workspace.currency, workspace.locale)}
                        </Button>
                    ),
                )}
            </div>
        </div>
    );
}

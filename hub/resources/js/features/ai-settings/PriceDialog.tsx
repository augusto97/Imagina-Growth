import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useSaveAiPrice } from './api';
import type { AiSettingsData } from './logic';
import { usePerMillion } from './names';
import { type AiPricesData, type PriceDraft, type PriceProblem, type PricedProvider, PRICED_PROVIDERS, canAddPrice, modelSuggestions, priceProblem } from './usage';

/** Lo que cobra su proveedor por un modelo: el que se toca, o uno nuevo (con `initial.model` vacío). */
export function PriceDialog({ draft: initial, prices, providers, onClose }: { draft: PriceDraft; prices: AiPricesData; providers: AiSettingsData['providers']; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveAiPrice(workspace.id);
    const perMillion = usePerMillion();
    const [draft, setDraft] = useState(initial);
    const [problem, setProblem] = useState<PriceProblem | null>(null);
    const [serverError, setServerError] = useState<string | null>(null);
    const id = useId();
    const fixedModel = initial.model !== '';
    const suggestions = modelSuggestions(draft.provider, providers, prices.catalog);
    const list = prices.catalog.find((c) => c.provider === draft.provider && c.model === draft.model.trim()) ?? null;
    const set = (patch: Partial<PriceDraft>) => setDraft((d) => ({ ...d, ...patch }));

    const submit = () => {
        const p = priceProblem(draft);
        setProblem(p);
        if (p !== null) return;
        if (!canAddPrice(prices.own, draft.provider, draft.model)) {
            setServerError(t('aiSettings.prices.max'));
            return;
        }
        setServerError(null);
        save.mutate(draft, {
            onSuccess: (data) => {
                toast.success(t('aiSettings.prices.saved', { count: data.recalculated ?? 0 }));
                onClose();
            },
            onError: (e) => setServerError(isApiError(e) ? (Object.values(e.fieldErrors)[0] ?? e.message) : errorMessage(e, t)),
        });
    };

    const price = (key: 'input' | 'output' | 'cache_read') => (
        <Field label={t(`aiSettings.prices.fields.${key}`)} optional={key === 'cache_read'} error={problem === key ? t('aiSettings.prices.problem.price') : undefined}>
            {(field) => <Input {...field} inputMode="decimal" value={draft[key]} onChange={(e) => set({ [key]: e.target.value })} placeholder={key === 'cache_read' ? '' : '0'} />}
        </Field>
    );

    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{fixedModel ? t('aiSettings.prices.dialogTitle', { model: initial.model }) : t('aiSettings.prices.add')}</DialogTitle>
                    <DialogDescription>{t('aiSettings.prices.dialogHelp')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:grid igr:gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    {!fixedModel ? (
                        <>
                            <Field label={t('aiSettings.prices.fields.provider')}>
                                {(field) => (
                                    <Select {...field} value={draft.provider} onChange={(e) => set({ provider: e.target.value as PricedProvider })}>
                                        {PRICED_PROVIDERS.map((p) => (
                                            <option key={p} value={p}>
                                                {t(`aiSettings.prices.provider.${p}`)}
                                            </option>
                                        ))}
                                    </Select>
                                )}
                            </Field>
                            <Field label={t('aiSettings.prices.fields.model')} error={problem === 'model' ? t('aiSettings.prices.problem.model') : undefined}>
                                {(field) => (
                                    <>
                                        <Input
                                            {...field}
                                            list={`${id}-models`}
                                            autoComplete="off"
                                            spellCheck={false}
                                            value={draft.model}
                                            onChange={(e) => set({ model: e.target.value })}
                                            placeholder={draft.provider === 'gemini' ? 'gemini-…' : 'gpt-…'}
                                        />
                                        <datalist id={`${id}-models`}>
                                            {suggestions.slice(0, 200).map((m) => (
                                                <option key={m} value={m} />
                                            ))}
                                        </datalist>
                                    </>
                                )}
                            </Field>
                        </>
                    ) : null}
                    <div className="igr:grid igr:items-start igr:gap-3 igr:sm:grid-cols-3">
                        {price('input')}
                        {price('output')}
                        {price('cache_read')}
                    </div>
                    <p className="igr:text-caption igr:text-muted-foreground">{list !== null ? t('aiSettings.prices.listHint', { price: perMillion(list) }) : t('aiSettings.prices.noListHint')}</p>
                    <FieldError message={serverError ?? undefined} />
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={save.isPending}>
                            {t('aiSettings.prices.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

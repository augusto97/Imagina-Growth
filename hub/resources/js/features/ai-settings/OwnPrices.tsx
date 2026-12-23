import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { CARD_ROW, CARD_ROWS } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Fold } from '@/components/ui/fold';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useAiPrices, useRemoveAiPrice } from './api';
import type { AiSettingsData } from './logic';
import { useModelName, usePerMillion } from './names';
import { PriceDialog } from './PriceDialog';
import { type OwnPrice, type PriceDraft, type PricedProvider, isPriced, priceDraft, priceId } from './usage';

/**
 * Los precios propios de OpenAI y Gemini (0.71.0): si su proveedor le cobra distinto (un descuento, otra región), lo escribe aquí. Solo
 * sale con una clave de esos dos, plegado (0.84.0): casi nadie lo cambia.
 */
export function OwnPrices({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const prices = useAiPrices(workspace.id);
    const remove = useRemoveAiPrice(workspace.id);
    const perMillion = usePerMillion();
    const modelName = useModelName();
    const [editing, setEditing] = useState<PriceDraft | null>(null);
    const [removing, setRemoving] = useState<OwnPrice | null>(null);
    const connected = data.providers.filter((p) => p.connected && isPriced(p.key)).map((p) => p.key as PricedProvider);

    if (prices.isPending || blockedByError(prices)) return null;
    const p = prices.data;
    if (connected.length === 0 && p.own.length === 0) return null;

    return (
        <Fold label={t('aiSettings.prices.title')} hint={p.own.length > 0 ? t('aiSettings.prices.count', { count: p.own.length }) : t('aiSettings.prices.none')}>
            <p className="igr:px-4 igr:pb-3 igr:text-support igr:text-muted-foreground igr:sm:px-5">{t('aiSettings.prices.description')}</p>
            {p.own.length > 0 ? (
                <ul className={CARD_ROWS}>
                    {p.own.map((o) => (
                        <li key={priceId(o.provider, o.model)} className={CARD_ROW}>
                            <div className="igr:min-w-0 igr:flex-1 igr:text-support">
                                <p className="igr:font-medium igr:break-all">
                                    {modelName(o.model)} <span className="igr:font-normal igr:text-muted-foreground">· {t(`aiSettings.prices.provider.${o.provider}`)}</span>
                                </p>
                                <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                    {t('aiSettings.usage.perMillion', { price: perMillion(o) })}
                                    {o.list !== null ? ` · ${t('aiSettings.prices.list', { price: perMillion(o.list) })}` : ` · ${t('aiSettings.prices.noList')}`}
                                </p>
                            </div>
                            {p.can_manage ? (
                                <div className="igr:flex igr:gap-1">
                                    <Button size="icon" variant="ghost" className="igr:size-8" onClick={() => setEditing(priceDraft(o.provider, o.model, o))} aria-label={t('aiSettings.prices.edit', { model: o.model })}>
                                        <Pencil aria-hidden />
                                    </Button>
                                    <Button size="icon" variant="ghost" className="igr:size-8" onClick={() => setRemoving(o)} aria-label={t('aiSettings.prices.remove', { model: o.model })}>
                                        <Trash2 aria-hidden />
                                    </Button>
                                </div>
                            ) : null}
                        </li>
                    ))}
                </ul>
            ) : null}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:border-t igr:px-4 igr:py-3 igr:sm:px-5">
                {p.can_manage ? (
                    <Button size="sm" variant="outline" onClick={() => setEditing(priceDraft(connected[0] ?? 'openai', ''))}>
                        <Plus aria-hidden />
                        {t('aiSettings.prices.add')}
                    </Button>
                ) : null}
                <p className="igr:text-caption igr:text-muted-foreground">
                    {p.synced_at !== null ? t('aiSettings.prices.synced', { date: formatDateTime(p.synced_at, workspace.locale) }) : t('aiSettings.prices.notSynced')}
                </p>
            </div>
            {editing ? <PriceDialog draft={editing} prices={p} providers={data.providers} onClose={() => setEditing(null)} /> : null}
            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(open) => (open ? null : setRemoving(null))}
                title={t('aiSettings.prices.removeTitle', { model: removing?.model ?? '' })}
                description={t('aiSettings.prices.removeBody')}
                confirmLabel={t('aiSettings.prices.removeConfirm')}
                tone="danger"
                loading={remove.isPending}
                onConfirm={() => {
                    if (!removing) return;
                    remove.mutate(
                        { provider: removing.provider, model: removing.model },
                        {
                            onSuccess: () => {
                                toast.success(t('aiSettings.prices.removed'));
                                setRemoving(null);
                            },
                            onError: (e) => toast.error(t('errors.title'), errorMessage(e, t)),
                        },
                    );
                }}
            />
        </Fold>
    );
}

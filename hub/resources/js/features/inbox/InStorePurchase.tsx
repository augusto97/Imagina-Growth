import { Store } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { errorMessage } from '@/features/contacts/errors';
import { parseAmount } from '@/lib/money';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { unitOf } from '@/features/loyalty/pointsName';
import { useCreditInStore } from './api';
import { IN_STORE_NOTE_MAX, inStorePoints, inStoreProblem, multiplierText } from './inStore';
import { newClientId } from './lib';
import type { InStoreInfo } from './types';

/**
 * «Sumar compra en el local» en el perfil del chat (0.56.0, modulos.md M13): quien atiende escribe el valor de lo que
 * la persona compró en el local y una nota opcional, ve cuántos puntos gana (con el multiplicador de su nivel) y los
 * suma. No crea un pedido. Solo aparece con el programa activo y la opción encendida (`in_store` del panel).
 */
export function InStorePurchase({ conversationId, info }: { conversationId: string; info: InStoreInfo }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);

    return (
        <section data-testid="in-store">
            <Button size="sm" variant="outline" className="igr:w-full igr:pointer-coarse:h-10" onClick={() => setOpen(true)}>
                <Store aria-hidden />
                {t('inbox.inStore.open')}
            </Button>
            {open ? <InStoreDialog conversationId={conversationId} info={info} onClose={() => setOpen(false)} /> : null}
        </section>
    );
}

function InStoreDialog({ conversationId, info, onClose }: { conversationId: string; info: InStoreInfo; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const credit = useCreditInStore(workspace.id, conversationId);
    const [amount, setAmount] = useState('');
    const [note, setNote] = useState('');
    // Una clave por diálogo: un doble clic o un reintento devuelve la misma suma.
    const [key] = useState(() => newClientId());
    const parsed = parseAmount(amount);
    const points = inStorePoints(info, parsed);
    const problem = amount.trim() === '' ? null : inStoreProblem(info, amount);
    const multiplier = multiplierText(info.multiplier, workspace.locale);
    const max = formatMoney(info.max_amount, workspace.currency, workspace.locale);

    const submit = () => {
        if (parsed === null || inStoreProblem(info, amount) !== null) return;
        const clean = note.trim();
        credit.mutate(
            { amount: parsed.toFixed(2), ...(clean !== '' ? { note: clean } : {}), idempotency_key: key },
            {
                onSuccess: (r) => {
                    toast.success(t('inbox.inStore.done', { points: formatNumber(r.points, workspace.locale), currency: unitOf(info, r.points) }));
                    onClose();
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    };

    return (
        <Dialog open onOpenChange={(o) => (o ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-sm">
                <DialogHeader>
                    <DialogTitle>{t('inbox.inStore.title')}</DialogTitle>
                    <DialogDescription>{t('inbox.inStore.help')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    <div className="igr:space-y-1.5">
                        <Label htmlFor={`in-store-amount-${conversationId}`}>{t('inbox.inStore.amount')}</Label>
                        <Input
                            id={`in-store-amount-${conversationId}`}
                            inputMode="decimal"
                            autoComplete="off"
                            autoFocus
                            value={amount}
                            onChange={(e) => setAmount(e.target.value)}
                            aria-invalid={problem !== null}
                            aria-describedby={`in-store-max-${conversationId}`}
                        />
                        <p id={`in-store-max-${conversationId}`} className="igr:text-caption igr:text-muted-foreground">
                            {problem !== null ? t(`inbox.inStore.problem.${problem}`, { max }) : t('inbox.inStore.max', { max })}
                        </p>
                    </div>
                    <div className="igr:space-y-1.5">
                        <Label htmlFor={`in-store-note-${conversationId}`}>{t('inbox.inStore.note')}</Label>
                        <Textarea
                            id={`in-store-note-${conversationId}`}
                            value={note}
                            onChange={(e) => setNote(e.target.value)}
                            maxLength={IN_STORE_NOTE_MAX}
                            rows={2}
                            placeholder={t('inbox.inStore.notePlaceholder')}
                        />
                    </div>
                    <p className="igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2 igr:text-support" data-testid="in-store-preview" aria-live="polite">
                        <span className="igr:font-semibold igr:tabular-nums">
                            {t('inbox.inStore.preview', { points: formatNumber(points, workspace.locale), currency: unitOf(info, points) })}
                        </span>
                        {multiplier ? <span className="igr:ml-1 igr:text-muted-foreground">{t('inbox.inStore.multiplier', { value: multiplier })}</span> : null}
                    </p>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('inbox.inStore.cancel')}
                        </Button>
                        <Button type="submit" loading={credit.isPending} disabled={parsed === null || problem !== null}>
                            {t('inbox.inStore.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

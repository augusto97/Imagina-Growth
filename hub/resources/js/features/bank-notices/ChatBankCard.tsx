import { Check, MessageCircle } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { SIDE_LINK, SideSection } from '@/components/ui/side-section';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney } from '@/lib/format';
import { useChatBankPayments } from './api';
import { oneTouch, proposedOf } from './model';
import type { BankPayment } from './types';
import { useConfirm } from './useConfirm';
import { useWhen, useWhy } from './useWhy';

const AssignDialog = lazy(async () => ({ default: (await import('./AssignDialog')).AssignDialog }));

/**
 * «Avisó el banco» en el perfil del chat (0.96.0): los pagos por confirmar que parecen ser de quien escribe. Quien atiende lo confirma ahí y, si
 * quiere, le avisa al cliente, sin pedirle la captura.
 */
export function ChatBankCard({ conversationId }: { conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const list = useChatBankPayments(workspace.id, conversationId, true);
    const payments = list.data?.data ?? [];
    if (payments.length === 0) return null;
    return (
        <SideSection title={t('bankNotices.chat.title')} data-testid="chat-bank">
            <ul className="igr:space-y-3">
                {payments.map((p) => (
                    <Arrived key={p.id} payment={p} />
                ))}
            </ul>
            <Link to={`/w/${workspace.id}/cobros/banco`} className={cn(SIDE_LINK, 'igr:mt-2 igr:text-caption')}>
                {t('bankNotices.chat.see')}
            </Link>
        </SideSection>
    );
}

function Arrived({ payment: p }: { payment: BankPayment }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const why = useWhy(p);
    const when = useWhen();
    const confirm = useConfirm();
    const [asking, setAsking] = useState<'tell' | 'pick' | null>(null);
    const one = proposedOf(p);
    const quick = oneTouch(p);
    const shown = one ?? p.candidates[0];
    return (
        <li className="igr:space-y-1.5 igr:text-support">
            <div>
                <p className="igr:flex igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-x-2">
                    <span className="igr:text-body igr:font-semibold igr:tabular-nums">{formatMoney(p.amount, p.currency ?? workspace.currency, workspace.locale)}</span>
                    <span className="igr:text-caption igr:text-muted-foreground">{when(p.paid_at)}</span>
                </p>
                {p.payer !== null ? <p className="igr:break-words igr:text-muted-foreground">{t('bankNotices.row.from', { payer: p.payer })}</p> : null}
                {shown !== undefined ? (
                    <p className="igr:break-words">
                        {t(one !== null ? 'bankNotices.row.one' : 'bankNotices.row.several', { count: 1 })} <span className="igr:font-medium">{shown.label}</span>
                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{why(shown).join(' · ')}</span>
                    </p>
                ) : null}
                {shown?.blocked ? <p className="igr:text-caption">{shown.blocked}</p> : null}
            </div>
            <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                {quick !== null ? (
                    <>
                        <Button size="sm" variant="soft" loading={confirm.pending} onClick={() => confirm.run(p, quick)}>
                            <Check aria-hidden />
                            {t('bankNotices.row.confirm')}
                        </Button>
                        {quick.message !== null ? (
                            <Button size="sm" variant="ghost" onClick={() => setAsking('tell')}>
                                <MessageCircle aria-hidden />
                                {t('bankNotices.row.confirmTell')}
                            </Button>
                        ) : null}
                    </>
                ) : (
                    <Button size="sm" variant="soft" onClick={() => setAsking('pick')}>
                        <Check aria-hidden />
                        {t('bankNotices.row.review')}
                    </Button>
                )}
            </div>
            {asking !== null ? (
                <Suspense fallback={null}>
                    <AssignDialog payment={p} start={asking === 'tell' ? quick : one} tell={asking === 'tell'} onClose={() => setAsking(null)} />
                </Suspense>
            ) : null}
        </li>
    );
}

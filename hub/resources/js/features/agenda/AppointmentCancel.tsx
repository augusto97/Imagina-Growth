import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useAppointmentCancel } from './balanceApi';
import { RefundOptions, RefundPartField, useRefundPart, type RefundOption } from './RefundPart';
import type { AppointmentDetail, AppointmentReturnable } from './types';

type Refund = 'all' | 'part' | 'none';

/**
 * «¿Cancelar la cita?». Si pagó, pregunta si se le devuelve (0.79.0): todo, que viene elegido, una parte (0.85.0: el negocio se queda con lo
 * demás, por ejemplo una penalidad) o nada. A la persona se le dice lo que se elija aquí. Mientras no se sepa cuánto ha pagado no se ofrece una
 * parte. Se monta al abrirla.
 */
export function AppointmentCancel({
    id,
    detail,
    paid,
    amount,
    packageHelp,
    name,
    onClose,
    onDone,
}: {
    id: string;
    detail: AppointmentDetail | undefined;
    /** Está pagada: hay algo que devolver. */
    paid: boolean;
    /** Lo que pagó, como se lee en la ficha; vacío si todavía no se sabe. */
    amount: string;
    /** Qué pasa con la sesión de su paquete (0.83.0). */
    packageHelp: string | null;
    name: string;
    onClose: () => void;
    onDone: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const cancel = useAppointmentCancel(workspace.id, id);
    const [refund, setRefund] = useState<Refund>('all');
    // Se decide con la cuenta que se veía al abrirla, aunque la agenda se refresque por detrás: esa es la que confirma el servidor.
    const [account, setAccount] = useState<AppointmentReturnable | null>(null);
    const latest = paid ? (detail?.returnable ?? null) : null;
    if (account === null && latest !== null) setAccount(latest);
    const part = useRefundPart(account?.left ?? '0', account?.currency ?? workspace.currency);
    const returned = Number(account?.returned ?? 0) > 0;
    const legend =
        account !== null && returned
            ? t('agenda.pay.cancel.askRest', { amount: part.show(account.returned), total: part.show(account.total), left: part.show(account.left) })
            : account !== null || amount !== ''
              ? t('agenda.pay.cancel.ask', { amount: account !== null ? part.show(account.left) : amount })
              : t('agenda.pay.cancel.askAny');
    const options: RefundOption<Refund>[] = [
        { value: 'all', title: t('agenda.pay.cancel.yes'), description: t('agenda.pay.cancel.yesHelp') },
        ...(account !== null ? [{ value: 'part' as const, title: t('agenda.pay.cancel.part'), description: t('agenda.pay.cancel.partHelp') }] : []),
        { value: 'none', title: t('agenda.pay.cancel.no'), description: t(returned ? 'agenda.pay.refund.keptRest' : 'agenda.pay.cancel.noHelp') },
    ];
    const submit = () => {
        if (refund === 'part' && !part.ready()) return;
        cancel.mutate(
            !paid ? {} : refund === 'none' ? { refund: false } : { refund: true, ...(refund === 'part' && !part.whole && account !== null ? { refund_amount: String(part.value), expected: account.left } : {}) },
            { onSuccess: onDone },
        );
    };
    return (
        <ConfirmDialog
            open
            onOpenChange={(o) => !o && onClose()}
            title={t('agenda.panel.cancelTitle')}
            description={t('agenda.panel.cancelHelp', { name })}
            confirmLabel={t('agenda.panel.cancelConfirm')}
            cancelLabel={t('agenda.panel.keep')}
            tone="danger"
            loading={cancel.isPending}
            onConfirm={submit}
        >
            <div className="igr:space-y-4 igr:empty:hidden">
                {cancel.error !== null ? <Callout tone="danger">{errorMessage(cancel.error, t)}</Callout> : null}
                {paid ? (
                    <RefundOptions
                        legend={legend}
                        options={options}
                        chosen={refund}
                        onChoose={(value) => {
                            setRefund(value);
                            cancel.reset();
                        }}
                    />
                ) : null}
                {account !== null && refund === 'part' ? (
                    <RefundPartField
                        part={part}
                        label={t('agenda.pay.cancel.amount', { currency: part.currency })}
                        needed={t('agenda.pay.cancel.needed')}
                        most={t('agenda.pay.cancel.max', { max: part.show(account.left) })}
                        onEdit={cancel.reset}
                    />
                ) : null}
                {packageHelp !== null ? <p className="igr:text-body">{packageHelp}</p> : null}
            </div>
        </ConfirmDialog>
    );
}

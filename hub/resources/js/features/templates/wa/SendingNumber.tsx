import { CircleAlert, CircleCheck, Clock, Send } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { notifyOwnSubmission } from '../WaStatus';
import { useSubmitWhatsApp, useWaTemplateNumbers, type WaNumber } from './api';

/*
 * «¿Desde qué número sale?» (0.77.0), en la campaña y en el paso de WhatsApp de una automatización. Solo se pregunta con
 * varios números oficiales; sin elegir es automático: el del último chat con cada persona y, si no, el principal. En Meta la
 * plantilla es de una cuenta, no del negocio: con un número elegido se ve si allá está aprobada y se manda a revisión.
 */

interface Props {
    id: string;
    numbers: WaNumber[];
    /** El ID del número elegido (`cha_…`), o null: automático. */
    value: string | null;
    onChange: (id: string | null) => void;
    disabled?: boolean;
    /** La plantilla del envío: dice en qué va en el número elegido. */
    templateId?: string | null;
    canSubmit?: boolean;
    className?: string;
}

/** Un número con su teléfono, si el nombre no lo dice ya. */
export function numberLabel(n: Pick<WaNumber, 'name' | 'phone'>): string {
    return n.phone && !n.name.includes(n.phone) ? `${n.name} · ${n.phone}` : n.name;
}

export function SendingNumber({ id, numbers, value, onChange, disabled = false, templateId = null, canSubmit = false, className }: Props) {
    const { t } = useTranslation();
    const chosen = numbers.find((n) => n.id === value) ?? null;
    const gone = value !== null && chosen === null;
    const main = numbers.find((n) => n.is_default) ?? numbers[0];
    // Con un solo número no hay nada que elegir; si el elegido ya no está, sí: hay que quitarlo.
    if (numbers.length < 2 && !gone) return null;

    return (
        <div className={cn('igr:space-y-1', className)}>
            <Label htmlFor={id}>{t('templates.wa.number.label')}</Label>
            <Select id={id} value={value ?? ''} disabled={disabled} onChange={(e) => onChange(e.target.value || null)} aria-describedby={`${id}-help`}>
                <option value="">{t('templates.wa.number.auto')}</option>
                {gone ? <option value={value}>{t('templates.wa.number.gone')}</option> : null}
                {numbers.map((n) => (
                    <option key={n.id} value={n.id}>
                        {numberLabel(n)}
                    </option>
                ))}
            </Select>
            <p id={`${id}-help`} className={cn('igr:text-caption', gone ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>
                {gone ? t('templates.wa.number.goneHelp') : chosen ? t('templates.wa.number.chosenHelp') : t('templates.wa.number.autoHelp', { name: main?.name ?? '' })}
            </p>
            {chosen && templateId ? <TemplateOnNumber templateId={templateId} number={chosen} canSubmit={canSubmit && !disabled} /> : null}
        </div>
    );
}

/** En qué va la plantilla en la cuenta de Meta de ese número. */
function TemplateOnNumber({ templateId, number, canSubmit }: { templateId: string; number: WaNumber; canSubmit: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const states = useWaTemplateNumbers(workspace.id, templateId);
    const row = states.data?.data.find((n) => n.id === number.id);
    if (!row) return null;
    const state = row.status === 'APPROVED' ? 'approved' : row.status === 'PENDING' || row.status === 'IN_APPEAL' ? 'pending' : 'missing';
    const Icon = state === 'approved' ? CircleCheck : state === 'pending' ? Clock : CircleAlert;

    return (
        <div className="igr:space-y-2 igr:pt-1">
            <p className={cn('igr:flex igr:items-start igr:gap-1.5 igr:text-caption', state === 'approved' ? 'igr:text-success' : state === 'pending' ? 'igr:text-warning' : 'igr:text-destructive')}>
                <Icon className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                <span>{t(`templates.wa.number.state.${state}`, { name: number.name })}</span>
            </p>
            {state === 'missing' && canSubmit ? <SubmitToNumber templateId={templateId} accountId={number.id} /> : null}
        </div>
    );
}

/** «Enviar a revisión con este número»: la misma plantilla en la otra cuenta de Meta; la que ya estaba no se toca. */
export function SubmitToNumber({ templateId, accountId, onDone }: { templateId: string; accountId: string; onDone?: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const submit = useSubmitWhatsApp(workspace.id);

    return (
        <Button
            type="button"
            size="sm"
            variant="outline"
            loading={submit.isPending}
            onClick={() =>
                submit.mutate(
                    { id: templateId, account: accountId },
                    {
                        onSuccess: (res) => {
                            notifyOwnSubmission(t, res.whatsapp_submission);
                            onDone?.();
                        },
                        onError: (error) => toast.error(t('templates.meta.submitFailed'), isApiError(error) ? error.message : undefined),
                    },
                )
            }
        >
            <Send />
            {t('templates.wa.number.submit')}
        </Button>
    );
}

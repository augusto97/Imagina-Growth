import type { TFunction } from 'i18next';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useLostReasons } from './api';
import { DETAIL_MAX, type LostAnswer, pickable } from './lost';
import type { LostHint } from './types';

/** De dónde salió el motivo que ya viene marcado. */
export function hintText(hint: LostHint, t: TFunction): string {
    if (hint.quote === null) return t(`leadClose.lost.hint.${hint.from}`);
    return t(hint.from === 'quote' ? 'leadClose.lost.hint.quoteSaid' : 'leadClose.ask.said', { quote: hint.quote });
}

/**
 * Por qué se perdió (0.92.0, docs/diseno/venta-en-el-chat.md §4): la lista corta del negocio, con el motivo que se leyó en la conversación ya marcado y su
 * frase, y un detalle debajo. Nunca es obligatorio: tocar el marcado lo quita. Con la lista apagada, el texto de siempre.
 */
export function LostReasonField({ value, onChange, hint = null, error, autoFocus = false }: { value: LostAnswer; onChange: (value: LostAnswer) => void; hint?: LostHint | null; error?: string; autoFocus?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const list = useLostReasons(workspace.id);
    const id = useId();
    const text = (label: string, placeholder: string, focus: boolean) => (
        <div className="igr:space-y-1.5">
            <Label htmlFor={`${id}-detail`}>{label}</Label>
            <Input id={`${id}-detail`} maxLength={DETAIL_MAX} value={value.detail} onChange={(e) => onChange({ ...value, detail: e.target.value })} placeholder={placeholder} autoFocus={focus} />
        </div>
    );
    if (list.isPending) return <Skeleton className="igr:h-24" />;
    if (!list.data?.on) return text(t('leads.move.reason'), t('leads.move.reasonPlaceholder'), autoFocus);
    const reasons = pickable(list.data, value.key);
    return (
        <div className="igr:space-y-4">
            <div className="igr:space-y-1.5">
                <p className="igr:text-support igr:font-medium">{t('leadClose.lost.reason')}</p>
                <ChipGroup label={t('leadClose.lost.reason')}>
                    {reasons.map((r, i) => (
                        <Chip key={r.key} pressed={r.key === value.key} autoFocus={autoFocus && hint === null && i === 0} onClick={() => onChange({ ...value, key: r.key === value.key ? null : r.key })}>
                            {r.label}
                        </Chip>
                    ))}
                </ChipGroup>
                <FieldError message={error} htmlFor="" />
                {hint !== null && hint.key === value.key ? <p className="igr:text-caption igr:text-muted-foreground">{hintText(hint, t)}</p> : null}
            </div>
            {text(t('leadClose.lost.detail'), t('leadClose.lost.detailPlaceholder'), false)}
        </div>
    );
}

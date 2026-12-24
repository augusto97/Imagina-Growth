import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { DAYS, MIN_ORDERS, type NeedRule, SHARES } from './need';

const OPTIONS = { share: SHARES, min_orders: MIN_ORDERS, days: DAYS } as const satisfies Record<keyof NeedRule, readonly number[]>;

/** Quién compra sin descuento, en tres preguntas. La usan la revisión de una campaña y el paso «Cupón» de una automatización. */
export function RuleFields({ rule, onChange, disabled = false }: { rule: NeedRule; onChange: (rule: NeedRule) => void; disabled?: boolean }) {
    const { t } = useTranslation();
    const id = useId();
    return (
        <div className="igr:space-y-3">
            {(['min_orders', 'share', 'days'] as const).map((field) => (
                <div key={field} className="igr:space-y-1">
                    <Label htmlFor={`${id}-${field}`}>{t(`couponNeed.rule.field.${field}`)}</Label>
                    <Select id={`${id}-${field}`} value={String(rule[field])} disabled={disabled} onChange={(e) => onChange({ ...rule, [field]: Number(e.target.value) })}>
                        {OPTIONS[field].map((value) => (
                            <option key={value} value={String(value)}>
                                {t(`couponNeed.rule.option.${field}.${String(value)}`)}
                            </option>
                        ))}
                    </Select>
                </div>
            ))}
        </div>
    );
}

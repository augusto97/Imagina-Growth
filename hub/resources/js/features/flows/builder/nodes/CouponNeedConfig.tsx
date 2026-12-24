import { useTranslation } from 'react-i18next';
import { Switch } from '@/components/ui/switch';
import { NEED_DEFAULT, ruleFrom, ruleSentence } from '@/features/campaigns/coupon-need/need';
import { RuleFields } from '@/features/campaigns/coupon-need/RuleFields';
import { couponIfNeeded, NOT_NEEDED } from '../../catalog';
import type { FlowOptions, Graph, GraphNode } from '../../types';

/*
 * En el paso «Cupón» (0.94.0, docs/diseno/reglas-y-ritmo.md §6): el cupón solo para quien lo necesita, con la misma regla de las campañas a la
 * vista. Quien compra sin descuento sigue por su propia salida; aquí se dice qué le llega si esa salida no se conecta.
 */
export function CouponNeedConfig({ node, options, graph, readOnly, onChange }: { node: GraphNode; options: FlowOptions; graph?: Graph | undefined; readOnly: boolean; onChange: (patch: Record<string, unknown>) => void }) {
    const { t } = useTranslation();
    const on = couponIfNeeded(node);
    const rule = ruleFrom(node.config.need) ?? options.coupon_need ?? NEED_DEFAULT;
    const connected = graph?.edges.some((e) => e.from === node.id && e.branch === NOT_NEEDED) ?? false;
    return (
        <div className="igr:space-y-3 igr:border-t igr:pt-3">
            <Switch
                checked={on}
                disabled={readOnly}
                // La regla se guarda al prenderlo: así no cambia sola si después cambia la de siempre.
                onCheckedChange={(only) => onChange(only ? { only_if_needed: true, need: rule } : { only_if_needed: false })}
                label={t('couponNeed.step.label')}
                description={t('couponNeed.step.help')}
            />
            {on ? (
                <>
                    <RuleFields rule={rule} disabled={readOnly} onChange={(need) => onChange({ need })} />
                    <p className="igr:text-caption igr:text-muted-foreground">
                        {ruleSentence(t, rule)} {t('couponNeed.rule.rest')}
                    </p>
                    {connected ? null : (
                        <p className="igr:text-caption igr:text-muted-foreground">
                            {t('couponNeed.step.then')} {options.whatsapp?.official === false ? null : t('couponNeed.step.whatsapp')}
                        </p>
                    )}
                </>
            ) : null}
        </div>
    );
}

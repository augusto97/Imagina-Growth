import { Plus } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Select } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type Destination, useCreateLinkedInRule, useLinkedInRules, useSaveDestination } from './api';
import { linkedinRows, ruleLabel, rulesFor } from './logic';

/**
 * Las reglas de conversión de LinkedIn de un destino (0.66.0): cada evento va a la regla de la Conversions API que se
 * elija aquí, o se crea con un clic (queda asociada a las campañas de la cuenta). Sin regla, ese evento no se envía.
 */
export function LinkedInRules({ destination, canManage }: { destination: Destination; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const connected = destination.connection?.status === 'active';
    const rules = useLinkedInRules(workspace.id, destination.id, canManage && connected);
    const create = useCreateLinkedInRule(workspace.id, destination.id);
    const save = useSaveDestination(workspace.id);
    const rows = linkedinRows(destination.linkedin?.slots ?? [], destination.events_enabled);
    const list = rules.data?.data ?? [];

    // «Sin regla» la quita (0.80.0): ese evento deja de enviarse.
    const choose = (slot: string, rule: string) =>
        save.mutate(
            { id: destination.id, input: rule !== '' ? { credentials: { [`conversion_rule_${slot}`]: rule } } : { clear: [`conversion_rule_${slot}`] } },
            {
                onSuccess: () => toast.success(t(rule !== '' ? 'measurement.linkedin.chosen' : 'measurement.linkedin.cleared')),
                onError: (e) => toast.error(t('measurement.linkedin.error'), isApiError(e) ? e.message : undefined),
            },
        );
    const make = (slot: string) =>
        create.mutate(slot, {
            onSuccess: (r) => {
                toast.success(t('measurement.linkedin.created', { name: r.rule.name }));
                void rules.refetch();
            },
            onError: (e) => toast.error(t('measurement.linkedin.error'), isApiError(e) ? e.message : undefined),
        });

    return (
        <div className="igr:space-y-2.5">
            <div>
                <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('measurement.linkedin.title')}</p>
                <p className="igr:text-caption igr:text-muted-foreground">{t('measurement.linkedin.help')}</p>
            </div>
            {!connected ? <Callout tone="warning">{t('measurement.linkedin.reconnect')}</Callout> : null}
            {blockedByError(rules) ? <Callout tone="warning">{isApiError(rules.error) ? rules.error.message : t('measurement.linkedin.error')}</Callout> : null}
            <ul className="igr:divide-y igr:rounded-lg igr:border">
                {rows.map((row) => {
                    const options = rulesFor(list, row.type);
                    const known = row.rule === null || options.some((r) => r.id === row.rule);
                    return (
                        <li key={row.key} className="igr:grid igr:gap-2 igr:px-3 igr:py-2.5 igr:sm:grid-cols-[minmax(0,1fr)_minmax(0,20rem)] igr:sm:items-center">
                            <div className="igr:min-w-0">
                                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-support igr:font-medium">
                                    {row.label}
                                    {row.missing ? <Badge variant="warning">{t('measurement.linkedin.missing')}</Badge> : null}
                                    {row.rule !== null && row.sends.length === 0 ? <Badge variant="outline">{t('measurement.linkedin.off')}</Badge> : null}
                                </p>
                                <p className="igr:truncate igr:text-caption igr:text-muted-foreground">
                                    {row.sends.length > 0
                                        ? t('measurement.linkedin.sends', { events: row.sends.map((e) => t(`measurement.events.${e.replace('.', '_')}`, { defaultValue: e })).join(', ') })
                                        : t('measurement.linkedin.notSent')}
                                </p>
                            </div>
                            {canManage && connected ? (
                                rules.isPending ? (
                                    <Skeleton className="igr:h-9" />
                                ) : (
                                    <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-2">
                                        <Select
                                            aria-label={t('measurement.linkedin.ruleFor', { event: row.label })}
                                            className="igr:min-w-0 igr:flex-1"
                                            value={row.rule ?? ''}
                                            disabled={save.isPending}
                                            onChange={(e) => choose(row.key, e.target.value)}
                                        >
                                            <option value="">{t('measurement.linkedin.noRule')}</option>
                                            {!known && row.rule !== null ? <option value={row.rule}>{t('measurement.linkedin.unknown', { id: row.rule })}</option> : null}
                                            {options.map((r) => (
                                                <option key={r.id} value={r.id}>
                                                    {r.enabled ? ruleLabel(r, options) : `${ruleLabel(r, options)} · ${t('measurement.linkedin.disabled')}`}
                                                </option>
                                            ))}
                                        </Select>
                                        {row.rule === null ? (
                                            <Button size="sm" variant="outline" className="igr:shrink-0" loading={create.isPending && create.variables === row.key} onClick={() => make(row.key)}>
                                                <Plus aria-hidden />
                                                {t('measurement.linkedin.create')}
                                            </Button>
                                        ) : null}
                                    </div>
                                )
                            ) : (
                                <p className="igr:text-caption igr:text-muted-foreground igr:sm:text-right">{row.rule !== null ? t('measurement.linkedin.ruleId', { id: row.rule }) : t('measurement.linkedin.noRule')}</p>
                            )}
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}

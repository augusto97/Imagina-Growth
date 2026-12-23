import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardFooter, CardHeading } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Select } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useUnsaved } from '@/hooks/useUnsaved';
import { api, isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';

interface Option {
    id: string;
    name: string;
}

interface OrderChoices {
    paid_statuses: string[];
    cod_methods: string[];
    cod_paid_statuses: string[];
    manual_methods: string[];
}

export interface OrderSettings extends OrderChoices {
    /** La tienda ya informa sus estados y métodos (plugin 0.1.25); si no, salen los que aparecen en sus pedidos. */
    from_store: boolean;
    statuses: Option[];
    methods: Option[];
}

type Kind = 'online' | 'manual' | 'cod';

const KINDS: Kind[] = ['online', 'manual', 'cod'];

const toggled = (list: string[], id: string): string[] => (list.includes(id) ? list.filter((x) => x !== id) : [...list, id]);

/**
 * Qué cuenta como venta en la tienda (0.75.0): los estados que valen como pagados y cómo se cobra cada método de pago,
 * entre los que la tienda tiene de verdad.
 */
export function OrderSettingsCard({ workspaceId, siteId, canManage }: { workspaceId: string; siteId: string; canManage: boolean }) {
    const { t } = useTranslation();
    const client = useQueryClient();
    const url = `/api/w/${encodeURIComponent(workspaceId)}/sites/${encodeURIComponent(siteId)}/order-settings`;
    const queryKey = ['site-order-settings', workspaceId, siteId];
    const query = useQuery({ queryKey, queryFn: ({ signal }) => api.get<{ data: OrderSettings }>(url, signal) });
    const [draft, setDraft] = useState<OrderChoices | null>(null);
    const save = useMutation({
        mutationFn: (body: OrderChoices) => api.put<{ data: OrderSettings }>(url, body),
        onSuccess: (saved) => {
            client.setQueryData(queryKey, saved);
            setDraft(null);
            toast.success(t('sites.orders.saved'));
        },
        onError: (error) => toast.error(isApiError(error) ? error.message : t('errors.generic')),
    });
    const missingPaid = draft?.paid_statuses.length === 0;
    const missingCod = draft !== null && draft.cod_methods.length > 0 && draft.cod_paid_statuses.length === 0;
    const submit = () => (draft === null ? undefined : save.mutate(draft));
    useUnsaved(draft !== null, missingPaid || missingCod ? undefined : submit);

    if (blockedByError(query)) {
        return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    }
    if (query.isPending) {
        return <Skeleton className="igr:h-64 igr:rounded-xl" />;
    }

    const data = query.data.data;
    const value: OrderChoices = draft ?? { paid_statuses: data.paid_statuses, cod_methods: data.cod_methods, cod_paid_statuses: data.cod_paid_statuses, manual_methods: data.manual_methods };
    const change = (patch: Partial<OrderChoices>) => setDraft({ ...value, ...patch });
    const kindOf = (id: string): Kind => (value.cod_methods.includes(id) ? 'cod' : value.manual_methods.includes(id) ? 'manual' : 'online');
    const setKind = (id: string, kind: Kind) =>
        change({
            cod_methods: kind === 'cod' ? [...value.cod_methods.filter((x) => x !== id), id] : value.cod_methods.filter((x) => x !== id),
            manual_methods: kind === 'manual' ? [...value.manual_methods.filter((x) => x !== id), id] : value.manual_methods.filter((x) => x !== id),
        });

    return (
        <Card className="igr:max-w-3xl igr:overflow-hidden">
            <CardHeading className="igr:grid-cols-1" title={t('sites.orders.title')} description={t('sites.orders.description')} />
            <div className="igr:space-y-6 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                <StaleLine query={query} className="igr:mb-0" />
                {data.from_store ? null : <Callout>{t('sites.orders.oldPlugin')}</Callout>}

                <section className="igr:space-y-2">
                    <h3 className="igr:text-support igr:font-medium">{t('sites.orders.paid')}</h3>
                    <ChipGroup label={t('sites.orders.paid')}>
                        {data.statuses.map((s) => (
                            <Chip key={s.id} pressed={value.paid_statuses.includes(s.id)} disabled={!canManage} onClick={() => change({ paid_statuses: toggled(value.paid_statuses, s.id) })}>
                                {s.name}
                            </Chip>
                        ))}
                    </ChipGroup>
                    <FieldError message={missingPaid ? t('sites.orders.pickPaid') : undefined} />
                    <p className="igr:text-support igr:text-muted-foreground">{t('sites.orders.paidHelp')}</p>
                </section>

                {value.cod_methods.length > 0 ? (
                    <section className="igr:space-y-2">
                        <h3 className="igr:text-support igr:font-medium">{t('sites.orders.cod')}</h3>
                        <ChipGroup label={t('sites.orders.cod')}>
                            {data.statuses.map((s) => (
                                <Chip
                                    key={s.id}
                                    pressed={value.cod_paid_statuses.includes(s.id)}
                                    disabled={!canManage}
                                    onClick={() => change({ cod_paid_statuses: toggled(value.cod_paid_statuses, s.id) })}
                                >
                                    {s.name}
                                </Chip>
                            ))}
                        </ChipGroup>
                        <FieldError message={missingCod ? t('sites.orders.pickCod') : undefined} />
                        <p className="igr:text-support igr:text-muted-foreground">{t('sites.orders.codHelp')}</p>
                    </section>
                ) : null}
            </div>

            <section className="igr:border-t">
                <div className="igr:space-y-1 igr:px-4 igr:pt-4 igr:pb-3 igr:sm:px-5">
                    <h3 className="igr:text-support igr:font-medium">{t('sites.orders.methods')}</h3>
                    <p className="igr:text-support igr:text-muted-foreground">{data.methods.length === 0 ? t('sites.orders.noMethods') : t('sites.orders.methodsHelp')}</p>
                </div>
                {data.methods.length === 0 ? null : (
                    <ul className={CARD_ROWS}>
                        {data.methods.map((m) => (
                            <li key={m.id} className="igr:flex igr:flex-col igr:gap-1.5 igr:px-4 igr:py-2.5 igr:sm:flex-row igr:sm:items-center igr:sm:justify-between igr:sm:gap-3 igr:sm:px-5">
                                <label htmlFor={`method-${m.id}`} className="igr:min-w-0 igr:text-support igr:break-words">
                                    {m.name}
                                </label>
                                <Select id={`method-${m.id}`} className="igr:sm:w-72" value={kindOf(m.id)} disabled={!canManage} onChange={(e) => setKind(m.id, e.target.value as Kind)}>
                                    {KINDS.map((k) => (
                                        <option key={k} value={k}>
                                            {t(`sites.orders.kinds.${k}`)}
                                        </option>
                                    ))}
                                </Select>
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <CardFooter className="igr:justify-end">
                {canManage ? (
                    <Button disabled={draft === null || missingPaid || missingCod} loading={save.isPending} onClick={submit}>
                        {t('sites.orders.save')}
                    </Button>
                ) : (
                    <p className="igr:mr-auto igr:text-support igr:text-muted-foreground">{t('sites.orders.readOnly')}</p>
                )}
            </CardFooter>
        </Card>
    );
}

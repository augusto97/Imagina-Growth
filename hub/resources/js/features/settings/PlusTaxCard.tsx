import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Percent, Search, X } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { TOUCH_AROUND } from '@/components/ui/touch';
import { useDebounced } from '@/hooks/useDebounced';
import { useSuggestions } from '@/hooks/useSuggestions';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api, isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { plusTax } from '@/lib/plusTax';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';

type Mode = 'none' | 'all' | 'some';

interface Named {
    id: string;
    name: string;
}

interface Priced extends Named {
    price: string | null;
    plus_tax: boolean;
}

/** `GET plus-tax`: la regla de los productos y las marcas de los servicios y los paquetes. */
export interface PlusTaxSettings {
    products: { mode: Mode; total: number; marked: number; categories: Named[]; items: Named[] };
    services: Priced[];
    packages: Priced[];
    currency: string;
}

const key = (ws: string) => ['ws', ws, 'plus-tax'] as const;

/**
 * «Precios con IVA» (0.98.0): en un solo lugar, qué productos, servicios y paquetes se muestran con «+ IVA» al final. Es lo que se lee: no
 * cambia lo que se cobra. Lo mismo se marca también en cada servicio y en cada paquete.
 */
export function PlusTaxCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const saved = useQuery({ queryKey: key(workspace.id), queryFn: ({ signal }) => api.get<PlusTaxSettings>(`${wsPath(workspace.id)}/plus-tax`, signal) });
    const [draft, setDraft] = useState<PlusTaxSettings | null>(null);
    const data = draft ?? saved.data;
    const save = useMutation({
        mutationFn: (next: PlusTaxSettings) =>
            api.put<PlusTaxSettings>(`${wsPath(workspace.id)}/plus-tax`, {
                products: { mode: next.products.mode, categories: next.products.categories.map((c) => c.id), items: next.products.items.map((p) => p.id) },
                services: next.services.filter((s) => s.plus_tax).map((s) => s.id),
                packages: next.packages.filter((p) => p.plus_tax).map((p) => p.id),
            }),
        onSuccess: (now) => {
            qc.setQueryData(key(workspace.id), now);
            // Los precios de las demás pantallas (agenda, bandeja, correos) salen con lo que se acaba de marcar.
            void qc.invalidateQueries({ queryKey: ['ws', workspace.id], refetchType: 'none' });
            setDraft(null);
            toast.success(t('business.plusTax.saved'));
        },
        onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
    });
    const empty = data?.products.mode === 'some' && data.products.categories.length === 0 && data.products.items.length === 0;
    const submit = () => (data && !empty ? save.mutate(data) : undefined);
    useUnsaved(draft !== null, empty ? undefined : submit);

    const setProducts = (part: Partial<PlusTaxSettings['products']>) => (data ? setDraft({ ...data, products: { ...data.products, ...part } }) : undefined);
    const n = (v: number) => formatNumber(v, workspace.locale);

    return (
        <Card>
            <CardHeader className="igr:flex-row igr:items-start igr:gap-3">
                <IconTile icon={Percent} tone="amber" />
                <div className="igr:min-w-0">
                    <CardTitle>{t('business.plusTax.title')}</CardTitle>
                    <CardDescription className="igr:mt-0.5">{t('business.plusTax.description')}</CardDescription>
                </div>
            </CardHeader>
            <CardContent className="igr:space-y-6 igr:pt-3">
                <StaleLine query={saved} />
                {blockedByError(saved) ? (
                    <ErrorState error={saved.error} onRetry={() => void saved.refetch()} />
                ) : !data ? (
                    <Skeleton className="igr:h-28" />
                ) : (
                    <>
                        <section className="igr:space-y-3">
                            <h3 className="igr:text-support igr:font-semibold">{t('business.plusTax.products')}</h3>
                            {data.products.total === 0 ? (
                                <p className="igr:text-support igr:text-muted-foreground">{t('business.plusTax.productsEmpty')}</p>
                            ) : (
                                <>
                                    <SegmentedControl
                                        label={t('business.plusTax.products')}
                                        value={data.products.mode}
                                        onChange={(mode) => setProducts({ mode })}
                                        options={[
                                            { value: 'none', label: t('business.plusTax.productsNone') },
                                            { value: 'all', label: t('business.plusTax.productsAll') },
                                            { value: 'some', label: t('business.plusTax.productsSome') },
                                        ]}
                                    />
                                    {data.products.mode === 'some' ? (
                                        <div className="igr:grid igr:gap-4 igr:md:grid-cols-2">
                                            <Chosen
                                                type="categories"
                                                title={t('business.plusTax.categories')}
                                                help={t('business.plusTax.categoriesHelp')}
                                                placeholder={t('business.plusTax.addCategory')}
                                                value={data.products.categories}
                                                onChange={(categories) => setProducts({ categories })}
                                            />
                                            <Chosen
                                                type="products"
                                                title={t('business.plusTax.items')}
                                                placeholder={t('business.plusTax.addItem')}
                                                value={data.products.items}
                                                onChange={(items) => setProducts({ items })}
                                            />
                                        </div>
                                    ) : null}
                                    {data.products.mode !== 'none' ? (
                                        <p className={cn('igr:text-caption', empty ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>
                                            {empty
                                                ? t('business.plusTax.chooseSome')
                                                : [draft === null ? `${t('business.plusTax.marked', { count: data.products.marked, n: n(data.products.marked) })}.` : null, t('business.plusTax.productsNew')].filter(Boolean).join(' ')}
                                        </p>
                                    ) : null}
                                </>
                            )}
                        </section>
                        {(['services', 'packages'] as const).map((k) =>
                            data[k].length > 0 ? (
                                <Marks key={k} title={t(`business.plusTax.${k}`)} rows={data[k]} currency={data.currency} onChange={(rows) => setDraft({ ...data, [k]: rows })} />
                            ) : null,
                        )}
                    </>
                )}
            </CardContent>
            {data ? (
                <CardFooter className="igr:justify-end">
                    <Button onClick={submit} loading={save.isPending} disabled={draft === null || empty}>
                        {t('business.plusTax.save')}
                    </Button>
                </CardFooter>
            ) : null}
        </Card>
    );
}

/** Los servicios o los paquetes con precio, cada uno con su casilla y cómo se ve su precio. */
function Marks({ title, rows, currency, onChange }: { title: string; rows: Priced[]; currency: string; onChange: (next: Priced[]) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const all = rows.every((r) => r.plus_tax);
    return (
        <fieldset>
            <legend className="igr:sr-only">{title}</legend>
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-3">
                <h3 className="igr:text-support igr:font-semibold">{title}</h3>
                {rows.length > 1 ? (
                    <Button type="button" size="sm" variant="ghost" aria-label={`${t(all ? 'business.plusTax.none' : 'business.plusTax.all')}: ${title}`} onClick={() => onChange(rows.map((r) => ({ ...r, plus_tax: !all })))}>
                        {t(all ? 'business.plusTax.none' : 'business.plusTax.all')}
                    </Button>
                ) : null}
            </div>
            <ul className="igr:mt-2 igr:divide-y igr:rounded-lg igr:border">
                {rows.map((r) => (
                    <li key={r.id}>
                        <label className="igr:flex igr:cursor-pointer igr:items-center igr:gap-3 igr:px-3 igr:py-2 igr:text-support igr:pointer-coarse:min-h-11">
                            <input type="checkbox" checked={r.plus_tax} onChange={(e) => onChange(rows.map((x) => (x.id === r.id ? { ...x, plus_tax: e.target.checked } : x)))} />
                            <span className="igr:min-w-0 igr:flex-1 igr:break-words">{r.name}</span>
                            <span className="igr:shrink-0 igr:text-muted-foreground igr:tabular-nums">{plusTax(formatMoney(r.price, currency, workspace.locale), r.plus_tax, r.price)}</span>
                        </label>
                    </li>
                ))}
            </ul>
        </fieldset>
    );
}

/** Buscar y agregar categorías o productos; los elegidos se quitan con la «x». */
function Chosen({ type, title, help, placeholder, value, onChange }: { type: 'categories' | 'products'; title: string; help?: string; placeholder: string; value: Named[]; onChange: (next: Named[]) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const [q, setQ] = useState('');
    const term = useDebounced(q.trim(), 250);
    const found = useQuery({
        queryKey: [...key(workspace.id), type, term],
        queryFn: ({ signal }) => api.get<{ data: Named[] }>(`${wsPath(workspace.id)}/plus-tax/options?${new URLSearchParams({ type, q: term }).toString()}`, signal),
        placeholderData: keepPreviousData,
    });
    const options = (found.data?.data ?? []).filter((o) => !value.some((v) => v.id === o.id));
    const add = (o: Named | undefined) => {
        if (o === undefined) return;
        setQ('');
        onChange([...value, o]);
    };
    // Mientras llegan los de lo último que se escribió, Enter no elige uno de la búsqueda anterior.
    const list = useSuggestions({ count: term === q.trim() && !found.isPlaceholderData ? options.length : 0, onPick: (i) => add(options[i]) });
    return (
        <div className="igr:min-w-0 igr:space-y-2">
            <div>
                <label htmlFor={id} className="igr:text-support igr:font-medium">
                    {title}
                </label>
                {help ? <p className="igr:text-caption igr:text-muted-foreground">{help}</p> : null}
            </div>
            <div className="igr:relative">
                <Search aria-hidden className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" />
                <Input {...list.field} id={id} placeholder={placeholder} className="igr:pl-8" value={q} onChange={(e) => setQ(e.target.value)} />
                {list.open ? (
                    <ul {...list.list} aria-label={title} className="igr:absolute igr:z-20 igr:mt-1 igr:max-h-64 igr:w-full igr:overflow-auto igr:rounded-md igr:border igr:bg-popover igr:p-1 igr:shadow-md">
                        {options.length === 0 ? (
                            <li className="igr:px-2 igr:py-1.5 igr:text-caption igr:text-muted-foreground">{found.isFetching ? t('common.loading') : t('business.plusTax.noResults')}</li>
                        ) : (
                            options.map((o, i) => (
                                <li key={o.id} {...list.option(i)} className="igr:cursor-pointer igr:truncate igr:rounded igr:px-2 igr:py-1.5 igr:text-support igr:aria-selected:bg-accent igr:pointer-coarse:min-h-10">
                                    {o.name}
                                </li>
                            ))
                        )}
                    </ul>
                ) : null}
            </div>
            {value.length > 0 ? (
                <ul className="igr:flex igr:flex-wrap igr:gap-1.5" aria-label={title}>
                    {value.map((v) => (
                        <li key={v.id} className="igr:flex igr:max-w-full igr:items-center igr:gap-1.5 igr:rounded-md igr:border igr:bg-muted/50 igr:py-1 igr:pr-1.5 igr:pl-2 igr:text-caption">
                            <span className="igr:truncate">{v.name}</span>
                            <button
                                type="button"
                                aria-label={t('business.plusTax.remove', { name: v.name })}
                                onClick={() => {
                                    onChange(value.filter((x) => x.id !== v.id));
                                    document.getElementById(id)?.focus();
                                }}
                                className={cn('igr:rounded-sm igr:text-muted-foreground igr:outline-none igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring', TOUCH_AROUND)}
                            >
                                <X aria-hidden className="igr:size-3.5" />
                            </button>
                        </li>
                    ))}
                </ul>
            ) : null}
        </div>
    );
}

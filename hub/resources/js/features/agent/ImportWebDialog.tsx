import { Globe, RefreshCw, Search } from 'lucide-react';
import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { InlineFold } from '@/components/ui/fold';
import { Checkbox, Input } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { AllowVisits } from '@/features/sites/AllowVisits';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { bareHost, findPages, togglePage, type WebPage, type WebSearchProblem } from './knowledge';
import { useImportWeb, useWebPages } from './knowledgeApi';

/** Desde cuántas páginas hace falta un buscador para encontrar una. */
const MANY = 12;

/**
 * «Traer páginas de mi web»: las del sitio, para elegir cuáles sabe el agente. Dice en qué web buscó y deja buscar en otra; si no
 * encuentra nada, por qué y qué hacer (0.85.0: antes todo era «no encontramos el mapa», también con un firewall de por medio).
 */
export function ImportWebDialog({ siteUrl, max, onClose }: { siteUrl: string | null; max: number; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    // Vacía: la web conectada. Sin una, la persona escribe la dirección primero.
    const [address, setAddress] = useState('');
    const [choosing, setChoosing] = useState(siteUrl === null);
    const [selected, setSelected] = useState<string[]>([]);
    const search = useWebPages(workspace.id, address, siteUrl !== null || address !== '');
    const importWeb = useImportWeb(workspace.id);
    const invalid = isApiError(search.error) ? search.error.fieldErrors.address : undefined;
    const searching = search.isFetching;
    const found = searching ? undefined : search.data;
    const available = (found?.pages ?? []).filter((p) => !p.imported);
    const problem = found?.problem && found.problem.reason !== 'no_site' ? found.problem : null;
    const host = bareHost(address !== '' ? address : (siteUrl ?? ''));

    const lookIn = (next: string) => {
        setSelected([]);
        setChoosing(false);
        // La misma dirección otra vez: se busca de nuevo, sin lo que quedó en memoria.
        if (next === address) void search.refetch();
        else setAddress(next);
    };

    const submit = () => {
        const chosen = available.filter((p) => selected.includes(p.url)).map((p) => ({ url: p.url, title: p.title }));
        importWeb.mutate(chosen, {
            onSuccess: (r) => {
                toast.success(t('agent.knowledge.import.done', { count: r.sources.length }));
                onClose();
            },
            onError: (err) => toast.error(errorMessage(err, t)),
        });
    };

    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            {/* Todavía no hay nada que tocar: el foco va a la ventana, no a «Buscar en otra dirección». */}
            <DialogContent
                className="igr:sm:max-w-xl"
                onOpenAutoFocus={(e) => {
                    if (siteUrl === null) return;
                    e.preventDefault();
                    (e.currentTarget as HTMLElement).focus();
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('agent.knowledge.import.title')}</DialogTitle>
                    <DialogDescription>{t('agent.knowledge.import.description', { max })}</DialogDescription>
                </DialogHeader>

                <div className="igr:space-y-3.5">
                    {choosing || invalid !== undefined ? (
                        <AddressForm initial={address} sites={found?.sites ?? []} error={invalid} onSearch={lookIn} />
                    ) : (
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:text-support">
                            <p className="igr:flex igr:min-w-0 igr:flex-1 igr:basis-56 igr:items-center igr:gap-2 igr:font-medium" role="status">
                                <Globe className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                <span className="igr:min-w-0 igr:[overflow-wrap:anywhere]">
                                    {searching ? t('agent.knowledge.import.searching', { host }) : found && found.pages.length > 0 ? t('agent.knowledge.import.found', { count: found.pages.length, host }) : host}
                                </span>
                            </p>
                            <Button type="button" size="sm" variant="ghost" className="igr:-ml-2.5 igr:sm:-mr-2.5 igr:sm:ml-0" onClick={() => setChoosing(true)}>
                                {t('agent.knowledge.import.elsewhere')}
                            </Button>
                        </div>
                    )}

                    {searching ? <Searching /> : null}
                    {!searching && blockedByError(search) && invalid === undefined ? <ErrorState error={search.error} onRetry={() => void search.refetch()} /> : null}
                    {problem ? <Problem problem={problem} /> : null}
                    {found && found.pages.length > 0 ? <PagePicker pages={found.pages} more={found.more} max={max} selected={selected} onSelect={setSelected} /> : null}
                </div>

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose}>
                        {t(available.length > 0 ? 'agent.knowledge.dialog.cancel' : 'common.close')}
                    </Button>
                    {available.length > 0 ? (
                        <Button type="button" loading={importWeb.isPending} disabled={selected.length === 0} onClick={submit}>
                            {t(selected.length === 0 ? 'agent.knowledge.import.submitNone' : 'agent.knowledge.import.submit', { count: selected.length })}
                        </Button>
                    ) : null}
                    {/* Los pasos para arreglarlo van arriba; al terminarlos, lo que sigue está aquí. */}
                    {problem ? (
                        <Button type="button" onClick={() => lookIn(problem.other ?? address)}>
                            {problem.other ? <Search aria-hidden /> : <RefreshCw aria-hidden />}
                            {problem.other ? t('agent.knowledge.import.searchOther', { host: problem.other }) : t('agent.knowledge.import.again')}
                        </Button>
                    ) : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Buscar en otra web, en otra de las conectadas o en un mapa del sitio con otro nombre. */
function AddressForm({ initial, sites, error, onSearch }: { initial: string; sites: { url: string; name: string | null }[]; error: string | undefined; onSearch: (address: string) => void }) {
    const { t } = useTranslation();
    const [value, setValue] = useState(initial);
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        if (value.trim() !== '') onSearch(value.trim());
    };
    return (
        <form onSubmit={submit} noValidate>
            <Field label={t('agent.knowledge.import.address')} hint={t('agent.knowledge.import.addressHint')} error={error}>
                {(field) => (
                    <div className="igr:flex igr:gap-2">
                        <Input
                            {...field}
                            type="text"
                            inputMode="url"
                            autoCapitalize="none"
                            autoCorrect="off"
                            spellCheck={false}
                            maxLength={1000}
                            className="igr:min-w-0 igr:flex-1"
                            placeholder={t('agent.knowledge.import.addressPlaceholder')}
                            value={value}
                            onChange={(e) => setValue(e.target.value)}
                        />
                        <Button type="submit" variant="secondary" disabled={value.trim() === ''}>
                            <Search aria-hidden />
                            {t('agent.knowledge.import.search')}
                        </Button>
                    </div>
                )}
            </Field>
            {sites.length > 1 ? (
                <div className="igr:mt-3 igr:flex igr:flex-wrap igr:items-center igr:gap-1.5" role="group" aria-label={t('agent.knowledge.import.yourSites')}>
                    <span className="igr:text-caption igr:text-muted-foreground">{t('agent.knowledge.import.yourSites')}</span>
                    {sites.map((s) => (
                        <Button key={s.url} type="button" size="sm" variant="outline" onClick={() => onSearch(s.url)}>
                            {bareHost(s.url)}
                        </Button>
                    ))}
                </div>
            ) : null}
        </form>
    );
}

/** Una web lenta puede tardar medio minuto en armar su mapa: se dice, para que nadie cierre pensando que se quedó pegada. */
function Searching() {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-3" aria-busy>
            <div className="igr:space-y-3.5 igr:rounded-lg igr:border igr:p-3.5" aria-hidden>
                {['igr:w-1/3', 'igr:w-1/2', 'igr:w-2/5'].map((w) => (
                    <Skeleton key={w} className={cn('igr:h-4', w)} />
                ))}
            </div>
            <p className="igr:text-caption igr:text-muted-foreground">{t('agent.knowledge.import.searchingHint')}</p>
        </div>
    );
}

/** Encender el mapa del sitio ayuda si la web no lo tiene, está vacío o muestra otra cosa. */
const NO_MAP = ['not_found', 'not_sitemap', 'empty'];
/** Con estos motivos tampoco se podría leer cada página por separado. */
const CLOSED = ['blocked', 'login', 'timeout', 'unreachable', 'unsafe_url'];

function Problem({ problem }: { problem: WebSearchProblem }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-3">
            <Callout tone="warning">
                <p className="igr:text-foreground">{problem.message}</p>
                {NO_MAP.includes(problem.reason) ? <p className="igr:mt-1.5">{t('agent.knowledge.import.turnOn')}</p> : null}
                {CLOSED.includes(problem.reason) ? null : <p className="igr:mt-1.5">{t('agent.knowledge.import.byHand')}</p>}
            </Callout>
            {problem.reason === 'blocked' ? (
                <section className="igr:rounded-xl igr:border igr:p-3.5">
                    <h3 className="igr:mb-2.5 igr:text-body igr:font-semibold">{t('allowVisits.title')}</h3>
                    <AllowVisits ip={problem.seen_from} firewall={problem.firewall} />
                </section>
            ) : null}
            {problem.tried.length > 0 ? (
                <InlineFold label={t('agent.knowledge.import.tried')}>
                    <ul className="igr:mt-1.5 igr:space-y-1.5 igr:text-caption igr:text-muted-foreground">
                        {problem.tried.map((a) => (
                            <li key={a.url} className="igr:flex igr:flex-wrap igr:gap-x-2">
                                <a href={a.url} target="_blank" rel="noopener noreferrer" className="igr:min-w-0 igr:underline igr:underline-offset-2 igr:[overflow-wrap:anywhere] igr:hover:text-foreground">
                                    {a.url}
                                </a>
                                <span>{a.result}</span>
                            </li>
                        ))}
                    </ul>
                </InlineFold>
            ) : null}
        </div>
    );
}

function PagePicker({ pages, more, max, selected, onSelect }: { pages: WebPage[]; more: boolean; max: number; selected: string[]; onSelect: (urls: string[]) => void }) {
    const { t } = useTranslation();
    const [query, setQuery] = useState('');
    const shown = findPages(pages, query);
    const free = shown.filter((p) => !p.imported);
    if (pages.every((p) => p.imported)) return <p className="igr:text-support igr:text-muted-foreground">{t('agent.knowledge.import.allImported')}</p>;
    return (
        <div className="igr:space-y-2.5">
            {pages.length > MANY ? (
                <div className="igr:relative">
                    <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                    <Input type="search" className="igr:pl-9" aria-label={t('agent.knowledge.import.filter')} placeholder={t('agent.knowledge.import.filter')} maxLength={120} value={query} onChange={(e) => setQuery(e.target.value)} />
                </div>
            ) : null}
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-caption igr:text-muted-foreground">
                <span aria-live="polite">{t('agent.knowledge.import.selected', { count: selected.length, max })}</span>
                {selected.length > 0 ? (
                    <Button type="button" size="sm" variant="ghost" onClick={() => onSelect([])}>
                        {t('agent.knowledge.import.none')}
                    </Button>
                ) : free.length > 0 ? (
                    <Button type="button" size="sm" variant="ghost" onClick={() => onSelect(free.slice(0, max).map((p) => p.url))}>
                        {free.length <= max ? t('agent.knowledge.import.all') : t('agent.knowledge.import.firstN', { count: max })}
                    </Button>
                ) : null}
            </div>
            {shown.length === 0 ? (
                <p className="igr:rounded-lg igr:border igr:p-4 igr:text-center igr:text-support igr:text-muted-foreground">{t('agent.knowledge.import.noMatch', { query: query.trim() })}</p>
            ) : (
                <ul className="igr:max-h-[46vh] igr:divide-y igr:overflow-y-auto igr:rounded-lg igr:border">
                    {shown.map((p) => (
                        <li key={p.url}>
                            <label className={cn('igr:flex igr:items-start igr:gap-2.5 igr:p-2.5', p.imported ? 'igr:text-muted-foreground' : 'igr:cursor-pointer igr:hover:bg-accent/60')}>
                                <Checkbox
                                    className="igr:mt-0.5"
                                    checked={p.imported || selected.includes(p.url)}
                                    disabled={p.imported || (!selected.includes(p.url) && selected.length >= max)}
                                    onChange={() => onSelect(togglePage(selected, p.url, max))}
                                />
                                <span className="igr:min-w-0 igr:flex-1">
                                    <span className="igr:block igr:text-support igr:font-medium igr:[overflow-wrap:anywhere]">{p.title}</span>
                                    <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{p.url}</span>
                                </span>
                                {p.imported ? <Badge variant="secondary">{t('agent.knowledge.import.already')}</Badge> : null}
                            </label>
                        </li>
                    ))}
                </ul>
            )}
            {more ? <p className="igr:text-caption igr:text-muted-foreground">{t('agent.knowledge.import.more', { count: pages.length })}</p> : null}
        </div>
    );
}

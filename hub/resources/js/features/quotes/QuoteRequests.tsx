import { Inbox } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Select } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useQuoteRequests } from './api';
import { describeAnswers, formatRange, storedAnswers } from './model';
import type { Calculator, QuoteRequest } from './types';

/**
 * Las cotizaciones que llegan (0.61.0): quién pidió, qué pidió en palabras («Implante dental · 2 dientes»), en qué
 * calculadora y el rango que vio, en la moneda en que se calculó. Se filtran por calculadora (el editor llega con
 * `?calculadora=`); en el celular cada una es una tarjeta.
 */
export function QuoteRequests({ calculators, filter, onFilter, page, onPage }: { calculators: Calculator[]; filter: string; onFilter: (id: string) => void; page: number; onPage: (page: number) => void }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const requests = useQuoteRequests(workspace.id, filter, page);
    const byId = new Map(calculators.map((c) => [c.id, c]));
    const when = new Intl.DateTimeFormat(i18n.language, { dateStyle: 'medium', timeStyle: 'short' });
    const range = (r: QuoteRequest) => (r.estimate_min && r.estimate_max ? formatRange(r.estimate_min, r.estimate_max, r.currency, i18n.language) : '—');
    const asked = (r: QuoteRequest) => {
        const calc = r.calculator_id ? byId.get(r.calculator_id) : undefined;
        return calc ? describeAnswers(calc.definition, storedAnswers(calc.definition, r.answers), (k, o) => t(k, o ?? {}), i18n.language) : '';
    };
    const contact = (r: QuoteRequest) => (
        <span className="igr:inline-flex igr:min-w-0 igr:flex-wrap igr:items-center igr:gap-2">
            {r.contact ? (
                <Link to={`/w/${workspace.id}/contactos/${r.contact.id}`} className="igr:font-medium igr:hover:underline">
                    {r.contact.name ?? r.contact.phone ?? r.contact.email}
                </Link>
            ) : (
                <span className="igr:text-muted-foreground">{t('quotes.requests.anonymous')}</span>
            )}
            {r.lead_id ? (
                <Link to={`/w/${workspace.id}/leads?lead=${r.lead_id}`} className="igr:rounded-full igr:focus-visible:ring-2 igr:focus-visible:ring-ring">
                    <Badge variant="brand">{t('quotes.requests.lead')}</Badge>
                </Link>
            ) : null}
        </span>
    );
    const total = requests.data?.meta.total ?? null;
    const showCalc = filter === '' && calculators.length > 1;

    return (
        <Card id="cotizaciones" className="igr:mt-6 igr:scroll-mt-4">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3 igr:border-b igr:px-5 igr:py-4">
                <div className="igr:min-w-0">
                    <h2 className="igr:flex igr:items-center igr:gap-2 igr:text-section igr:font-semibold">
                        {t('quotes.requests.title')}
                        {total !== null && total > 0 ? (
                            <Badge variant="outline" className="igr:tabular-nums">
                                {total}
                            </Badge>
                        ) : null}
                    </h2>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('quotes.requests.help')}</p>
                </div>
                {calculators.length > 1 || filter !== '' ? (
                    <Select aria-label={t('quotes.requests.filter')} className="igr:h-9 igr:w-auto igr:max-w-full" value={filter} onChange={(e) => onFilter(e.target.value)}>
                        <option value="">{t('quotes.requests.all')}</option>
                        {calculators.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.name}
                            </option>
                        ))}
                    </Select>
                ) : null}
            </div>
            <CardContent className="igr:p-0">
                {requests.isPending ? (
                    <div className="igr:space-y-2 igr:p-5" aria-busy>
                        {[0, 1, 2].map((i) => (
                            <Skeleton key={i} className="igr:h-10" />
                        ))}
                    </div>
                ) : requests.isError ? (
                    <div className="igr:p-5">
                        <ErrorState error={requests.error} onRetry={() => void requests.refetch()} />
                    </div>
                ) : requests.data.data.length === 0 ? (
                    <div className="igr:flex igr:flex-col igr:items-center igr:gap-2 igr:px-6 igr:py-10 igr:text-center">
                        <span className="igr:grid igr:size-10 igr:place-items-center igr:rounded-full igr:bg-muted igr:text-muted-foreground">
                            <Inbox className="igr:size-5" aria-hidden />
                        </span>
                        <p className="igr:max-w-md igr:text-support igr:text-muted-foreground">{filter !== '' ? t('quotes.requests.emptyFiltered') : t('quotes.requests.empty')}</p>
                    </div>
                ) : (
                    <>
                        <Table className="igr:max-md:hidden">
                            <THead>
                                <TR>
                                    <TH>{t('quotes.requests.when')}</TH>
                                    <TH>{t('quotes.requests.contact')}</TH>
                                    <TH>{t('quotes.requests.asked')}</TH>
                                    <TH className="igr:text-right">{t('quotes.requests.estimate')}</TH>
                                </TR>
                            </THead>
                            <TBody>
                                {requests.data.data.map((r) => {
                                    const summary = asked(r);
                                    return (
                                        <TR key={r.id}>
                                            <TD className="igr:whitespace-nowrap igr:tabular-nums igr:text-muted-foreground">{when.format(new Date(r.created_at))}</TD>
                                            <TD>{contact(r)}</TD>
                                            <TD className="igr:max-w-md">
                                                <span className="igr:block igr:truncate">{summary || r.calculator}</span>
                                                {showCalc && summary ? <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{r.calculator}</span> : null}
                                            </TD>
                                            <TD className="igr:whitespace-nowrap igr:text-right igr:font-medium igr:tabular-nums">{range(r)}</TD>
                                        </TR>
                                    );
                                })}
                            </TBody>
                        </Table>
                        <ul className="igr:divide-y igr:md:hidden">
                            {requests.data.data.map((r) => {
                                const summary = asked(r);
                                return (
                                    <li key={r.id} className="igr:space-y-1 igr:px-4 igr:py-3">
                                        <div className="igr:flex igr:items-start igr:justify-between igr:gap-3">
                                            {contact(r)}
                                            <span className="igr:shrink-0 igr:text-[13px] igr:font-semibold igr:tabular-nums">{range(r)}</span>
                                        </div>
                                        {summary ? <p className="igr:text-[13px]">{summary}</p> : null}
                                        <p className="igr:text-caption igr:text-muted-foreground">
                                            {when.format(new Date(r.created_at))}
                                            {showCalc || !summary ? ` · ${r.calculator}` : ''}
                                        </p>
                                    </li>
                                );
                            })}
                        </ul>
                        {requests.data.meta.last_page > 1 ? (
                            <div className="igr:flex igr:items-center igr:justify-end igr:gap-2 igr:border-t igr:px-4 igr:py-2.5 igr:text-[13px]">
                                <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => onPage(page - 1)}>
                                    {t('quotes.requests.prev')}
                                </Button>
                                <span className="igr:tabular-nums">{t('quotes.requests.page', { page, pages: requests.data.meta.last_page })}</span>
                                <Button size="sm" variant="outline" disabled={page >= requests.data.meta.last_page} onClick={() => onPage(page + 1)}>
                                    {t('quotes.requests.next')}
                                </Button>
                            </div>
                        ) : null}
                    </>
                )}
            </CardContent>
        </Card>
    );
}

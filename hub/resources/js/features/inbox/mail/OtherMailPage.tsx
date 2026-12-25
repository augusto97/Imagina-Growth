import { Inbox, ListChecks, Mail, Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { LockedState } from '@/components/ui/locked-state';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useDebounced } from '@/hooks/useDebounced';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useNow } from '@/hooks/useNow';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { type MailReason, type OtherMailRow, useOtherMail } from './api';
import { SENDERS_CARD } from './MailSendersCard';
import { OtherMailSheet } from './OtherMailSheet';
import { ReasonBadge, useMailWords } from './words';

const REASONS: readonly MailReason[] = ['automatic', 'bulk', 'forwarded', 'spam', 'not_chat', 'too_many', 'own', 'duplicate', 'bounce', 'no_sender', 'too_large', 'virus', 'unreadable'];

/**
 * «Conversaciones → Otros correos» (0.96.0, docs/diseno/correo-que-entra.md §3): `bandeja/otros-correos?motivo=&q=&correo=`. Los que llegaron y no son
 * un chat, con el porqué. No cuentan como pendientes ni avisan: es para encontrar el que se esperaba y decir «Este sí es un chat».
 */
export function OtherMailPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const allowed = useCan('useInbox');
    const canManage = useCan('manageInbox');
    const phone = useMedia(PHONE_QUERY);
    const [text, setText] = useState(params.get('q') ?? '');
    const q = useDebounced(text.trim(), 350);
    const reason = REASONS.find((r) => r === params.get('motivo')) ?? null;
    const list = useOtherMail(workspace.id, { reason, q }, allowed);
    const open = params.get('correo');

    const put = (name: string, value: string | null, replace = true) =>
        setParams(
            (was) => {
                const p = new URLSearchParams(was);
                if (value === null || value === '') p.delete(name);
                else p.set(name, value);
                return p;
            },
            { replace },
        );
    useEffect(() => {
        if ((params.get('q') ?? '') === q) return;
        const p = new URLSearchParams(params);
        if (q !== '') p.set('q', q);
        else p.delete('q');
        setParams(p, { replace: true });
    }, [q, params, setParams]);

    const rows = list.data?.pages.flatMap((p) => p.data) ?? [];
    // Al buscar se lee por tandas: si en una no hay ninguno y quedan más viejos, se sigue.
    const { hasNextPage, isFetchingNextPage, fetchNextPage, isError } = list;
    const digging = q !== '' && rows.length === 0 && hasNextPage && !isError;
    useEffect(() => {
        if (digging && !isFetchingNextPage) void fetchNextPage();
    }, [digging, isFetchingNextPage, fetchNextPage]);

    if (!allowed) {
        return (
            <div className="igr:space-y-5">
                <PageHeader title={t('otherMail.title')} description={t('otherMail.description')} />
                <LockedState title={t('otherMail.forbiddenTitle')} description={t('otherMail.forbidden')} />
            </div>
        );
    }
    const first = list.data?.pages[0];
    const reasons = REASONS.filter((r) => r === reason || first?.reasons?.includes(r));
    const blocked = blockedByError(list);
    const never = first !== undefined && rows.length === 0 && q === '' && reason === null;
    const look = (id: string) => put('correo', id, false);
    const remembered = (
        <Link to={`/w/${workspace.id}/bandeja?tab=ajustes#${SENDERS_CARD}`}>
            <ListChecks aria-hidden />
            {t('otherMail.remembered')}
        </Link>
    );

    return (
        <div>
            <PageHeader
                title={t('otherMail.title')}
                description={t('otherMail.description')}
                actions={
                    !canManage || never ? undefined : phone ? (
                        <MoreMenu label={t('otherMail.options')}>
                            <DropdownMenuItem asChild>{remembered}</DropdownMenuItem>
                        </MoreMenu>
                    ) : (
                        <Button asChild variant="ghost">
                            {remembered}
                        </Button>
                    )
                }
            />
            <StaleLine query={list} />
            {blocked ? <ErrorState error={list.error} onRetry={() => void list.refetch()} /> : null}
            {!blocked && !never ? (
                <div className="igr:mb-3 igr:space-y-3">
                    <div className="igr:relative igr:max-w-sm">
                        <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                        <Input type="search" className="igr:pl-9" aria-label={t('otherMail.search')} placeholder={t('otherMail.searchShort')} maxLength={120} value={text} onChange={(e) => setText(e.target.value)} />
                    </div>
                    {reasons.length > 1 || reason !== null ? (
                        <ChipGroup label={t('otherMail.label')} scroll>
                            <Chip pressed={reason === null} onClick={() => put('motivo', null)}>
                                {t('otherMail.every')}
                            </Chip>
                            {reasons.map((r) => (
                                <Chip key={r} pressed={reason === r} onClick={() => put('motivo', r)}>
                                    {t(`otherMail.reason.${r}`)}
                                </Chip>
                            ))}
                        </ChipGroup>
                    ) : null}
                </div>
            ) : null}
            {list.isPending && !blocked ? <Loading /> : null}
            {digging ? (
                <p className="igr:py-6 igr:text-center igr:text-support igr:text-muted-foreground" role="status">
                    {t('otherMail.searching', { q })}
                </p>
            ) : first !== undefined && rows.length === 0 ? (
                <Nothing never={never} q={q} onClear={() => setText('')} />
            ) : null}
            {rows.length > 0 ? (
                <Card className={cn('igr:overflow-hidden igr:transition-opacity', list.isPlaceholderData && 'igr:opacity-60')} aria-busy={list.isPlaceholderData || undefined}>
                    {phone ? <Cards rows={rows} onOpen={look} /> : <Rows rows={rows} open={open} onOpen={look} />}
                </Card>
            ) : null}
            {hasNextPage && !digging ? (
                <div className="igr:mt-3 igr:flex igr:justify-center">
                    <Button variant="ghost" loading={isFetchingNextPage} onClick={() => void fetchNextPage()}>
                        {t('otherMail.more')}
                    </Button>
                </div>
            ) : null}
            <OtherMailSheet id={open} row={rows.find((r) => r.id === open)} onClose={() => put('correo', null)} />
        </div>
    );
}

/** Sin ninguno: porque todavía no se recibe un correo, porque no ha llegado nada de esto o porque la búsqueda no lo encontró. */
function Nothing({ never, q, onClear }: { never: boolean; q: string; onClear: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canConnect = useCan('manageWorkspace');
    if (!never) {
        return (
            <EmptyState
                size="compact"
                icon={Search}
                title={q !== '' ? t('otherMail.empty.search', { q }) : t('otherMail.empty.filtered')}
                description={q !== '' ? t('otherMail.empty.searchTip') : undefined}
                action={
                    q !== '' ? (
                        <Button size="sm" variant="outline" onClick={onClear}>
                            {t('otherMail.empty.clear')}
                        </Button>
                    ) : undefined
                }
            />
        );
    }
    if (canConnect && workspace.connections?.channels.includes('mailbox') === false) {
        return (
            <EmptyState
                icon={Mail}
                title={t('otherMail.start.title')}
                description={t('otherMail.start.description')}
                action={
                    <Button asChild>
                        <Link to={`/w/${workspace.id}/conexiones?tarjeta=email&correo=recibir`}>{t('otherMail.start.action')}</Link>
                    </Button>
                }
            />
        );
    }
    return <EmptyState icon={Inbox} title={t('otherMail.empty.title')} description={t('otherMail.empty.description')} />;
}

/** A cuál dirección llegó cada uno, solo si los que se ven no llegaron todos a la misma. */
const severalBoxes = (rows: readonly OtherMailRow[]): boolean => new Set(rows.map((r) => r.mailbox)).size > 1;

function Rows({ rows, open, onOpen }: { rows: OtherMailRow[]; open: string | null; onOpen: (id: string) => void }) {
    const { t } = useTranslation();
    const several = severalBoxes(rows);
    return (
        <Table aria-label={t('otherMail.title')}>
            <THead>
                <TR>
                    <TH>{t('otherMail.cols.from')}</TH>
                    <TH>{t('otherMail.cols.subject')}</TH>
                    <TH>{t('otherMail.cols.why')}</TH>
                    <TH>{t('otherMail.cols.at')}</TH>
                </TR>
            </THead>
            <TBody>
                {rows.map((row) => (
                    <Row key={row.id} row={row} box={several ? row.mailbox : null} active={open === row.id} onOpen={() => onOpen(row.id)} />
                ))}
            </TBody>
        </Table>
    );
}

function Row({ row, box, active, onOpen }: { row: OtherMailRow; box: string | null; active: boolean; onOpen: () => void }) {
    const { workspace } = useWorkspace();
    const now = useNow();
    const { who, email, subject } = useMailWords(row);
    return (
        <TR className={cn('igr:cursor-pointer', active && 'igr:bg-brand-soft/50 igr:hover:bg-brand-soft/70')} onClick={onOpen}>
            <TD className="igr:max-w-56">
                <span className="igr:block igr:truncate igr:font-medium">{who}</span>
                {email ? <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{email}</span> : null}
            </TD>
            <TD className="igr:w-[45%] igr:max-w-80">
                <button
                    type="button"
                    className="igr:block igr:max-w-full igr:truncate igr:text-left igr:outline-none igr:hover:underline igr:focus-visible:underline"
                    onClick={(e) => {
                        e.stopPropagation();
                        onOpen();
                    }}
                >
                    {subject}
                </button>
                {box ? <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{box}</span> : null}
            </TD>
            <TD>
                <ReasonBadge reason={row.reason} />
            </TD>
            <TD className="igr:whitespace-nowrap igr:text-muted-foreground">
                <time dateTime={row.at} title={formatDateTime(row.at, workspace.locale, workspace.timezone)}>
                    {formatRelative(row.at, workspace.locale, now)}
                </time>
            </TD>
        </TR>
    );
}

/** En el celular, un renglón grande por correo: quién, cuándo, el asunto y por qué no fue un chat. */
function Cards({ rows, onOpen }: { rows: OtherMailRow[]; onOpen: (id: string) => void }) {
    const several = severalBoxes(rows);
    return (
        <ul className="igr:divide-y">
            {rows.map((row) => (
                <li key={row.id}>
                    <MailCard row={row} box={several ? row.mailbox : null} onOpen={() => onOpen(row.id)} />
                </li>
            ))}
        </ul>
    );
}

function MailCard({ row, box, onOpen }: { row: OtherMailRow; box: string | null; onOpen: () => void }) {
    const { workspace } = useWorkspace();
    const now = useNow();
    const { who, subject } = useMailWords(row);
    return (
        <button type="button" className="igr:block igr:w-full igr:space-y-1 igr:px-4 igr:py-3 igr:text-left igr:hover:bg-muted/40 igr:active:bg-muted/60" onClick={onOpen}>
            <span className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                <span className="igr:min-w-0 igr:truncate igr:text-body igr:font-medium">{who}</span>
                <time dateTime={row.at} className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">
                    {formatRelative(row.at, workspace.locale, now)}
                </time>
            </span>
            <span className="igr:line-clamp-2 igr:text-support">{subject}</span>
            <span className="igr:flex igr:items-center igr:gap-2 igr:text-caption igr:text-muted-foreground">
                <ReasonBadge reason={row.reason} />
                {box ? <span className="igr:min-w-0 igr:truncate">{box}</span> : null}
            </span>
        </button>
    );
}

function Loading() {
    return (
        <Card className="igr:divide-y" aria-busy>
            {[0, 1, 2, 3].map((i) => (
                <div key={i} className="igr:flex igr:items-center igr:justify-between igr:gap-4 igr:px-4 igr:py-3 igr:sm:px-5">
                    <div className="igr:min-w-0 igr:flex-1 igr:space-y-2">
                        <Skeleton className="igr:h-4 igr:w-40 igr:max-w-full" />
                        <Skeleton className="igr:h-3 igr:w-64 igr:max-w-full" />
                    </div>
                    <Skeleton className="igr:h-5 igr:w-20" />
                </div>
            ))}
        </Card>
    );
}

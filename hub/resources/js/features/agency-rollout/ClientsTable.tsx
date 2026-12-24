import { Search } from 'lucide-react';
import { type ReactNode, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Input, Select } from '@/components/ui/input';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { cn } from '@/lib/cn';
import { canTake, type Decisions, isOn, MANY, shown, STATE_TONE, type StateFilter, stateCounts, toggle } from './model';
import type { RolloutClient } from './types';
import { happens } from './words';

/**
 * Todos los clientes y qué pasaría en cada uno (0.94.0): nada cambia hasta «Llevar». Viene elegido lo que no le quita nada a nadie; lo demás se
 * elige aquí o mirando a cada cliente.
 */
export function ClientsTable({
    clients,
    kit,
    decisions,
    onDecisions,
    onOpen,
    onPublish,
    onAttach,
    busy,
}: {
    clients: RolloutClient[];
    kit: boolean;
    decisions: Decisions;
    onDecisions: (next: Decisions) => void;
    onOpen: (client: RolloutClient) => void;
    onPublish: (client: RolloutClient) => void;
    onAttach: (client: RolloutClient) => void;
    /** El cliente que tiene algo en camino. */
    busy: string | null;
}) {
    const { t } = useTranslation();
    const phone = useMedia(PHONE_QUERY);
    const [filter, setFilter] = useState<StateFilter>('all');
    const [search, setSearch] = useState('');
    const counts = useMemo(() => stateCounts(clients), [clients]);
    // Al llevar o publicar, un estado se puede quedar sin nadie: la lista vuelve completa en lugar de quedar vacía.
    const on = filter === 'all' || counts.some((c) => c.state === filter) ? filter : 'all';
    const rows = useMemo(() => shown(clients, on, search), [clients, on, search]);
    const able = rows.filter(canTake);
    const picked = able.filter((c) => isOn(c, decisions)).length;
    const all = (value: boolean) => onDecisions(able.reduce((d, c) => (isOn(c, d) === value ? d : toggle(d, c, value)), decisions));
    const row = (c: RolloutClient) => ({
        client: c,
        kit,
        on: isOn(c, decisions),
        lines: happens(t, c, decisions),
        busy: busy === c.id,
        onToggle: (value: boolean) => onDecisions(toggle(decisions, c, value)),
        onOpen: () => onOpen(c),
        onPublish: () => onPublish(c),
        onAttach: () => onAttach(c),
    });
    const everyone = <PickAll picked={picked} able={able.length} onChange={all} />;
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('agencyRollout.clients.title')} description={t('agencyRollout.clients.help')} />
            {clients.length > MANY || counts.length > 1 ? (
                <div className="igr:flex igr:flex-wrap igr:gap-2 igr:px-4 igr:pb-4 igr:sm:px-5">
                    {clients.length > MANY ? (
                        <div className="igr:relative igr:min-w-0 igr:flex-1 igr:basis-40 igr:sm:max-w-64">
                            <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                            <Input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder={t('agencyRollout.clients.search')} aria-label={t('agencyRollout.clients.search')} className="igr:pl-9" />
                        </div>
                    ) : null}
                    {counts.length > 1 ? (
                        <Select value={on} onChange={(e) => setFilter(e.target.value as StateFilter)} aria-label={t('agencyRollout.clients.filter')} className="igr:max-sm:flex-1 igr:max-sm:basis-40 igr:sm:w-auto">
                            <option value="all">{t('agencyRollout.clients.all', { count: clients.length })}</option>
                            {counts.map((c) => (
                                <option key={c.state} value={c.state}>
                                    {t('agencyRollout.clients.option', { state: t(`agencyRollout.states.${c.state}`), count: c.count })}
                                </option>
                            ))}
                        </Select>
                    ) : null}
                </div>
            ) : null}
            {rows.length === 0 ? (
                <p className="igr:border-t igr:px-4 igr:py-8 igr:text-center igr:text-support igr:text-muted-foreground igr:sm:px-5">{t('agencyRollout.clients.none')}</p>
            ) : phone ? (
                <>
                    {able.length > 1 ? (
                        <label className="igr:flex igr:min-h-11 igr:items-center igr:gap-3 igr:border-t igr:px-4 igr:text-support igr:text-muted-foreground">
                            {everyone}
                            {t('agencyRollout.clients.pickAll')}
                        </label>
                    ) : null}
                    <ul className={CARD_ROWS} aria-label={t('agencyRollout.clients.title')}>
                        {rows.map((c) => (
                            <Item key={c.id} {...row(c)} />
                        ))}
                    </ul>
                </>
            ) : (
                <Table aria-label={t('agencyRollout.clients.title')}>
                    <THead>
                        <TR>
                            <TH className="igr:w-10">{able.length > 0 ? everyone : <span className="igr:sr-only">{t('agencyRollout.clients.pick')}</span>}</TH>
                            <TH>{t('agencyRollout.clients.client')}</TH>
                            <TH>{t('agencyRollout.clients.state')}</TH>
                            <TH>{t('agencyRollout.clients.happens')}</TH>
                            <TH>
                                <span className="igr:sr-only">{t('agencyRollout.clients.review')}</span>
                            </TH>
                        </TR>
                    </THead>
                    <TBody>
                        {rows.map((c) => (
                            <Row key={c.id} {...row(c)} />
                        ))}
                    </TBody>
                </Table>
            )}
        </Card>
    );
}

interface RowProps {
    client: RolloutClient;
    kit: boolean;
    on: boolean;
    lines: string[];
    busy: boolean;
    onToggle: (on: boolean) => void;
    onOpen: () => void;
    onPublish: () => void;
    onAttach: () => void;
}

const BOX = 'igr:size-4 igr:accent-primary';

function PickAll({ picked, able, onChange }: { picked: number; able: number; onChange: (on: boolean) => void }) {
    const { t } = useTranslation();
    const ref = useRef<HTMLInputElement>(null);
    useEffect(() => {
        if (ref.current) ref.current.indeterminate = picked > 0 && picked < able;
    });
    return <input ref={ref} type="checkbox" className={BOX} checked={picked === able && able > 0} onChange={() => onChange(picked < able)} aria-label={t('agencyRollout.clients.pickAll')} />;
}

/** En un cliente que no se puede elegir, la casilla no sale: el estado ya dice por qué. */
function PickOne({ client, on, onToggle }: Pick<RowProps, 'client' | 'on' | 'onToggle'>) {
    const { t } = useTranslation();
    return canTake(client) ? <input type="checkbox" className={BOX} checked={on} onChange={(e) => onToggle(e.target.checked)} aria-label={t('agencyRollout.clients.pickOne', { client: client.name })} /> : null;
}

function Name({ client, onOpen, className }: Pick<RowProps, 'client' | 'onOpen'> & { className?: string }) {
    const { t } = useTranslation();
    return (
        <>
            <button
                type="button"
                onClick={onOpen}
                className={cn('igr:rounded-sm igr:text-left igr:font-medium igr:break-words igr:text-foreground igr:underline-offset-4 igr:hover:underline igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring', className)}
            >
                {client.name}
            </button>
            {client.origin ? <div className="igr:text-caption igr:text-muted-foreground">{t('agencyRollout.clients.origin')}</div> : null}
        </>
    );
}

function State({ client, kit }: Pick<RowProps, 'client' | 'kit'>) {
    const { t } = useTranslation();
    const version = kit ? null : client.units[0]?.version;
    const older = version !== null && version !== undefined && (client.state === 'update' || client.state === 'changed' || client.state === 'detached' || client.state === 'lookalike');
    return (
        <>
            <Badge variant={STATE_TONE[client.state]}>{t(`agencyRollout.states.${client.state}`)}</Badge>
            {older ? <div className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{t('agencyRollout.clients.version', { version })}</div> : null}
        </>
    );
}

function Lines({ client, lines, on }: Pick<RowProps, 'client' | 'lines' | 'on'>) {
    const { t } = useTranslation();
    const uses = on ? client.units.find((u) => u.uses !== null && (u.state === 'update' || u.state === 'changed'))?.uses : undefined;
    const [first, ...rest] = lines;
    return (
        <>
            <p className={cn('igr:text-support', !on && 'igr:text-muted-foreground')}>{first}</p>
            {rest.map((line) => (
                <p key={line} className="igr:text-caption igr:text-muted-foreground">
                    {line}
                </p>
            ))}
            {uses ? <p className="igr:text-caption igr:text-muted-foreground">{t('agencyRollout.clients.uses', { what: uses })}</p> : null}
        </>
    );
}

function Action({ client, busy, onOpen, onPublish, onAttach }: RowProps): ReactNode {
    const { t } = useTranslation();
    const title = (key: string) => t(key, { client: client.name });
    if (client.state === 'draft' && client.units.some((u) => u.rollout !== null)) {
        return (
            <Button size="sm" variant="soft" loading={busy} onClick={onPublish} aria-label={title('agencyRollout.clients.publishOf')}>
                {t('agencyRollout.act.publish')}
            </Button>
        );
    }
    if (client.state === 'detached') {
        return (
            <Button size="sm" variant="outline" loading={busy} onClick={onAttach} aria-label={title('agencyRollout.clients.attachOf')}>
                {t('agencyRollout.act.attach')}
            </Button>
        );
    }
    if (client.state === 'running' || client.state === 'checking' || (client.state === 'blocked' && !client.has)) {
        return null;
    }
    // Lo que alguien tiene que mirar lleva el botón a la vista; lo demás se abre igual, sin pedir atención.
    const asks = client.state === 'changed' || client.state === 'lookalike';
    return (
        <Button size="sm" variant={asks ? 'soft' : 'ghost'} onClick={onOpen} aria-label={title(asks ? 'agencyRollout.clients.reviewOf' : 'agencyRollout.clients.seeOf')}>
            {t(asks ? 'agencyRollout.act.review' : 'agencyRollout.act.see')}
        </Button>
    );
}

function Row(props: RowProps) {
    const { client, on } = props;
    return (
        <TR className={on ? 'igr:bg-brand-soft/30' : undefined}>
            <TD>
                <PickOne {...props} />
            </TD>
            <TD className="igr:max-w-56">
                <Name {...props} />
            </TD>
            <TD className="igr:whitespace-nowrap">
                <State {...props} />
            </TD>
            <TD className="igr:min-w-56">
                <Lines client={client} lines={props.lines} on={on} />
            </TD>
            <TD className="igr:text-right">
                <Action {...props} />
            </TD>
        </TR>
    );
}

function Item(props: RowProps) {
    const { client, on } = props;
    return (
        <li className={cn('igr:flex igr:gap-3 igr:p-4', on && 'igr:bg-brand-soft/30')}>
            <span className="igr:flex igr:w-4 igr:shrink-0 igr:justify-center igr:pt-1">
                <PickOne {...props} />
            </span>
            <div className="igr:min-w-0 igr:flex-1 igr:space-y-1.5">
                <div className="igr:flex igr:items-start igr:justify-between igr:gap-3">
                    <div className="igr:min-w-0">
                        <Name {...props} className="igr:text-body" />
                    </div>
                    <div className="igr:shrink-0 igr:text-right">
                        <State {...props} />
                    </div>
                </div>
                <div className="igr:flex igr:items-center igr:justify-between igr:gap-3">
                    <div className="igr:min-w-0">
                        <Lines client={client} lines={props.lines} on={on} />
                    </div>
                    <Action {...props} />
                </div>
            </div>
        </li>
    );
}

import { Globe } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { AddressAnswer, SiteAddress, SiteDetail } from '@/api/types';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardFooter, CardHeading } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { isApiError } from '@/lib/api';
import { formatDate, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useAnswerAddress } from './api';

/*
 * Otra dirección con las claves de un sitio (0.84.0, S36 y S37; api-connector.md §4.3): una copia de prueba, un cambio de
 * dominio o dos direcciones del mismo sitio. Lo que llega se guarda aparte hasta que el dueño responde, o hasta que se sabe que
 * el sitio se mudó.
 */

const ANSWERS: readonly AddressAnswer[] = ['copy', 'moved', 'both'];
const CURRENT_ANSWER: Partial<Record<SiteAddress['status'], AddressAnswer>> = { copy: 'copy', allowed: 'both' };

function Answers({ site, address, value, onChange, name }: { site: SiteDetail; address: SiteAddress; value: AddressAnswer | null; onChange: (value: AddressAnswer) => void; name: string }) {
    const { t } = useTranslation();
    const names = { address: address.address, host: site.host };
    // La que tenía antes no es «de prueba»: es el sitio viejo, que alguien dejó encendido.
    const old = address.former_at !== null;
    return (
        <>
            {ANSWERS.map((answer) => (
                <ChoiceCard
                    key={answer}
                    name={name}
                    value={answer}
                    size="sm"
                    checked={value === answer}
                    onChange={() => onChange(answer)}
                    title={t(answer === 'copy' && old ? 'sites.address.answer.old.title' : `sites.address.answer.${answer}.title`)}
                    description={t(`sites.address.answer.${answer}.help`, names)}
                    badge={address.suggestion === answer ? <Badge variant="brand">{t('sites.address.likely')}</Badge> : null}
                />
            ))}
        </>
    );
}

function useSaveAnswer(workspaceId: string, site: SiteDetail, onSaved?: () => void) {
    const { t } = useTranslation();
    const save = useAnswerAddress(workspaceId, site.id);
    const run = (address: SiteAddress, answer: AddressAnswer) =>
        save.mutate(
            { address: address.id, answer },
            {
                onSuccess: () => {
                    toast.success(t(`sites.address.saved.${answer}`, { address: address.address }), answer === 'copy' ? undefined : t('sites.address.savedHelp'));
                    onSaved?.();
                },
                onError: (e) => toast.error(t('sites.actions.failed'), isApiError(e) && e.message !== '' ? (Object.values(e.fieldErrors)[0] ?? e.message) : t('errors.generic')),
            },
        );
    return { run, saving: save.isPending };
}

/** La pregunta en el detalle del sitio. Con varias direcciones por responder, una a la vez. */
export function SiteAddressQuestion({ workspaceId, site, canManage, locale = 'es-CO' }: { workspaceId: string; site: SiteDetail; canManage: boolean; locale?: string }) {
    const pending = (site.addresses ?? []).filter((a) => a.status === 'pending');
    const [first] = pending;
    return first ? <Question key={first.id} workspaceId={workspaceId} site={site} address={first} more={pending.length - 1} canManage={canManage} locale={locale} /> : null;
}

function Question({ workspaceId, site, address, more, canManage, locale }: { workspaceId: string; site: SiteDetail; address: SiteAddress; more: number; canManage: boolean; locale: string }) {
    const { t } = useTranslation();
    const id = useId();
    const [answer, setAnswer] = useState<AddressAnswer | null>(null);
    const { run, saving } = useSaveAnswer(workspaceId, site);
    const title = t('sites.address.title', { address: address.address });
    return (
        <Card role="region" aria-labelledby={id} className="igr:mb-4 igr:overflow-hidden igr:border-warning-line">
            <CardHeading
                id={id}
                className="igr:grid-cols-1"
                title={title}
                description={
                    <>
                        {t('sites.address.body', { host: site.host })}
                        {address.reason ? <span className="igr:mt-1 igr:block igr:font-medium igr:text-foreground">{t(`sites.address.reason.${address.reason}`, { host: site.host })}</span> : null}
                    </>
                }
            />
            {canManage ? (
                <fieldset className="igr:grid igr:gap-2.5 igr:px-4 igr:pb-4 igr:sm:px-5 igr:lg:grid-cols-3">
                    <legend className="igr:sr-only">{title}</legend>
                    <Answers site={site} address={address} value={answer} onChange={setAnswer} name={id} />
                </fieldset>
            ) : null}
            <CardFooter className="igr:justify-between igr:gap-3">
                <p className="igr:min-w-0 igr:flex-1 igr:basis-56 igr:text-support igr:text-muted-foreground">
                    {address.held_events > 0 ? t('sites.address.held', { count: address.held_events, n: formatNumber(address.held_events, locale), days: address.held_days }) : t('sites.address.nothingHeld')}
                    {address.moves_alone ? ` ${t('sites.address.alone', { host: site.host })}` : ''}
                    {more > 0 ? ` ${t('sites.address.more', { count: more })}` : ''}
                </p>
                {canManage ? (
                    <Button disabled={answer === null} loading={saving} onClick={() => (answer ? run(address, answer) : undefined)}>
                        {t('sites.address.save')}
                    </Button>
                ) : (
                    <p className="igr:text-support igr:font-medium">{t('sites.address.askAdmin')}</p>
                )}
            </CardFooter>
        </Card>
    );
}

/**
 * El sitio pasó solo a su dirección nueva porque ya se sabía que se había mudado: qué pasó, por qué, y cómo devolverlo si era una
 * copia de prueba. Se queda hasta que alguien lo confirma.
 */
export function SiteMovedCard({ workspaceId, site, canManage, locale = 'es-CO' }: { workspaceId: string; site: SiteDetail; canManage: boolean; locale?: string }) {
    const { t } = useTranslation();
    const id = useId();
    const [asking, setAsking] = useState(false);
    const save = useAnswerAddress(workspaceId, site.id);
    const moved = site.moved;
    if (!moved) {
        return null;
    }
    const names = { address: moved.address, from: moved.from };
    const answer = (value: AddressAnswer) =>
        save.mutate(
            { address: moved.id, answer: value },
            {
                onSuccess: () => {
                    setAsking(false);
                    toast.success(t(value === 'copy' ? 'sites.address.moved.returned' : 'sites.address.moved.confirmed', names), value === 'copy' ? t('sites.address.moved.returnedHelp') : undefined);
                },
                onError: (e) => toast.error(t('sites.actions.failed'), isApiError(e) && e.message !== '' ? (Object.values(e.fieldErrors)[0] ?? e.message) : t('errors.generic')),
            },
        );
    return (
        <Card role="region" aria-labelledby={id} className="igr:mb-4 igr:overflow-hidden">
            <CardHeading
                id={id}
                className="igr:grid-cols-1"
                title={t('sites.address.moved.title', names)}
                description={`${t(`sites.address.moved.reason.${moved.reason}`, names)} ${t('sites.address.moved.body', { date: formatDate(moved.at, locale, site.timezone ?? undefined) })}`}
            />
            {canManage ? (
                <CardFooter className="igr:flex-wrap igr:gap-2">
                    <Button loading={save.isPending && !asking} onClick={() => answer('moved')}>
                        {t('sites.address.moved.yes')}
                    </Button>
                    <Button variant="outline" disabled={save.isPending} onClick={() => setAsking(true)}>
                        {t('sites.address.moved.no')}
                    </Button>
                </CardFooter>
            ) : null}
            <Dialog open={asking} onOpenChange={setAsking}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('sites.address.moved.backTitle', names)}</DialogTitle>
                        <DialogDescription>{t('sites.address.moved.backBody', names)}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setAsking(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button loading={save.isPending} onClick={() => answer('copy')}>
                            {t('sites.address.moved.back', names)}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Card>
    );
}

/** Las direcciones de las que ya se sabe qué son, con su respuesta, que se puede cambiar. */
export function SiteAddressList({ workspaceId, site, canManage, locale }: { workspaceId: string; site: SiteDetail; canManage: boolean; locale: string }) {
    const { t } = useTranslation();
    const [changing, setChanging] = useState<SiteAddress | null>(null);
    const known = (site.addresses ?? []).filter((a) => a.status !== 'pending');
    if (known.length === 0) {
        return null;
    }
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading className="igr:grid-cols-1" title={t('sites.address.listTitle')} description={t('sites.address.listHelp')} />
            <ul className={CARD_ROWS}>
                <li className={CARD_ROW}>
                    <Globe className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                    <span className="igr:min-w-0 igr:flex-1">
                        <span className="igr:block igr:truncate igr:text-support igr:font-medium">{site.host}</span>
                        <span className="igr:block igr:text-support igr:text-muted-foreground">{t('sites.address.status.current')}</span>
                    </span>
                </li>
                {known.map((a) => {
                    const since = a.status === 'former' ? a.former_at : a.decided_at;
                    return (
                        <li key={a.id} className={CARD_ROW}>
                            <Globe className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            <span className="igr:min-w-0 igr:flex-1">
                                <span className="igr:block igr:truncate igr:text-support igr:font-medium">{a.address}</span>
                                <span className="igr:block igr:text-support igr:text-muted-foreground">
                                    {t(`sites.address.status.${a.status}`)}
                                    {since ? ` · ${formatDate(since, locale, site.timezone ?? undefined)}` : ''}
                                </span>
                            </span>
                            {canManage ? (
                                <Button size="sm" variant="ghost" aria-label={t('sites.address.changeOf', { address: a.address })} onClick={() => setChanging(a)}>
                                    {t('sites.address.change')}
                                </Button>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            {changing ? <ChangeDialog key={changing.id} workspaceId={workspaceId} site={site} address={changing} onClose={() => setChanging(null)} locale={locale} /> : null}
        </Card>
    );
}

function ChangeDialog({ workspaceId, site, address, onClose, locale }: { workspaceId: string; site: SiteDetail; address: SiteAddress; onClose: () => void; locale: string }) {
    const { t } = useTranslation();
    const id = useId();
    const now = CURRENT_ANSWER[address.status] ?? null;
    const [answer, setAnswer] = useState<AddressAnswer | null>(now);
    const { run, saving } = useSaveAnswer(workspaceId, site, onClose);
    const title = t('sites.address.title', { address: address.address });
    return (
        <Dialog open onOpenChange={(open) => (open ? undefined : onClose())}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>
                        {t('sites.address.changeHelp')}
                        {address.last_seen_at ? ` ${t('sites.address.lastSeen', { date: formatDate(address.last_seen_at, locale, site.timezone ?? undefined) })}` : ''}
                    </DialogDescription>
                </DialogHeader>
                <fieldset className="igr:grid igr:gap-2.5">
                    <legend className="igr:sr-only">{title}</legend>
                    <Answers site={site} address={{ ...address, suggestion: null }} value={answer} onChange={setAnswer} name={id} />
                </fieldset>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button disabled={answer === null || answer === now} loading={saving} onClick={() => (answer ? run(address, answer) : undefined)}>
                        {t('sites.address.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

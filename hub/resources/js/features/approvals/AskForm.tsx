import { type SyntheticEvent, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { RadioRow } from '@/features/campaigns/WizardParts';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { useApprovalActions, useAskOptions } from './api';
import { checkGuest, EMPTY_GUEST, GuestFields } from './GuestFields';
import type { GuestPerson } from './rule';
import type { ApprovalRequest, AskCampaign, AskOptions, AskTo, OnApprove } from './types';
import type { LeftOut } from './useCheckMany';

/** Con más personas que estas en el equipo se elige de una lista: una fila por cada una llenaría la pantalla. */
const ROWS = 5;

/** `left`: las que se eligieron y no se pueden pedir todavía; van con lo que les falta y no frenan a las demás. */
export function AskForm({ campaigns, left = [], changingFrom, onAsked, onCancel }: { campaigns: string[]; left?: LeftOut[]; changingFrom?: string | undefined; onAsked: (request: ApprovalRequest) => void; onCancel: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const options = useAskOptions(workspace.id, campaigns);
    const count = campaigns.length;
    return (
        <>
            <DialogHeader>
                <DialogTitle>{changingFrom ? t('approvals.ask.titleOther') : t('approvals.ask.title', { count: Math.max(count, 1) })}</DialogTitle>
                <DialogDescription>{changingFrom ? t('approvals.ask.linkStops', { who: changingFrom }) : t('approvals.ask.help', { count })}</DialogDescription>
            </DialogHeader>
            {left.length > 0 ? <NotYet className="igr:mb-5" campaigns={left} many open /> : null}
            {count === 0 ? (
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onCancel}>
                        {t('common.close')}
                    </Button>
                </DialogFooter>
            ) : blockedByError(options) ? (
                <ErrorState error={options.error} onRetry={() => void options.refetch()} />
            ) : options.data ? (
                <Fields options={options.data} changingFrom={changingFrom} onAsked={onAsked} onCancel={onCancel} />
            ) : (
                <div className="igr:space-y-3" aria-busy>
                    <Skeleton className="igr:h-5 igr:w-40" />
                    <Skeleton className="igr:h-36 igr:rounded-xl" />
                    <Skeleton className="igr:h-28 igr:rounded-xl" />
                </div>
            )}
        </>
    );
}

type Choice = `user:${string}` | `guest:${number}` | 'team' | 'other';

/** Con quién se empieza: la última persona a la que se le pidió, alguien del equipo o alguien nuevo. Al cambiar de persona, no la misma. */
function firstChoice(o: AskOptions, changingFrom: string | undefined): Choice {
    const other = (name: string) => changingFrom === undefined || !name.startsWith(changingFrom);
    const guest = o.guests.findIndex((g) => other(g.name));
    if (guest >= 0) return `guest:${guest}`;
    const person = o.people.find((p) => other(p.name));
    if (person) return o.people.length > ROWS ? 'team' : `user:${person.id}`;
    return 'other';
}

function Fields({ options: o, changingFrom, onAsked, onCancel }: { options: AskOptions; changingFrom: string | undefined; onAsked: (request: ApprovalRequest) => void; onCancel: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { ask } = useApprovalActions(workspace.id);
    const name = useId();
    const [choice, setChoice] = useState<Choice>(() => firstChoice(o, changingFrom));
    const [member, setMember] = useState(o.people[0]?.id ?? '');
    const [guest, setGuest] = useState<GuestPerson>(EMPTY_GUEST);
    const [onApprove, setOnApprove] = useState<OnApprove>('send');
    const [missing, setMissing] = useState<Record<string, string>>({});
    const stuck = o.campaigns.filter((c) => c.problem !== null);
    const sent = isApiError(ask.error) ? ask.error.fieldErrors : {};
    const errors = { name: missing.name ?? sent['to.name'], contact: missing.contact ?? sent['to.contact'] };
    const elsewhere = ask.error && !sent['to.name'] && !sent['to.contact'] ? errorMessage(ask.error, t) : undefined;
    const many = o.campaigns.length > 1;
    const dated = o.campaigns.every((c) => c.dated);

    const to = (): AskTo | null => {
        if (choice === 'other') return guest;
        if (choice === 'team') return { user: member };
        if (choice.startsWith('user:')) return { user: choice.slice(5) };
        return o.guests[Number(choice.slice(6))] ?? null;
    };
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        const wrong = choice === 'other' ? checkGuest(t, guest) : {};
        setMissing(wrong);
        const person = to();
        if (Object.keys(wrong).length > 0 || person === null) return;
        ask.mutate({ campaigns: o.campaigns.map((c) => c.id), to: person, on_approve: onApprove }, { onSuccess: onAsked });
    };

    return (
        <form onSubmit={submit} noValidate>
            <div className="igr:space-y-5">
                <NotYet campaigns={stuck} many={many} />
                <fieldset>
                    <legend className="igr:mb-2 igr:text-support igr:font-semibold">{t('approvals.ask.who', { count: o.campaigns.length })}</legend>
                    {o.only_these ? <p className="igr:-mt-1 igr:mb-2 igr:text-support igr:text-muted-foreground">{t('approvals.ask.onlyThese')}</p> : null}
                    <div className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:border">
                        {o.guests.map((g, i) => (
                            <RadioRow key={g.contact} name={`${name}-who`} checked={choice === `guest:${i}`} onChange={() => setChoice(`guest:${i}`)} title={g.name} help={g.contact} />
                        ))}
                        {o.people.length > ROWS ? (
                            <RadioRow name={`${name}-who`} checked={choice === 'team'} onChange={() => setChoice('team')} title={t('approvals.ask.team')} help={t('approvals.ask.teamHelp')}>
                                <Select aria-label={t('approvals.ask.teamLabel')} value={member} onChange={(e) => setMember(e.target.value)}>
                                    {o.people.map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.agency ? t('approvals.ask.fromAgencyOption', { name: p.name }) : p.name}
                                        </option>
                                    ))}
                                </Select>
                            </RadioRow>
                        ) : (
                            o.people.map((p) => (
                                <RadioRow key={p.id} name={`${name}-who`} checked={choice === `user:${p.id}`} onChange={() => setChoice(`user:${p.id}`)} title={p.name} help={t(`approvals.ask.${p.agency ? 'fromAgency' : 'fromTeam'}`)} />
                            ))
                        )}
                        {o.only_these ? null : (
                            <RadioRow name={`${name}-who`} checked={choice === 'other'} onChange={() => setChoice('other')} title={t('approvals.ask.other')} help={t('approvals.ask.otherHelp')}>
                                <GuestFields value={guest} errors={errors} canEmail={o.can_email} onChange={setGuest} />
                            </RadioRow>
                        )}
                    </div>
                </fieldset>
                <fieldset>
                    <legend className="igr:mb-2 igr:text-support igr:font-semibold">{t('approvals.ask.then', { count: o.campaigns.length })}</legend>
                    <div className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:border">
                        <RadioRow name={`${name}-then`} checked={onApprove === 'send'} onChange={() => setOnApprove('send')} title={t(`approvals.ask.${dated ? 'sendDated' : 'sendNow'}`, { count: o.campaigns.length })} help={t(`approvals.ask.${dated ? 'sendDatedHelp' : 'sendNowHelp'}`, { count: o.campaigns.length })} />
                        <RadioRow name={`${name}-then`} checked={onApprove === 'notify'} onChange={() => setOnApprove('notify')} title={t('approvals.ask.notify', { count: o.campaigns.length })} help={t('approvals.ask.notifyHelp', { count: o.campaigns.length })} />
                    </div>
                </fieldset>
                <Warnings campaigns={o.campaigns} many={many} />
                <FieldError message={elsewhere} />
            </div>
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onCancel}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={ask.isPending} disabled={stuck.length > 0}>
                    {t('approvals.ask.submit')}
                </Button>
            </DialogFooter>
        </form>
    );
}

/** Lo que le falta a una campaña para poder pedirla, con sus palabras. `open`: con un enlace para ir a arreglarla. */
function NotYet({ campaigns, many, open = false, className }: { campaigns: Pick<AskCampaign, 'id' | 'name' | 'problem'>[]; many: boolean; open?: boolean; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (campaigns.length === 0) return null;
    return (
        <Callout tone="warning" className={className} title={t('approvals.ask.notYet', { count: campaigns.length })}>
            {campaigns.map((c) => (
                <span key={c.id} className="igr:block">
                    {!many ? null : open ? (
                        <Link to={`/w/${workspace.id}/campanas/${c.id}/editar?paso=review`} className="igr:rounded-sm igr:font-medium igr:text-foreground igr:underline igr:underline-offset-2 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none">
                            {c.name}
                        </Link>
                    ) : (
                        <span className="igr:font-medium igr:text-foreground">{c.name}</span>
                    )}
                    {many ? ': ' : null}
                    <span>{c.problem}</span>
                </span>
            ))}
        </Callout>
    );
}

/** Lo que conviene saber antes de pedirla: sin recordatorio, o Meta todavía no aprueba el mensaje. */
function Warnings({ campaigns, many }: { campaigns: AskCampaign[]; many: boolean }) {
    const { t } = useTranslation();
    const soon = campaigns.filter((c) => c.problem === null && c.dated && !c.reminder);
    const meta = campaigns.some((c) => c.waits_meta);
    if (soon.length === 0 && !meta) return null;
    return (
        <Callout tone="info">
            {soon.length > 0 ? <span className="igr:block">{many ? t('approvals.ask.soonNamed', { names: soon.map((c) => `«${c.name}»`).join(', ') }) : t('approvals.ask.soon')}</span> : null}
            {meta ? <span className="igr:block">{t('approvals.ask.waitsMeta')}</span> : null}
        </Callout>
    );
}

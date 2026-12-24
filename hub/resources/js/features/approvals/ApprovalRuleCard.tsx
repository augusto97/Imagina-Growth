import { useIsFetching } from '@tanstack/react-query';
import { Stamp } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useLocation } from 'react-router';
import { SaveBar } from '@/components/SaveBar';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useApprovalActions, useApprovalRule } from './api';
import { checkGuest, EMPTY_GUEST, GuestFields } from './GuestFields';
import type { ApprovalRule, GuestPerson } from './types';

/** A donde llevan los enlaces «quién aprueba». */
const ANCHOR = 'aprobacion';
/** Con más personas que estas en el equipo, las demás salen al pedirlo. */
const FEW = 6;

/** «Toda campaña necesita aprobación», y de quién (0.94.0). Apagada de fábrica; la cambia quien administra el negocio. */
export function ApprovalRuleCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const rule = useApprovalRule(workspace.id);
    const { hash } = useLocation();
    const box = useRef<HTMLDivElement>(null);
    const arrived = useRef(false);
    const loading = useIsFetching({ predicate: (q) => q.state.status === 'pending' }) > 0 || rule.data === undefined;
    // `Arrival` baja a esta tarjeta apenas aparece, y las de arriba la empujan al cargar: cuando ya están todas, se baja otra vez.
    useEffect(() => {
        if (loading || arrived.current || hash !== `#${ANCHOR}`) return;
        arrived.current = true;
        // jsdom no trae `scrollIntoView`.
        (box.current as Partial<HTMLElement> | null)?.scrollIntoView?.({ block: 'start' });
    }, [loading, hash]);
    return (
        <div ref={box} id={ANCHOR} className="igr:scroll-mt-4">
            <StaleLine query={rule} />
            {blockedByError(rule) ? (
                <ErrorState error={rule.error} onRetry={() => void rule.refetch()} />
            ) : rule.data ? (
                // Al guardar llega la regla nueva y se empieza de cero desde ella.
                <Rule key={JSON.stringify(rule.data)} rule={rule.data} />
            ) : (
                <Skeleton className="igr:h-36 igr:rounded-xl" />
            )}
        </div>
    );
}

function Rule({ rule: r }: { rule: ApprovalRule }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { saveRule } = useApprovalActions(workspace.id);
    const chosen = r.people.filter((p) => p.approves && !p.always).map((p) => p.id);
    const [required, setRequired] = useState(r.required);
    const [users, setUsers] = useState<string[]>(chosen);
    const [guest, setGuest] = useState<GuestPerson | null>(r.guest);
    const [missing, setMissing] = useState<Record<string, string>>({});
    const dirty = required !== r.required || [...users].sort().join() !== [...chosen].sort().join() || JSON.stringify(guest) !== JSON.stringify(r.guest);
    const sent = isApiError(saveRule.error) ? saveRule.error.fieldErrors : {};
    // El contacto lo revisa el servidor igual que al pedir una aprobación.
    const errors = { name: missing.name ?? sent['guest.name'] ?? sent['to.name'], contact: missing.contact ?? sent['guest.contact'] ?? sent['to.contact'] };
    const elsewhere = saveRule.error && !errors.name && !errors.contact ? errorMessage(saveRule.error, t) : undefined;

    const submit = () => {
        const wrong = guest === null ? {} : checkGuest(t, guest);
        setMissing(wrong);
        if (Object.keys(wrong).length > 0) return;
        saveRule.mutate({ required, users, guest }, { onSuccess: () => toast.success(t(`approvals.rule.${required === r.required ? 'saved' : required ? 'savedOn' : 'savedOff'}`)) });
    };
    const discard = () => {
        setRequired(r.required);
        setUsers(chosen);
        setGuest(r.guest);
        setMissing({});
        saveRule.reset();
    };
    useUnsaved(dirty, submit, { within: ['seccion'] });

    return (
        <div>
            <Card>
                <CardHeader>
                    <CardTitle className="igr:flex igr:items-center igr:gap-2">
                        <Stamp className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                        {t('approvals.rule.title')}
                    </CardTitle>
                    <CardDescription>{t('approvals.rule.help')}</CardDescription>
                </CardHeader>
                <CardContent className="igr:divide-y igr:*:py-4 igr:*:first:pt-0 igr:*:last:pb-0">
                    {r.can_manage ? (
                        <>
                            <Switch checked={required} onCheckedChange={setRequired} label={t('approvals.rule.required')} description={t('approvals.rule.requiredHelp')} />
                            {required ? <Approvers rule={r} users={users} guest={guest} errors={errors} onUsers={setUsers} onGuest={setGuest} /> : null}
                        </>
                    ) : (
                        <div className="igr:space-y-1 igr:text-support">
                            <p className="igr:font-medium">{r.required ? t('approvals.rule.on', { names: names(t('approvals.rule.or'), r.approvers) }) : t('approvals.rule.off')}</p>
                            <p className="igr:text-muted-foreground">{t('approvals.rule.readOnly')}</p>
                        </div>
                    )}
                </CardContent>
            </Card>
            <FieldError className="igr:mt-2" message={elsewhere} />
            <SaveBar dirty={dirty} saving={saveRule.isPending} onSave={submit} onDiscard={discard} />
        </div>
    );
}

/** «Camila, Pedro o Laura». */
function names(or: string, all: readonly string[]): string {
    return all.length < 2 ? (all[0] ?? '') : `${all.slice(0, -1).join(', ')} ${or} ${all[all.length - 1] ?? ''}`;
}

/** Los dueños aprueban siempre; además, quien se elija del equipo y una persona sin cuenta. */
function Approvers({ rule: r, users, guest, errors, onUsers, onGuest }: { rule: ApprovalRule; users: string[]; guest: GuestPerson | null; errors: { name?: string | undefined; contact?: string | undefined }; onUsers: (ids: string[]) => void; onGuest: (guest: GuestPerson | null) => void }) {
    const { t } = useTranslation();
    const base = useId();
    const box = useRef<HTMLDivElement>(null);
    const justOn = !r.required;
    // Recién prendida, a quién le toca aprobar queda a la vista: la tarjeta es la última y la barra de guardar la tapaba.
    useEffect(() => {
        if (justOn) (box.current as Partial<HTMLElement> | null)?.scrollIntoView?.({ block: 'nearest' });
    }, [justOn]);
    const [all, setAll] = useState(r.people.length <= FEW + 1);
    const first = r.people.filter((p) => p.always || p.approves);
    const shown = all ? r.people : [...first, ...r.people.filter((p) => !first.includes(p)).slice(0, Math.max(0, FEW - first.length))];
    return (
        // El título de un `fieldset` no respeta su relleno: por eso va adentro.
        <div ref={box} className="igr:scroll-mb-24">
            <fieldset>
                <legend className="igr:text-support igr:font-medium">{t('approvals.rule.who')}</legend>
                <ul className="igr:mt-1 igr:divide-y">
                    {shown.map((p) => (
                        <li key={p.id} className="igr:flex igr:items-start igr:gap-3">
                            <Checkbox id={`${base}-${p.id}`} className="igr:mt-3" checked={p.always || users.includes(p.id)} disabled={p.always} onChange={(e) => onUsers(e.target.checked ? [...users, p.id] : users.filter((id) => id !== p.id))} />
                            <label htmlFor={`${base}-${p.id}`} className="igr:min-w-0 igr:flex-1 igr:py-2.5 igr:text-support">
                                <span className="igr:break-words">{p.name}</span>
                                {p.always || p.agency ? <span className="igr:text-muted-foreground"> · {t(`approvals.rule.${p.always ? 'always' : 'agency'}`)}</span> : null}
                            </label>
                        </li>
                    ))}
                    <li>
                        <div className="igr:flex igr:items-start igr:gap-3">
                            <Checkbox id={`${base}-guest`} className="igr:mt-3" checked={guest !== null} onChange={(e) => onGuest(e.target.checked ? (r.guest ?? EMPTY_GUEST) : null)} />
                            <label htmlFor={`${base}-guest`} className="igr:min-w-0 igr:flex-1 igr:py-2.5 igr:text-support">
                                {t('approvals.rule.guest')}
                                <span className="igr:block igr:text-muted-foreground">{t('approvals.rule.guestHelp')}</span>
                            </label>
                        </div>
                        {guest !== null ? (
                            <div className="igr:max-w-md igr:pb-3 igr:pl-7">
                                <GuestFields value={guest} errors={errors} onChange={onGuest} />
                            </div>
                        ) : null}
                    </li>
                </ul>
                {all ? null : (
                    <Button type="button" size="sm" variant="ghost" className="igr:-ml-2.5" onClick={() => setAll(true)}>
                        {t('approvals.rule.showAll', { count: r.people.length })}
                    </Button>
                )}
            </fieldset>
        </div>
    );
}

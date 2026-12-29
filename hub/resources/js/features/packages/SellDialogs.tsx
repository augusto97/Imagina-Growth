import { Link2, Send } from 'lucide-react';
import { useId, useState, type SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { hasNoChat } from '@/features/agenda/balanceApi';
import { localDate } from '@/features/agenda/model';
import { BALANCE_METHODS, type BalanceMethod } from '@/features/agenda/types';
import { ContactPicker, type ContactHit } from '@/features/contacts/ContactPicker';
import { errorMessage } from '@/features/contacts/errors';
import { unsentLink } from '@/features/payments/payments';
import { ShareLink } from '@/features/payments/ShareLink';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDateTime, formatMoney } from '@/lib/format';
import { moneyText, parseMoney } from '@/lib/money';
import { blockedByError } from '@/lib/staleQuery';
import { plusTax } from '@/lib/plusTax';
import { toast } from '@/stores/toast';
import { usePackages, useSellPackage } from './api';
import { PackageIssueNote } from './PackageIssueNote';
import type { PackagePurchase, SessionPackage } from './types';

export interface SellTarget {
    /** La persona, si ya se sabe (desde su perfil, el lead o el chat). */
    contact: ContactHit | null;
    /** El paquete elegido en la lista (`pkg_…`). */
    packageId: string | null;
    /** Desde «Acciones» de un chat (`cnv_…`): sale por ese chat y solo se eligen los que se venden por el chat. */
    chat?: string;
}

interface Props extends SellTarget {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onSold?: (purchase: PackagePurchase) => void;
}

/** «Vender un paquete» o «Registrar una compra» (0.83.0, docs/diseno/paquetes-sesiones.md §3). Cerrado no pide nada. */
export function SellDialogs({ mode, ...props }: Props & { mode: 'sell' | 'register' }) {
    if (!props.open) return null;
    return mode === 'sell' ? <SellDialog {...props} /> : <RegisterDialog {...props} />;
}

function PersonField({ id, value, onChange, fixed }: { id: string; value: ContactHit | null; onChange: (next: ContactHit | null) => void; fixed: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (fixed) return null;
    return (
        <div>
            <Label htmlFor={id}>{t('packages.sellDialog.person')}</Label>
            <ContactPicker id={id} value={value} onChange={onChange} canAdd={workspace.abilities.includes('editContacts') || workspace.abilities.includes('useLeads')} />
        </div>
    );
}

function PackageField({ id, options, value, onChange }: { id: string; options: SessionPackage[]; value: string; onChange: (next: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const picked = options.find((p) => p.id === value);
    return (
        <div className="igr:space-y-1.5">
            <Label htmlFor={id}>{t('packages.sellDialog.package')}</Label>
            <Select id={id} value={value} onChange={(e) => onChange(e.target.value)}>
                {options.map((p) => (
                    <option key={p.id} value={p.id}>
                        {p.state === 'on_sale' ? p.name : `${p.name} (${t(`packages.list.${p.state}`)})`}
                    </option>
                ))}
            </Select>
            {picked ? (
                <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                    {[t('packages.sessions', { count: picked.sessions }), plusTax(formatMoney(picked.price, picked.currency, workspace.locale), picked.plus_tax, picked.price), t('packages.perSession', { amount: formatMoney(picked.per_session, picked.currency, workspace.locale) })].join(' · ')}
                </p>
            ) : null}
        </div>
    );
}

/** Sin paquetes para vender: qué hacer, según quien mira. */
function NoPackages({ onClose }: { onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageServices');
    return (
        <Callout
            tone="info"
            title={t('packages.sellDialog.none')}
            action={
                canManage ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/agenda?pestana=paquetes`} onClick={onClose}>
                            {t('packages.sellDialog.goPackages')}
                        </Link>
                    </Button>
                ) : undefined
            }
        >
            {t(canManage ? 'packages.sellDialog.noneManage' : 'packages.list.emptyViewer')}
        </Callout>
    );
}

function Loading() {
    return (
        <div className="igr:space-y-3" aria-busy>
            <Skeleton className="igr:h-9" />
            <Skeleton className="igr:h-9" />
        </div>
    );
}

/** El enlace para pagar el paquete: por el chat o para copiarlo. Si no salió, dice por qué y deja el enlace a la mano. */
function SellDialog({ contact: initial, packageId, chat, onOpenChange, onSold }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const list = usePackages(workspace.id);
    const actions = useSellPackage(workspace.id);
    const [contact, setContact] = useState(initial);
    const [chosen, setChosen] = useState(packageId ?? '');
    const options = (list.data?.data ?? []).filter((p) => p.state === 'on_sale' && (chat === undefined || p.on_chat));
    const picked = options.find((p) => p.id === chosen) ?? options[0];
    const error = actions.send.error ?? actions.link.error;
    const link = actions.link.data?.link ?? unsentLink(error);
    const noChat = hasNoChat(actions.send.error);
    const close = () => onOpenChange(false);
    const restart = () => {
        actions.link.reset();
        actions.send.reset();
    };
    const ready = contact !== null && picked !== undefined && picked.issue === null;

    return (
        <Dialog open onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('packages.sellDialog.title')}</DialogTitle>
                    <DialogDescription>{t('packages.sellDialog.help')}</DialogDescription>
                </DialogHeader>
                {list.isPending ? <Loading /> : null}
                {blockedByError(list) ? <ErrorState error={list.error} onRetry={() => void list.refetch()} /> : null}
                {list.data && options.length === 0 ? <NoPackages onClose={close} /> : null}
                {picked ? (
                    <div className="igr:space-y-4">
                        <PersonField
                            id={`${id}-person`}
                            fixed={initial !== null}
                            value={contact}
                            onChange={(c) => {
                                setContact(c);
                                restart();
                            }}
                        />
                        <PackageField
                            id={`${id}-package`}
                            options={options}
                            value={picked.id}
                            onChange={(v) => {
                                setChosen(v);
                                restart();
                            }}
                        />
                        {picked.issue !== null ? <PackageIssueNote issue={picked.issue} onLeave={close} /> : null}
                        <div className="igr:space-y-4" aria-live="polite">
                            {error !== null ? <Callout tone="warning">{errorMessage(error, t)}</Callout> : null}
                            {link?.url ? (
                                <CopyField
                                    label={t('packages.sellDialog.link')}
                                    value={link.url}
                                    hint={link.expires_at !== null ? t('packages.sellDialog.until', { when: formatDateTime(link.expires_at, workspace.locale, workspace.timezone) }) : undefined}
                                />
                            ) : null}
                        </div>
                    </div>
                ) : null}
                <DialogFooter>
                    {picked === undefined ? (
                        <Button variant="outline" onClick={close}>
                            {t('common.close')}
                        </Button>
                    ) : (
                        <>
                            {/* Sin un chat, «Cerrar» queda de último recurso: lo que sigue es compartirlo. */}
                            {noChat ? (
                                <Button variant="ghost" onClick={close}>
                                    {t('packages.sellDialog.close')}
                                </Button>
                            ) : null}
                            {link?.url ? (
                                <ShareLink link={{ concept: picked.name, amount: link.amount, currency: link.currency }} url={link.url} variant={noChat ? 'default' : 'outline'} />
                            ) : (
                                <Button
                                    variant="outline"
                                    loading={actions.link.isPending}
                                    disabled={ready && !actions.send.isPending ? undefined : true}
                                    onClick={() => ready && actions.link.mutate({ id: picked.id, contact: contact.id }, { onSuccess: ({ data }) => onSold?.(data) })}
                                >
                                    <Link2 aria-hidden />
                                    {t('packages.sellDialog.create')}
                                </Button>
                            )}
                            {noChat ? null : (
                                <Button
                                    loading={actions.send.isPending}
                                    disabled={ready && !actions.link.isPending ? undefined : true}
                                    onClick={() =>
                                        ready &&
                                        actions.send.mutate(
                                            { id: picked.id, contact: contact.id, ...(chat === undefined ? {} : { conversation: chat }) },
                                            {
                                                onSuccess: ({ data }) => {
                                                    toast.success(t('packages.sellDialog.sent'));
                                                    onSold?.(data);
                                                    close();
                                                },
                                            },
                                        )
                                    }
                                >
                                    <Send aria-hidden />
                                    {t('packages.sellDialog.send')}
                                </Button>
                            )}
                        </>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function Problem({ id, text }: { id: string; text: string | undefined }) {
    if (text === undefined) return null;
    return (
        <p id={id} role="alert" className="igr:text-caption igr:text-destructive">
            {text}
        </p>
    );
}

/** Lo que respondió el servidor sobre un campo sale junto a él; lo demás, arriba. */
const FIELDS = ['amount', 'paid_on', 'already_used', 'expires_on'] as const;
type FieldName = (typeof FIELDS)[number];

/**
 * «Registrar una compra»: lo que ya se pagó en el negocio, hoy o antes de usar la plataforma. «No contar esta venta» es de quien
 * administra la agenda y viene marcado si la fecha es anterior a hoy.
 */
function RegisterDialog({ contact: initial, packageId, onOpenChange, onSold }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const canManage = useCan('manageServices');
    const list = usePackages(workspace.id);
    const { register } = useSellPackage(workspace.id);
    const [today] = useState(() => localDate(new Date().toISOString(), workspace.timezone));
    const [contact, setContact] = useState(initial);
    const [chosen, setChosen] = useState(packageId ?? '');
    const [amount, setAmount] = useState<string | null>(null);
    const [method, setMethod] = useState<BalanceMethod>('cash');
    const [paidOn, setPaidOn] = useState(today);
    const [used, setUsed] = useState('');
    const [notCount, setNotCount] = useState<boolean | null>(null);
    const [expiresOn, setExpiresOn] = useState('');
    const [note, setNote] = useState('');
    const [empty, setEmpty] = useState(false);
    // Los que se venden primero; también los que ya no: pudieron comprarlo antes.
    const all = list.data?.data ?? [];
    const options = [...all.filter((p) => p.state === 'on_sale'), ...all.filter((p) => p.state === 'paused'), ...all.filter((p) => p.state === 'archived')];
    const picked = options.find((p) => p.id === chosen) ?? options[0];
    const price = amount ?? moneyText(picked?.price);
    const skips = notCount ?? (paidOn !== '' && paidOn < today);
    const errors = isApiError(register.error) ? register.error.fieldErrors : {};
    const problem = (f: FieldName) => (f === 'amount' && empty ? t('packages.registerDialog.amountNeeded') : errors[f]);
    const general = register.isError && !FIELDS.some((f) => errors[f] !== undefined) ? errorMessage(register.error, t) : null;
    const close = () => onOpenChange(false);
    const touched = () => {
        setEmpty(false);
        register.reset();
    };

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        const value = parseMoney(price);
        setEmpty(value === null);
        if (value === null || contact === null || picked === undefined) return;
        register.mutate(
            {
                id: picked.id,
                contact: contact.id,
                amount: String(value),
                method,
                paid_on: paidOn === '' ? today : paidOn,
                already_used: used === '' ? 0 : Math.max(0, Math.round(Number(used)) || 0),
                ...(canManage ? { counts: !skips } : {}),
                expires_on: expiresOn === '' ? null : expiresOn,
                note: note.trim() || null,
            },
            {
                onSuccess: ({ data }) => {
                    toast.success(t('packages.registerDialog.done'));
                    onSold?.(data);
                    close();
                },
            },
        );
    };
    const describe = (f: FieldName) => ({ 'aria-invalid': problem(f) !== undefined, 'aria-describedby': problem(f) !== undefined ? `${id}-${f}-problem` : undefined });

    return (
        <Dialog open onOpenChange={onOpenChange}>
            <DialogContent className="igr:top-[5dvh] igr:max-h-[90dvh] igr:max-w-lg igr:overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t('packages.registerDialog.title')}</DialogTitle>
                    <DialogDescription>{t('packages.registerDialog.help')}</DialogDescription>
                </DialogHeader>
                {list.isPending ? <Loading /> : null}
                {blockedByError(list) ? <ErrorState error={list.error} onRetry={() => void list.refetch()} /> : null}
                {list.data && picked === undefined ? <NoPackages onClose={close} /> : null}
                {picked ? (
                    <form className="igr:space-y-4" onSubmit={submit}>
                        {general !== null ? <Callout tone="danger">{general}</Callout> : null}
                        <PersonField
                            id={`${id}-person`}
                            fixed={initial !== null}
                            value={contact}
                            onChange={(c) => {
                                setContact(c);
                                touched();
                            }}
                        />
                        <PackageField
                            id={`${id}-package`}
                            options={options}
                            value={picked.id}
                            onChange={(v) => {
                                setChosen(v);
                                setAmount(null);
                                touched();
                            }}
                        />
                        <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                            <div className="igr:space-y-1.5">
                                <Label htmlFor={`${id}-amount`}>{t('packages.registerDialog.amount', { currency: picked.currency })}</Label>
                                <MoneyInput
                                    key={picked.id}
                                    id={`${id}-amount`}
                                    currency={picked.currency}
                                    locale={workspace.locale}
                                    value={price}
                                    {...describe('amount')}
                                    onValueChange={(v) => {
                                        setAmount(v);
                                        touched();
                                    }}
                                />
                                <Problem id={`${id}-amount-problem`} text={problem('amount')} />
                            </div>
                            <div className="igr:space-y-1.5">
                                <Label htmlFor={`${id}-date`}>{t('packages.registerDialog.date')}</Label>
                                <Input
                                    id={`${id}-date`}
                                    type="date"
                                    max={today}
                                    value={paidOn}
                                    {...describe('paid_on')}
                                    onChange={(e) => {
                                        setPaidOn(e.target.value);
                                        touched();
                                    }}
                                />
                                <Problem id={`${id}-paid_on-problem`} text={problem('paid_on')} />
                            </div>
                        </div>
                        <div>
                            <p className="igr:mb-1.5 igr:text-support igr:font-medium">{t('packages.registerDialog.method')}</p>
                            <SegmentedControl
                                label={t('packages.registerDialog.method')}
                                value={method}
                                onChange={setMethod}
                                options={BALANCE_METHODS.map((m) => ({ value: m, label: t(`agenda.pay.balance.methods.${m}`) }))}
                                className="igr:max-sm:grid igr:max-sm:w-full igr:max-sm:grid-cols-2"
                            />
                        </div>
                        <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                            <div className="igr:space-y-1.5">
                                <Label htmlFor={`${id}-used`}>{t('packages.registerDialog.used')}</Label>
                                <Input
                                    id={`${id}-used`}
                                    type="number"
                                    inputMode="numeric"
                                    min={0}
                                    max={picked.sessions - 1}
                                    placeholder="0"
                                    value={used}
                                    {...describe('already_used')}
                                    onChange={(e) => {
                                        setUsed(e.target.value);
                                        touched();
                                    }}
                                />
                                <Problem id={`${id}-already_used-problem`} text={problem('already_used')} />
                                <p className="igr:text-caption igr:text-muted-foreground">{t('packages.registerDialog.usedHelp')}</p>
                            </div>
                            <div className="igr:space-y-1.5">
                                <Label htmlFor={`${id}-expires`}>{t('packages.registerDialog.expires')}</Label>
                                <Input
                                    id={`${id}-expires`}
                                    type="date"
                                    min={today}
                                    value={expiresOn}
                                    {...describe('expires_on')}
                                    onChange={(e) => {
                                        setExpiresOn(e.target.value);
                                        touched();
                                    }}
                                />
                                <Problem id={`${id}-expires_on-problem`} text={problem('expires_on')} />
                                <p className="igr:text-caption igr:text-muted-foreground">
                                    {picked.valid_days === null ? t('packages.registerDialog.expiresNever') : t('packages.registerDialog.expiresDays', { days: picked.valid_days })}
                                </p>
                            </div>
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor={`${id}-note`}>{t('packages.registerDialog.note')}</Label>
                            <Input id={`${id}-note`} value={note} maxLength={255} placeholder={t('packages.registerDialog.notePlaceholder')} onChange={(e) => setNote(e.target.value)} />
                        </div>
                        {canManage ? <Switch checked={skips} onCheckedChange={setNotCount} label={t('packages.registerDialog.notCount')} description={t(notCount === null && skips ? 'packages.registerDialog.notCountAuto' : 'packages.registerDialog.notCountHelp')} /> : null}
                        <DialogFooter>
                            <Button type="button" variant="ghost" onClick={close}>
                                {t('common.cancel')}
                            </Button>
                            <Button type="submit" loading={register.isPending} disabled={contact === null || register.isPending}>
                                {t('packages.registerDialog.submit')}
                            </Button>
                        </DialogFooter>
                    </form>
                ) : null}
            </DialogContent>
        </Dialog>
    );
}

import { Bot, Package, TriangleAlert } from 'lucide-react';
import { useState, type SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { COUNTRY_DEFAULTS, countryDefaults } from '@/features/platform/api';
import { InviteLink } from '@/features/platform/ClientsAdmin';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { type KitApplied, type NewAgencyClient, useAgencyKits, useCreateAgencyClient } from './api';
import { kitsForAccount } from './kits';

const CURRENCIES = ['COP', 'MXN', 'USD', 'PEN', 'CLP', 'ARS', 'EUR', 'VES'];

/**
 * La agencia da de alta un cliente: su espacio de trabajo, opcional la invitación a su dueño y, desde la 0.31.0 (A3),
 * un kit de la misma agencia (el agente y las estrategias, todo en borrador).
 */
export function NewClientDialog({ ws, accounts, onClose }: { ws: string; accounts: { id: string; name: string; can_manage: boolean }[]; onClose: () => void }) {
    const { t } = useTranslation();
    const create = useCreateAgencyClient(ws);
    const kits = useAgencyKits(ws);
    const [done, setDone] = useState<{ inviteUrl: string | null; kit: KitApplied | null } | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [form, setForm] = useState<NewAgencyClient>({
        account_id: accounts[0]?.id ?? '',
        name: '',
        country: 'CO',
        currency: 'COP',
        timezone: 'America/Bogota',
        invite_email: '',
        invite_role: 'owner',
        kit_id: '',
    });
    const accountKits = kitsForAccount(kits.data?.kits ?? [], form.account_id);

    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        const body: NewAgencyClient = { ...form };
        if (!body.invite_email) {
            delete body.invite_email;
            delete body.invite_role;
        }
        if (!body.kit_id) {
            delete body.kit_id;
        }
        create.mutate(body, {
            onSuccess: (r) => {
                toast.success(
                    form.invite_email
                        ? t('agency.newClient.createdInvited', {
                              name: r.name,
                              email: form.invite_email,
                          })
                        : t('agency.newClient.created', { name: r.name }),
                );
                if (r.invite_url || r.kit) setDone({ inviteUrl: r.invite_url, kit: r.kit });
                else onClose();
            },
            onError: (err) => {
                if (isApiError(err) && Object.keys(err.fieldErrors).length > 0) setErrors(err.fieldErrors);
                else toast.error(t('errors.title'), isApiError(err) ? err.message : undefined);
            },
        });
    };

    if (done) {
        return (
            <Dialog open onOpenChange={(open) => !open && onClose()}>
                <DialogContent className="igr:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>{t('agency.newClient.doneTitle')}</DialogTitle>
                        <DialogDescription>{done.inviteUrl ? t('agency.newClient.doneHelp') : t('agency.newClient.kitDoneHelp')}</DialogDescription>
                    </DialogHeader>
                    {done.inviteUrl ? <InviteLink url={done.inviteUrl} /> : null}
                    {done.kit ? <KitSummary kit={done.kit} /> : null}
                    <DialogFooter>
                        <Button onClick={onClose}>{t('agency.newClient.done')}</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        );
    }

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <form onSubmit={submit}>
                    <DialogHeader>
                        <DialogTitle>{t('agency.newClient.title')}</DialogTitle>
                        <DialogDescription>{t('agency.newClient.help')}</DialogDescription>
                    </DialogHeader>
                    <div className="igr:grid igr:gap-4 igr:py-4 igr:sm:grid-cols-2">
                        <div className="igr:space-y-1.5 igr:sm:col-span-2">
                            <Label htmlFor="agency-client-name">{t('agency.newClient.name')}</Label>
                            <Input
                                id="agency-client-name"
                                required
                                value={form.name}
                                onChange={(e) => setForm({ ...form, name: e.target.value })}
                                placeholder={t('agency.newClient.namePlaceholder')}
                            />
                            {errors.name && <p className="igr:text-xs igr:text-destructive">{errors.name}</p>}
                        </div>
                        {accounts.length > 1 && (
                            <div className="igr:space-y-1.5 igr:sm:col-span-2">
                                <Label htmlFor="agency-client-account">{t('agency.newClient.account')}</Label>
                                <Select
                                    id="agency-client-account"
                                    value={form.account_id}
                                    onChange={(e) =>
                                        setForm({
                                            ...form,
                                            account_id: e.target.value,
                                            // Un kit es de una agencia: al cambiarla, se elige otra vez.
                                            kit_id: '',
                                        })
                                    }
                                >
                                    {accounts.map((a) => (
                                        <option key={a.id} value={a.id}>
                                            {a.name}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                        )}
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="agency-client-country">{t('platform.clients.country')}</Label>
                            <Select
                                id="agency-client-country"
                                value={form.country}
                                onChange={(e) =>
                                    setForm({
                                        ...form,
                                        country: e.target.value,
                                        ...countryDefaults(e.target.value),
                                    })
                                }
                            >
                                {Object.keys(COUNTRY_DEFAULTS).map((c) => (
                                    <option key={c} value={c}>
                                        {t(`platform.clients.countries.${c}`)}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="agency-client-currency">{t('platform.clients.currency')}</Label>
                            <Select
                                id="agency-client-currency"
                                value={form.currency}
                                onChange={(e) =>
                                    setForm({
                                        ...form,
                                        currency: e.target.value,
                                    })
                                }
                            >
                                {CURRENCIES.map((c) => (
                                    <option key={c} value={c}>
                                        {c}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        {accountKits.length > 0 ? (
                            <div className="igr:space-y-1.5 igr:sm:col-span-2">
                                <Label htmlFor="agency-client-kit">{t('agency.newClient.kit')}</Label>
                                <Select id="agency-client-kit" value={form.kit_id ?? ''} onChange={(e) => setForm({ ...form, kit_id: e.target.value })}>
                                    <option value="">{t('agency.newClient.noKit')}</option>
                                    {accountKits.map((k) => (
                                        <option key={k.id} value={k.id}>
                                            {t('agency.newClient.kitOption', { name: k.name, business: t(`agency.kits.business.${k.business}`) })}
                                        </option>
                                    ))}
                                </Select>
                                <p className="igr:text-xs igr:text-muted-foreground">{t('agency.newClient.kitHelp')}</p>
                                {errors.kit_id && <p className="igr:text-xs igr:text-destructive">{errors.kit_id}</p>}
                            </div>
                        ) : null}
                        <div className="igr:space-y-1.5 igr:sm:col-span-2">
                            <Label htmlFor="agency-client-email">{t('agency.newClient.inviteEmail')}</Label>
                            <Input
                                id="agency-client-email"
                                type="email"
                                value={form.invite_email ?? ''}
                                onChange={(e) =>
                                    setForm({
                                        ...form,
                                        invite_email: e.target.value,
                                    })
                                }
                            />
                            <p className="igr:text-xs igr:text-muted-foreground">{t('agency.newClient.inviteHelp')}</p>
                            {errors.invite_email && <p className="igr:text-xs igr:text-destructive">{errors.invite_email}</p>}
                        </div>
                        {form.invite_email ? (
                            <div className="igr:space-y-1.5 igr:sm:col-span-2">
                                <Label htmlFor="agency-client-role">{t('platform.clients.role')}</Label>
                                <Select
                                    id="agency-client-role"
                                    value={form.invite_role}
                                    onChange={(e) =>
                                        setForm({
                                            ...form,
                                            invite_role: e.target.value as 'owner' | 'admin',
                                        })
                                    }
                                >
                                    <option value="owner">{t('platform.clients.roles.owner')}</option>
                                    <option value="admin">{t('platform.clients.roles.admin')}</option>
                                </Select>
                            </div>
                        ) : null}
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={create.isPending}>
                            {t('agency.newClient.create')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Lo que llegó al cliente nuevo con el kit: todo en borrador, con lo que hay que revisar. */
function KitSummary({ kit }: { kit: KitApplied }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-2 igr:rounded-md igr:border igr:p-3 igr:text-[13px]">
            <div className="igr:font-medium">{t('agency.newClient.kitDoneTitle', { name: kit.name })}</div>
            <ul className="igr:space-y-1">
                {kit.items.map((item) => (
                    <li key={`${item.kind}:${item.name}`} className="igr:flex igr:items-center igr:gap-2">
                        {item.kind === 'agent' ? (
                            <Bot className="igr:size-4 igr:text-primary" aria-hidden />
                        ) : (
                            <Package className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                        )}
                        {item.kind === 'agent' ? t('agency.newClient.kitAgent') : t('agency.newClient.kitStrategy', { name: item.name })}
                    </li>
                ))}
            </ul>
            {kit.warnings.length > 0 ? (
                <details className="igr:text-xs">
                    <summary className="igr:inline-flex igr:cursor-pointer igr:items-center igr:gap-1 igr:text-warning">
                        <TriangleAlert className="igr:size-3" aria-hidden />
                        {t('agency.newClient.kitWarnings')}
                    </summary>
                    <ul className="igr:mt-1 igr:list-disc igr:space-y-0.5 igr:pl-4 igr:text-muted-foreground">
                        {kit.warnings.map((w) => (
                            <li key={w}>{w}</li>
                        ))}
                    </ul>
                </details>
            ) : null}
        </div>
    );
}

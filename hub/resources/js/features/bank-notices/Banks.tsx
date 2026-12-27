import { Pencil, Trash2 } from 'lucide-react';
import { type SyntheticEvent, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { MoneyInput } from '@/components/ui/money-input';
import { MoreMenu } from '@/components/ui/more-menu';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { textList } from '@/features/guides/model';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useRemoveSender, useUpdateSender } from './api';
import type { BankSender } from './types';
import { useWhen } from './useWhy';

/** «Bancos que reconocemos» (0.96.0): cuál firma, cuándo llegó el último y si los claros se confirman solos. */
export function Banks({ senders, currency, canManage }: { senders: BankSender[]; currency: string; canManage: boolean }) {
    const { t } = useTranslation();
    if (senders.length === 0) return null;
    return (
        <Card data-testid="bank-senders">
            <CardHeading title={t('bankNotices.banks.title')} />
            <ul className={CARD_ROWS}>
                {senders.map((s) => (
                    <Bank key={s.id} sender={s} currency={currency} canManage={canManage} />
                ))}
            </ul>
        </Card>
    );
}

function Bank({ sender: s, currency, canManage }: { sender: BankSender; currency: string; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const when = useWhen();
    const [open, setOpen] = useState<'rename' | 'remove' | 'auto' | null>(null);
    const update = useUpdateSender(workspace.id);
    const remove = useRemoveSender(workspace.id);
    const failed = (e: unknown) => toast.error(errorMessage(e, t));
    const close = () => setOpen(null);
    const { auto } = s;
    const state = auto.on
        ? t('bankNotices.auto.on', { cap: formatMoney(auto.cap, currency, workspace.locale) })
        : auto.offer === 'unsigned'
          ? t('bankNotices.auto.unsigned')
          : [
                auto.off_reason !== null && auto.off_at !== null ? t('bankNotices.auto.undone', { when: formatDate(auto.off_at, workspace.locale) }) : null,
                auto.offer === 'counting' ? t('bankNotices.auto.counting', { count: auto.streak ?? 0, needed: auto.needed }) : auto.off_reason === null ? t('bankNotices.auto.off') : null,
            ]
                .filter((x) => x !== null)
                .join(' ');
    return (
        <li className="igr:space-y-3 igr:px-4 igr:py-3.5 igr:sm:px-5">
            <div className="igr:flex igr:items-start igr:justify-between igr:gap-3">
                <div className="igr:min-w-0">
                    <h3 className="igr:text-body igr:font-medium igr:break-words">{s.name}</h3>
                    <p className="igr:text-caption igr:text-muted-foreground">
                        {[
                            t('bankNotices.banks.signed', { domain: s.domain }),
                            s.last_read_at !== null ? t('bankNotices.banks.last', { when: when(s.last_read_at) }) : null,
                            s.read > 0 ? t('bankNotices.banks.read', { count: s.read }) : null,
                        ]
                            .filter((x) => x !== null)
                            .join(' · ')}
                    </p>
                </div>
                {canManage ? (
                    <MoreMenu label={t('bankNotices.banks.more', { name: s.name })} size="sm" className="igr:border-transparent igr:bg-transparent igr:shadow-none">
                        <DropdownMenuItem onSelect={() => setOpen('rename')}>
                            <Pencil aria-hidden />
                            {t('bankNotices.banks.rename')}
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={() => setOpen('remove')}>
                            <Trash2 aria-hidden />
                            {t('bankNotices.banks.remove')}
                        </DropdownMenuItem>
                    </MoreMenu>
                ) : null}
            </div>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-4 igr:gap-y-2">
                <Switch
                    size="sm"
                    checked={auto.on}
                    label={t('bankNotices.auto.title')}
                    description={state}
                    disabled={!canManage || (!auto.on && auto.offer !== 'ready') || update.isPending}
                    onCheckedChange={(on) => (on ? setOpen('auto') : update.mutate({ id: s.id, auto_confirm: false }, { onSuccess: () => toast.success(t('bankNotices.auto.turnedOff', { name: s.name })), onError: failed }))}
                />
                {canManage && auto.on ? (
                    <Button size="sm" variant="ghost" onClick={() => setOpen('auto')}>
                        {t('bankNotices.auto.change')}
                    </Button>
                ) : null}
            </div>
            {open === 'rename' ? <RenameDialog sender={s} onClose={close} /> : null}
            {open === 'auto' ? <AutoDialog sender={s} currency={currency} onClose={close} /> : null}
            <ConfirmDialog
                open={open === 'remove'}
                onOpenChange={(o) => !o && close()}
                title={t('bankNotices.banks.removeTitle', { name: s.name })}
                description={t('bankNotices.banks.removeBody')}
                confirmLabel={t('bankNotices.banks.remove')}
                tone="danger"
                loading={remove.isPending}
                onConfirm={() => remove.mutate(s.id, { onSuccess: () => toast.success(t('bankNotices.banks.removed', { name: s.name })), onError: failed })}
            />
        </li>
    );
}

function RenameDialog({ sender: s, onClose }: { sender: BankSender; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const form = useId();
    const update = useUpdateSender(workspace.id);
    const [name, setName] = useState(s.name);
    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        update.mutate(
            { id: s.id, name: name.trim() },
            {
                onSuccess: () => {
                    toast.success(t('bankNotices.banks.renamed'));
                    onClose();
                },
            },
        );
    };
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-md" aria-describedby={undefined}>
                <DialogHeader>
                    <DialogTitle>{t('bankNotices.banks.rename')}</DialogTitle>
                </DialogHeader>
                <form id={form} onSubmit={submit}>
                    <Field label={t('bankNotices.banks.renameLabel')} error={update.isError ? errorMessage(update.error, t) : undefined}>
                        {(field) => <Input {...field} maxLength={80} value={name} onChange={(e) => setName(e.target.value)} />}
                    </Field>
                </form>
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={form} loading={update.isPending} disabled={name.trim() === ''}>
                        {t('common.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Encender «Confirmar solo»: cuándo lo hace, hasta cuánto y lo que puede salir mal, antes de encenderlo. */
function AutoDialog({ sender: s, currency, onClose }: { sender: BankSender; currency: string; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const form = useId();
    const update = useUpdateSender(workspace.id);
    const [cap, setCap] = useState(s.auto.cap);
    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        update.mutate(
            { id: s.id, auto_confirm: true, auto_cap: cap },
            {
                onSuccess: () => {
                    toast.success(t('bankNotices.auto.turnedOn', { name: s.name }));
                    onClose();
                },
            },
        );
    };
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('bankNotices.auto.dialog.title', { name: s.name })}</DialogTitle>
                    <DialogDescription>{t('bankNotices.auto.dialog.when')}</DialogDescription>
                </DialogHeader>
                <form id={form} onSubmit={submit} className="igr:space-y-4">
                    <ul className="igr:list-disc igr:space-y-1 igr:pl-5 igr:text-support igr:marker:text-primary">
                        {textList(t('bankNotices.auto.dialog.rules', { returnObjects: true })).map((rule) => (
                            <li key={rule}>{rule}</li>
                        ))}
                    </ul>
                    <Field label={t('bankNotices.auto.dialog.cap')} hint={t('bankNotices.auto.dialog.capHint')} error={update.isError ? errorMessage(update.error, t) : undefined}>
                        {(field) => <MoneyInput {...field} currency={currency} locale={workspace.locale} value={cap} onValueChange={setCap} />}
                    </Field>
                    <Callout tone="warning" title={t('bankNotices.auto.dialog.risk')}>
                        <p>{t('bankNotices.auto.dialog.risks')}</p>
                        <p className="igr:mt-1">{t('bankNotices.auto.dialog.after')}</p>
                    </Callout>
                </form>
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={form} loading={update.isPending} disabled={!(Number(cap) > 0)}>
                        {t(s.auto.on ? 'bankNotices.auto.dialog.update' : 'bankNotices.auto.dialog.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

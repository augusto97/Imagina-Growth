import { Globe, Plus } from 'lucide-react';
import { type SyntheticEvent, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { SiteDetail } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardFooter, CardHeading } from '@/components/ui/card';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { MoreMenu } from '@/components/ui/more-menu';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type AddressReply, said, useWebAddresses } from './api';
import type { WebLine, WebOtherAddress } from './types';

/** «Alguien abrió tu chat desde otra.com. ¿Es tuya?» (0.95.0): una a la vez y una sola vez por dirección. */
export function AddressQuestion({ site, address, canManage }: { site: SiteDetail; address: WebOtherAddress; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const { answer } = useWebAddresses(workspace.id, site.id);
    const names = { address: address.address };
    const DONE: Record<AddressReply, string> = { yes: 'anyWeb.addresses.added', main: 'anyWeb.addresses.movedDone', no: 'anyWeb.addresses.noDone' };
    const say = (reply: AddressReply) =>
        answer.mutate({ id: address.id, reply }, { onSuccess: () => toast.success(t(DONE[reply], names)), onError: (e) => toast.error(t('anyWeb.failed'), said(e, t('errors.generic'))) });
    const saving = (reply: AddressReply) => answer.isPending && answer.variables.reply === reply;
    return (
        <Card role="region" aria-labelledby={id} className="igr:mb-4 igr:overflow-hidden igr:border-warning-line">
            <CardHeading id={id} className="igr:grid-cols-1" title={t('anyWeb.addresses.question', names)} description={t('anyWeb.addresses.questionHelp')} />
            <CardFooter className="igr:flex-wrap igr:gap-2">
                {canManage ? (
                    <>
                        <Button size="sm" loading={saving('yes')} onClick={() => say('yes')}>
                            {t('anyWeb.addresses.yes')}
                        </Button>
                        <Button size="sm" variant="outline" loading={saving('main')} onClick={() => say('main')}>
                            {t('anyWeb.addresses.moved')}
                        </Button>
                        <Button size="sm" variant="ghost" loading={saving('no')} onClick={() => say('no')}>
                            {t('anyWeb.addresses.no')}
                        </Button>
                    </>
                ) : (
                    <p className="igr:text-support igr:text-muted-foreground">{t('sites.address.askAdmin')}</p>
                )}
            </CardFooter>
        </Card>
    );
}

/** Dónde funciona el chat de esta web: la principal y las otras que sumó el negocio. */
export function AddressesCard({ site, web, canManage }: { site: SiteDetail; web: WebLine; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { add, answer, remove } = useWebAddresses(workspace.id, site.id);
    const [adding, setAdding] = useState(false);
    const [text, setText] = useState('');
    const others = web.addresses.filter((a) => a.status === 'allowed');
    const fail = (e: unknown) => toast.error(t('anyWeb.failed'), said(e, t('errors.generic')));
    const close = () => {
        setAdding(false);
        setText('');
        add.reset();
    };
    const submit = (event: SyntheticEvent) => {
        event.preventDefault();
        add.mutate(
            { address: text },
            {
                onSuccess: () => {
                    toast.success(t('anyWeb.addresses.added', { address: text.trim() }));
                    close();
                },
            },
        );
    };
    const takeOff = (a: WebOtherAddress) =>
        remove.mutate(a.id, {
            onSuccess: () => toast.undo(t('anyWeb.addresses.removed', { address: a.address }), t('common.undo'), () => add.mutate({ address: a.address }, { onError: fail })),
            onError: fail,
        });
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading className="igr:grid-cols-1" title={t('anyWeb.addresses.title')} description={t('anyWeb.addresses.body')} />
            <ul className={CARD_ROWS}>
                <li className={CARD_ROW}>
                    <Globe className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                    <span className="igr:min-w-0 igr:flex-1">
                        <span className="igr:block igr:text-support igr:font-medium igr:break-all">{site.host}</span>
                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('anyWeb.addresses.main')}</span>
                    </span>
                </li>
                {others.map((a) => (
                    <li key={a.id} className={CARD_ROW}>
                        <Globe className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                        <span className="igr:min-w-0 igr:flex-1">
                            <span className="igr:block igr:text-support igr:font-medium igr:break-all">{a.address}</span>
                            {a.first_seen_at ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('anyWeb.addresses.since', { date: formatDate(a.first_seen_at, workspace.locale, workspace.timezone) })}</span> : null}
                        </span>
                        {canManage ? (
                            <MoreMenu size="sm" label={t('anyWeb.addresses.actions', { address: a.address })}>
                                <DropdownMenuItem
                                    onSelect={() => answer.mutate({ id: a.id, reply: 'main' }, { onSuccess: () => toast.success(t('anyWeb.addresses.madeMain', { address: a.address })), onError: fail })}
                                >
                                    {t('anyWeb.addresses.makeMain')}
                                </DropdownMenuItem>
                                <DropdownMenuItem onSelect={() => takeOff(a)}>{t('anyWeb.addresses.remove')}</DropdownMenuItem>
                            </MoreMenu>
                        ) : null}
                    </li>
                ))}
            </ul>
            {canManage ? (
                <div className="igr:border-t igr:p-4 igr:sm:px-5">
                    {adding ? (
                        <form noValidate onSubmit={submit} className="igr:space-y-3">
                            <Field label={t('anyWeb.addresses.label')} hint={t('anyWeb.addresses.hint')} error={add.error ? said(add.error, t('errors.generic')) : undefined}>
                                {(field) => (
                                    <Input
                                        {...field}
                                        autoFocus
                                        value={text}
                                        onChange={(e) => {
                                            setText(e.target.value);
                                            add.reset();
                                        }}
                                        inputMode="url"
                                        autoCapitalize="none"
                                        autoCorrect="off"
                                        spellCheck={false}
                                        maxLength={2048}
                                    />
                                )}
                            </Field>
                            <div className="igr:flex igr:flex-wrap igr:gap-2">
                                <Button type="submit" size="sm" loading={add.isPending}>
                                    {t('anyWeb.addresses.save')}
                                </Button>
                                <Button type="button" size="sm" variant="ghost" onClick={close}>
                                    {t('common.cancel')}
                                </Button>
                            </div>
                        </form>
                    ) : (
                        <Button type="button" size="sm" variant="outline" onClick={() => setAdding(true)}>
                            <Plus aria-hidden />
                            {t('anyWeb.addresses.add')}
                        </Button>
                    )}
                </div>
            ) : null}
        </Card>
    );
}

import { CheckCircle2, CircleDashed, XCircle } from 'lucide-react';
import { type SyntheticEvent, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import {
    type ChannelAccount,
    type DnsRecord,
    type EmailApiProvider,
    type EmailForm,
    type ProviderDomain,
    useChannels,
    useCheckDns,
    useCreateApiEmail,
    useCreateEmail,
    type WebhookSetup,
} from '../api';
import { ProviderWebhookStep } from '../ProviderWebhook';
import {
    type ApiEmailDraft,
    apiEmailBody,
    apiEmailFields,
    apiEmailMissing,
    type EmailChoiceKey,
    emailChoices,
    emptyApiEmailDraft,
    firstEmailChoice,
    isEmailApiProvider,
    manualWebhookUrl,
    textSteps,
} from '../providers';
import { CopyButton, fieldError } from '../shared';

/** Registros DNS del dominio con su verificación en vivo. */
export function DnsRecords({ records }: { records: DnsRecord[] }) {
    const { t } = useTranslation();
    return (
        <div className="igr:overflow-x-auto igr:rounded-lg igr:border">
            <Table>
                <THead>
                    <TR>
                        <TH>{t('channels.email.type')}</TH>
                        <TH>{t('channels.email.name')}</TH>
                        <TH>{t('channels.email.value')}</TH>
                        <TH>{t('channels.email.check')}</TH>
                    </TR>
                </THead>
                <TBody>
                    {records.map((r) => (
                        <TR key={`${r.type}${r.name}`}>
                            <TD className="igr:align-top">
                                <span className="igr:font-mono igr:text-caption">{r.type}</span>
                                <div className="igr:mt-1 igr:flex igr:flex-wrap igr:gap-1">
                                    <Badge variant="outline">{t(`channels.email.purpose.${r.purpose}`)}</Badge>
                                    {!r.required && <Badge variant="secondary">{t('channels.email.recommended')}</Badge>}
                                </div>
                            </TD>
                            <TD className="igr:align-top">
                                <div className="igr:flex igr:items-center igr:gap-1">
                                    <code className="igr:break-all igr:text-caption">{r.name}</code>
                                    <CopyButton value={r.name} />
                                </div>
                            </TD>
                            <TD className="igr:align-top">
                                <div className="igr:flex igr:items-center igr:gap-1">
                                    <code className="igr:break-all igr:text-caption">{r.value}</code>
                                    <CopyButton value={r.value} />
                                </div>
                            </TD>
                            <TD className="igr:align-top igr:whitespace-nowrap">
                                {r.ok === null ? (
                                    <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                                        <CircleDashed className="igr:size-3.5" aria-hidden="true" />
                                        {t('channels.email.unchecked')}
                                    </span>
                                ) : r.ok ? (
                                    <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:text-success">
                                        <CheckCircle2 className="igr:size-3.5" aria-hidden="true" />
                                        {t('channels.email.ok')}
                                    </span>
                                ) : (
                                    <span className={cn('igr:inline-flex igr:items-center igr:gap-1 igr:text-caption', r.required ? 'igr:text-destructive' : 'igr:text-warning')}>
                                        <XCircle className="igr:size-3.5" aria-hidden="true" />
                                        {t('channels.email.missing')}
                                    </span>
                                )}
                            </TD>
                        </TR>
                    ))}
                </TBody>
            </Table>
        </div>
    );
}

/** El dominio en el panel del proveedor (0.58.0): verificado, o dónde verificarlo y lo que dijo el proveedor. */
function ProviderDomainLine({ account, domain }: { account: ChannelAccount; domain: ProviderDomain | null }) {
    const { t } = useTranslation();
    const name = t(`channels.provider.${account.provider}`);
    const host = account.domain ?? '';
    if (domain?.verified === true) {
        return (
            <p role="status" className="igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:text-success">
                <CheckCircle2 className="igr:size-4" aria-hidden="true" />
                {t('channels.email.providerVerified', { provider: name, domain: host })}
            </p>
        );
    }
    return (
        <Callout tone={domain ? 'warning' : 'info'} title={domain && host !== '' ? t('channels.email.providerPending', { provider: name, domain: host }) : t('channels.email.providerWhere', { provider: name })}>
            {t(`channels.email.api.${account.provider}.domain`)}
            {domain?.message ? <span className="igr:mt-1 igr:block">{domain.message}</span> : null}
        </Callout>
    );
}

/**
 * Paso de DNS de una cuenta (también desde «Ver y verificar DNS»). Con SES, los registros de DKIM, SPF y DMARC; con un
 * proveedor por API (0.58.0), si el proveedor ya verificó el dominio, el DMARC y, recién conectada, el webhook para pegar
 * a mano (`needs_manual`) o el motivo por el que no se registró.
 */
export function DnsStep({ account, initial, providerDomain = null, webhook = null }: { account: ChannelAccount; initial: DnsRecord[]; providerDomain?: ProviderDomain | null; webhook?: WebhookSetup | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const check = useCheckDns(workspace.id);
    const records = check.data?.records ?? initial;
    const api = isEmailApiProvider(account.provider);
    const name = t(`channels.provider.${account.provider}`);
    const domain = check.data ? (check.data.provider_domain ?? null) : providerDomain;
    const verified = check.data ? check.data.verified : api && account.status === 'active' ? true : null;
    const manual = manualWebhookUrl(webhook);
    // Abierto desde una cuenta existente: verifica de una vez para mostrar el estado real.
    const started = useRef(false);
    useEffect(() => {
        if (initial.length === 0 && !started.current) {
            started.current = true;
            check.mutate(account.id);
        }
    }, [account.id, check, initial.length]);
    return (
        <div className="igr:space-y-3">
            {api ? <ProviderDomainLine account={account} domain={domain} /> : null}
            <div>
                <h3 className="igr:text-support igr:font-semibold">{t(api ? 'channels.email.dmarcTitle' : 'channels.email.dnsTitle')}</h3>
                <p className="igr:text-caption igr:text-muted-foreground">{t(api ? 'channels.email.dmarcDescription' : 'channels.email.dnsDescription')}</p>
            </div>
            {records.length > 0 ? <DnsRecords records={records} /> : null}
            {verified !== null && (
                <p role="status" className={cn('igr:text-caption', verified ? 'igr:text-success' : 'igr:text-warning')}>
                    {verified ? t('channels.email.verified') : api ? t('channels.email.notYetApi', { provider: name }) : t('channels.email.notYet')}
                </p>
            )}
            <Button
                variant="outline"
                loading={check.isPending}
                onClick={() => check.mutate(account.id, { onSuccess: (r) => r.verified && toast.success(t('channels.email.verified')) })}
            >
                {t('channels.email.verify')}
            </Button>
            {manual ? <ProviderWebhookStep provider={account.provider} url={manual} accountId={account.id} /> : null}
            {!manual && webhook?.registered === false && webhook.problem ? (
                <Callout tone="warning" title={t('channels.email.webhookProblem', { provider: name })}>
                    <span className="igr:block">{webhook.problem}</span>
                    <span className="igr:mt-1 igr:block">{t('channels.email.webhookProblemFix')}</span>
                </Callout>
            ) : null}
        </div>
    );
}

/** Dónde se crea la clave del proveedor, con qué permisos y qué se pega aquí (`channels.email.api.<proveedor>.steps`). */
function ApiSteps({ provider }: { provider: EmailApiProvider }) {
    const { t } = useTranslation();
    const steps = textSteps(t(`channels.email.api.${provider}.steps`, { returnObjects: true }));
    return (
        <div className="igr:space-y-1.5 igr:rounded-lg igr:bg-muted/60 igr:p-3">
            <p className="igr:text-support">{t('channels.email.providerApi', { provider: t(`channels.provider.${provider}`) })}</p>
            <ol aria-label={t('channels.email.api.stepsTitle')} className="igr:list-decimal igr:space-y-1 igr:pl-5 igr:text-support igr:text-muted-foreground">
                {steps.map((s) => (
                    <li key={s}>{s}</li>
                ))}
            </ol>
        </div>
    );
}

interface Created {
    account: ChannelAccount;
    dns: DnsRecord[];
    providerDomain: ProviderDomain | null;
    webhook: WebhookSetup | null;
}

type SmtpFields = Required<Pick<EmailForm, 'host' | 'port' | 'username' | 'password' | 'encryption'>>;

/**
 * Conectar el correo (M07; 0.58.0): por la plataforma (SES, si el plan lo incluye), con la cuenta del cliente en Brevo,
 * Mailgun, Postmark, Resend o SendGrid, o con su servidor SMTP. Qué se ofrece lo dice el hub (`emailChoices`); cada
 * proveedor trae sus pasos cortos y sus campos, y después de conectar, el dominio, el DMARC y el webhook si hace falta.
 */
export function EmailDialog({ open, onClose, dnsFor }: { open: boolean; onClose: () => void; dnsFor: ChannelAccount | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const create = useCreateEmail(workspace.id);
    const createApi = useCreateApiEmail(workspace.id);
    const choices = emailChoices(useChannels(workspace.id).data?.meta);
    const [picked, setPicked] = useState<EmailChoiceKey | null>(null);
    const provider: EmailChoiceKey = picked !== null && choices.some((c) => c.provider === picked && !c.disabled) ? picked : firstEmailChoice(choices);
    const api = isEmailApiProvider(provider) ? provider : null;
    const [draft, setDraft] = useState<ApiEmailDraft>(() => emptyApiEmailDraft('brevo', workspace.name));
    const [smtp, setSmtp] = useState<SmtpFields>({ host: '', port: 587, username: '', password: '', encryption: 'tls' });
    const [created, setCreated] = useState<Created | null>(null);
    const set = (patch: Partial<ApiEmailDraft>) => setDraft((d) => ({ ...d, ...patch }));
    const account = dnsFor ?? created?.account ?? null;
    const error = api ? createApi.error : create.error;
    const missing = api ? apiEmailMissing({ ...draft, provider: api }) : [];

    const pick = (next: string) => {
        setPicked(next as EmailChoiceKey);
        // La clave de un proveedor no sirve en otro.
        setDraft((d) => ({ ...d, api_key: '', signing_key: '' }));
        create.reset();
        createApi.reset();
    };

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        if (api) {
            createApi.mutate(apiEmailBody({ ...draft, provider: api }), {
                onSuccess: (r) => {
                    toast.success(t('channels.toast.connected'));
                    setCreated({ account: r.data, dns: r.dns, providerDomain: r.provider_domain ?? null, webhook: r.webhook ?? null });
                },
            });
            return;
        }
        const sender = { from_email: draft.from_email.trim(), from_name: draft.from_name.trim(), reply_to: draft.reply_to.trim() || undefined };
        const body: EmailForm = provider === 'smtp' ? { provider: 'smtp', ...sender, ...smtp } : { provider: 'ses', ...sender };
        create.mutate(body, {
            onSuccess: (r) => {
                toast.success(t('channels.toast.connected'));
                if (r.data.provider === 'smtp') {
                    close();
                } else {
                    setCreated({ account: r.data, dns: r.dns, providerDomain: null, webhook: null });
                }
            },
        });
    };
    function close() {
        setCreated(null);
        create.reset();
        createApi.reset();
        onClose();
    }

    // Las opciones van parejas, solo con su nombre (0.59.0); lo que explica la elegida va debajo, en una línea.
    const choiceTitle = (p: EmailChoiceKey): string => (p === 'ses' ? t('channels.email.providerSes') : p === 'smtp' ? t('channels.email.providerSmtp') : t(`channels.provider.${p}`));
    const chosenHelp = provider === 'ses' ? t('channels.email.providerSesHelp') : provider === 'smtp' ? t('channels.email.providerSmtpHelp') : null;
    const sesOff = choices.some((c) => c.provider === 'ses' && c.disabled);

    return (
        <Dialog open={open} onOpenChange={(next) => !next && close()}>
            <DialogContent className="igr:max-w-4xl">
                <DialogHeader>
                    <DialogTitle>{t('channels.email.title')}</DialogTitle>
                    {!account && <DialogDescription>{t('channels.empty.email.description')}</DialogDescription>}
                </DialogHeader>
                {account ? (
                    <DnsStep account={account} initial={created?.dns ?? []} providerDomain={created?.providerDomain ?? null} webhook={created?.webhook ?? null} />
                ) : (
                    <form id="igr-email-form" onSubmit={submit} className="igr:space-y-4">
                        <fieldset className="igr:space-y-2">
                            <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('channels.email.pick')}</legend>
                            <div className="igr:grid igr:grid-cols-2 igr:gap-2 igr:sm:grid-cols-4">
                                {choices.map((c) => (
                                    <ChoiceCard key={c.provider} name="provider" value={c.provider} size="sm" checked={provider === c.provider} disabled={c.disabled} onChange={pick} title={choiceTitle(c.provider)} />
                                ))}
                            </div>
                            {chosenHelp ? <p className="igr:text-caption igr:text-muted-foreground">{chosenHelp}</p> : null}
                            {sesOff ? <p className="igr:text-caption igr:text-muted-foreground">{t('channels.email.providerSesNotInPlan')}</p> : null}
                        </fieldset>
                        <FieldError message={fieldError(error, 'provider')} />
                        {api ? <ApiSteps provider={api} /> : null}
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="em-from">{t('channels.email.fromEmail')}</Label>
                                <Input id="em-from" type="email" required value={draft.from_email} onChange={(e) => set({ from_email: e.target.value })} placeholder={t('channels.email.fromEmailPlaceholder')} />
                                <FieldError message={fieldError(error, 'from_email')} />
                            </div>
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="em-name">{t('channels.email.fromName')}</Label>
                                <Input id="em-name" required value={draft.from_name} onChange={(e) => set({ from_name: e.target.value })} />
                                <FieldError message={fieldError(error, 'from_name')} />
                            </div>
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="em-reply">{t('channels.email.replyTo')}</Label>
                                <Input id="em-reply" type="email" value={draft.reply_to} onChange={(e) => set({ reply_to: e.target.value })} />
                                <FieldError message={fieldError(error, 'reply_to')} />
                            </div>
                        </div>
                        {api ? <ApiFields provider={api} draft={draft} set={set} error={error} /> : null}
                        {provider === 'smtp' && (
                            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-4">
                                <div className="igr:space-y-1.5 igr:sm:col-span-2">
                                    <Label htmlFor="em-host">{t('channels.email.host')}</Label>
                                    <Input id="em-host" required value={smtp.host} onChange={(e) => setSmtp({ ...smtp, host: e.target.value })} placeholder="smtp.tuproveedor.com" />
                                    <FieldError message={fieldError(error, 'host')} />
                                </div>
                                <div className="igr:space-y-1.5">
                                    <Label htmlFor="em-port">{t('channels.email.port')}</Label>
                                    <Input id="em-port" type="number" required value={smtp.port} onChange={(e) => setSmtp({ ...smtp, port: Number(e.target.value) })} />
                                </div>
                                <div className="igr:space-y-1.5">
                                    <Label htmlFor="em-enc">{t('channels.email.encryption')}</Label>
                                    <Select id="em-enc" value={smtp.encryption} onChange={(e) => setSmtp({ ...smtp, encryption: e.target.value as SmtpFields['encryption'] })}>
                                        <option value="tls">TLS</option>
                                        <option value="ssl">SSL</option>
                                        <option value="none">{t('channels.email.none')}</option>
                                    </Select>
                                </div>
                                <div className="igr:space-y-1.5 igr:sm:col-span-2">
                                    <Label htmlFor="em-user">{t('channels.email.username')}</Label>
                                    <Input id="em-user" autoComplete="off" value={smtp.username} onChange={(e) => setSmtp({ ...smtp, username: e.target.value })} />
                                </div>
                                <div className="igr:space-y-1.5 igr:sm:col-span-2">
                                    <Label htmlFor="em-pass">{t('channels.email.password')}</Label>
                                    <Input id="em-pass" type="password" autoComplete="new-password" value={smtp.password} onChange={(e) => setSmtp({ ...smtp, password: e.target.value })} />
                                </div>
                            </div>
                        )}
                    </form>
                )}
                <DialogFooter>
                    {account ? (
                        <Button onClick={close}>{t('common.close')}</Button>
                    ) : (
                        <>
                            <Button variant="outline" onClick={close}>
                                {t('common.cancel')}
                            </Button>
                            <Button type="submit" form="igr-email-form" disabled={missing.length > 0} loading={api ? createApi.isPending : create.isPending}>
                                {t('channels.email.create')}
                            </Button>
                        </>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Los campos propios del proveedor: la clave y, en Mailgun, la región, el dominio de envío y la clave de firma; en Postmark, el flujo de marketing. */
function ApiFields({ provider, draft, set, error }: { provider: EmailApiProvider; draft: ApiEmailDraft; set: (patch: Partial<ApiEmailDraft>) => void; error: unknown }) {
    const { t } = useTranslation();
    const fields = apiEmailFields(provider);
    return (
        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
            <div className="igr:space-y-1.5">
                <Label htmlFor="em-key">{t(`channels.email.api.${provider}.key`, { defaultValue: t('channels.email.api.key') })}</Label>
                <Input id="em-key" type="password" autoComplete="off" required value={draft.api_key} onChange={(e) => set({ api_key: e.target.value })} />
                <FieldError message={fieldError(error, 'api_key')} />
                <p className="igr:text-caption igr:text-muted-foreground">{t('channels.email.api.keyHelp')}</p>
            </div>
            {fields.includes('region') ? (
                <div className="igr:space-y-1.5">
                    <Label htmlFor="em-region">{t('channels.email.api.region')}</Label>
                    <Select id="em-region" value={draft.region} onChange={(e) => set({ region: e.target.value === 'eu' ? 'eu' : 'us' })}>
                        <option value="us">{t('channels.email.api.regionUs')}</option>
                        <option value="eu">{t('channels.email.api.regionEu')}</option>
                    </Select>
                    <FieldError message={fieldError(error, 'region')} />
                    <p className="igr:text-caption igr:text-muted-foreground">{t('channels.email.api.regionHelp')}</p>
                </div>
            ) : null}
            {fields.includes('sending_domain') ? (
                <div className="igr:space-y-1.5">
                    <Label htmlFor="em-domain">{t('channels.email.api.sendingDomain')}</Label>
                    <Input id="em-domain" autoComplete="off" placeholder="mg.tudominio.com" value={draft.sending_domain} onChange={(e) => set({ sending_domain: e.target.value })} />
                    <FieldError message={fieldError(error, 'sending_domain')} />
                    <p className="igr:text-caption igr:text-muted-foreground">{t('channels.email.api.sendingDomainHelp')}</p>
                </div>
            ) : null}
            {fields.includes('signing_key') ? (
                <div className="igr:space-y-1.5">
                    <Label htmlFor="em-signing">{t('channels.email.api.signingKey')}</Label>
                    <Input id="em-signing" type="password" autoComplete="off" required value={draft.signing_key} onChange={(e) => set({ signing_key: e.target.value })} />
                    <FieldError message={fieldError(error, 'signing_key')} />
                    <p className="igr:text-caption igr:text-muted-foreground">{t('channels.email.api.signingKeyHelp')}</p>
                </div>
            ) : null}
            {fields.includes('marketing_stream') ? (
                <div className="igr:space-y-1.5">
                    <Label htmlFor="em-stream">{t('channels.email.api.marketingStream')}</Label>
                    <Input id="em-stream" autoComplete="off" value={draft.marketing_stream} onChange={(e) => set({ marketing_stream: e.target.value })} />
                    <FieldError message={fieldError(error, 'marketing_stream')} />
                    <p className="igr:text-caption igr:text-muted-foreground">{t('channels.email.api.marketingStreamHelp')}</p>
                </div>
            ) : null}
        </div>
    );
}

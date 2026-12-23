import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { type ChannelAccount, type SmsProvider, useChannels, useCreateSms } from '../api';
import { ProviderWebhookStep } from '../ProviderWebhook';
import {
    BULKGATE_SENDERS,
    type BulkGateSender,
    bulkgateNeedsValue,
    EMPTY_SMS_DRAFTS,
    manualWebhookUrl,
    type SmsDrafts,
    smsBody,
    smsChoices,
    smsMissing,
    smsProblems,
    textSteps,
} from '../providers';
import { fieldError } from '../shared';

/** Un campo de texto con su etiqueta, su ayuda y el error del hub (422) o el propio. */
function Field({
    id,
    label,
    value,
    onChange,
    error,
    help,
    type = 'text',
    inputMode,
    placeholder,
    required = true,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
    error?: string | undefined;
    help?: string;
    type?: 'text' | 'password' | 'tel';
    /** Un `type="url"` no deja pegar la URL sin «https://»: el teclado de URL va con `inputMode`. */
    inputMode?: 'url';
    placeholder?: string;
    required?: boolean;
}) {
    return (
        <div className="igr:space-y-1.5">
            <Label htmlFor={id}>{label}</Label>
            <Input id={id} type={type} inputMode={inputMode} autoComplete="off" required={required} value={value} placeholder={placeholder} aria-invalid={error ? true : undefined} onChange={(e) => onChange(e.target.value)} />
            <FieldError message={error} />
            {help ? <p className="igr:text-caption igr:text-muted-foreground">{help}</p> : null}
        </div>
    );
}

/**
 * Conectar SMS (M07; 0.58.0): Twilio, Infobip o BulkGate con la cuenta del cliente (paga allá). Cada uno con sus pasos
 * cortos (dónde se crea la clave y con qué permisos) y sus campos; después de conectar, la URL del webhook para copiar y
 * el menú exacto donde se pega (Twilio desde la 0.69.9: sin ella no llegan las respuestas ni las bajas).
 */
export function SmsDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const choices = smsChoices(useChannels(workspace.id).data?.meta);
    const [picked, setPicked] = useState<SmsProvider | null>(null);
    const provider: SmsProvider = picked !== null && choices.includes(picked) ? picked : (choices[0] ?? 'twilio');
    const connect = useCreateSms(workspace.id, provider);
    const [drafts, setDrafts] = useState<SmsDrafts>(EMPTY_SMS_DRAFTS);
    const [done, setDone] = useState<{ account: ChannelAccount; url: string } | null>(null);
    // Los errores propios (URL base, remitente) se dicen después de tocar «Conectar», no mientras se escribe.
    const [tried, setTried] = useState(false);
    const missing = smsMissing(provider, drafts);
    const problems = tried ? smsProblems(provider, drafts) : {};
    const err = (field: string) => fieldError(connect.error, field);
    const name = t(`channels.provider.${provider}`);
    const steps = textSteps(t(`channels.sms.${provider}.steps`, { returnObjects: true }));

    const setTwilio = (patch: Partial<SmsDrafts['twilio']>) => setDrafts((d) => ({ ...d, twilio: { ...d.twilio, ...patch } }));
    const setInfobip = (patch: Partial<SmsDrafts['infobip']>) => setDrafts((d) => ({ ...d, infobip: { ...d.infobip, ...patch } }));
    const setBulkgate = (patch: Partial<SmsDrafts['bulkgate']>) => setDrafts((d) => ({ ...d, bulkgate: { ...d.bulkgate, ...patch } }));

    const close = () => {
        setDone(null);
        setTried(false);
        setDrafts(EMPTY_SMS_DRAFTS);
        connect.reset();
        onClose();
    };

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        setTried(true);
        if (Object.keys(smsProblems(provider, drafts)).length > 0) return;
        connect.mutate(smsBody(provider, drafts), {
            onSuccess: (r) => {
                toast.success(t('channels.toast.connected'));
                const url = manualWebhookUrl(r.webhook);
                if (url) {
                    setDone({ account: r.data, url });
                } else {
                    close();
                }
            },
        });
    };

    const sender = drafts.bulkgate.sender_id;

    return (
        <Dialog open={open} onOpenChange={(next) => !next && close()}>
            <DialogContent className="igr:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('channels.sms.title')}</DialogTitle>
                    {done ? null : <DialogDescription>{t('channels.empty.sms.description')}</DialogDescription>}
                </DialogHeader>
                {done ? (
                    <ProviderWebhookStep provider={done.account.provider} url={done.url} />
                ) : (
                    <form id="igr-sms-form" onSubmit={submit} className="igr:space-y-4">
                        {choices.length > 1 ? (
                            <fieldset>
                                <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('channels.sms.pick')}</legend>
                                <div className="igr:grid igr:gap-2 igr:sm:grid-cols-3">
                                    {choices.map((p) => (
                                        <ChoiceCard
                                            key={p}
                                            name="sms-provider"
                                            value={p}
                                            size="sm"
                                            checked={provider === p}
                                            title={t(`channels.provider.${p}`)}
                                            onChange={(v) => {
                                                setPicked(v as SmsProvider);
                                                setTried(false);
                                                connect.reset();
                                            }}
                                        />
                                    ))}
                                </div>
                            </fieldset>
                        ) : null}
                        {steps.length > 0 ? (
                            <ol aria-label={name} className="igr:list-decimal igr:space-y-1 igr:rounded-lg igr:bg-muted/60 igr:p-3 igr:pl-8 igr:text-support igr:text-muted-foreground">
                                {steps.map((s) => (
                                    <li key={s}>{s}</li>
                                ))}
                            </ol>
                        ) : null}
                        {provider === 'twilio' ? (
                            <div className="igr:grid igr:gap-3">
                                <Field id="tw-account_sid" label={t('channels.sms.sid')} value={drafts.twilio.account_sid} onChange={(v) => setTwilio({ account_sid: v })} error={err('account_sid')} />
                                <Field id="tw-auth_token" type="password" label={t('channels.sms.token')} value={drafts.twilio.auth_token} onChange={(v) => setTwilio({ auth_token: v })} error={err('auth_token')} />
                                <Field
                                    id="tw-from"
                                    required={false}
                                    label={t('channels.sms.from')}
                                    value={drafts.twilio.from}
                                    onChange={(v) => setTwilio({ from: v })}
                                    error={err('from') ?? (problems.from ? t('channels.sms.senderInvalid') : undefined)}
                                    help={t('channels.sms.twilio.fromHelp')}
                                />
                                <Field
                                    id="tw-messaging_service_sid"
                                    required={false}
                                    label={t('channels.sms.service')}
                                    value={drafts.twilio.messaging_service_sid}
                                    onChange={(v) => setTwilio({ messaging_service_sid: v })}
                                    error={err('messaging_service_sid')}
                                />
                            </div>
                        ) : null}
                        {provider === 'infobip' ? (
                            <div className="igr:grid igr:gap-3">
                                <Field
                                    id="ib-base_url"
                                    inputMode="url"
                                    label={t('channels.sms.infobip.baseUrl')}
                                    placeholder={t('channels.sms.infobip.baseUrlPlaceholder')}
                                    value={drafts.infobip.base_url}
                                    onChange={(v) => setInfobip({ base_url: v })}
                                    error={err('base_url') ?? (problems.base_url ? t('channels.sms.infobip.baseUrlWrong') : undefined)}
                                    help={t('channels.sms.infobip.baseUrlHelp')}
                                />
                                <Field id="ib-api_key" type="password" label={t('channels.sms.infobip.key')} value={drafts.infobip.api_key} onChange={(v) => setInfobip({ api_key: v })} error={err('api_key')} />
                                <Field
                                    id="ib-from"
                                    label={t('channels.sms.infobip.from')}
                                    placeholder={t('channels.sms.infobip.fromPlaceholder')}
                                    value={drafts.infobip.from}
                                    onChange={(v) => setInfobip({ from: v })}
                                    error={err('from') ?? (problems.from ? t('channels.sms.senderInvalid') : undefined)}
                                    help={t('channels.sms.infobip.fromHelp')}
                                />
                            </div>
                        ) : null}
                        {provider === 'bulkgate' ? (
                            <div className="igr:grid igr:gap-3">
                                <Field id="bg-application_id" label={t('channels.sms.bulkgate.appId')} value={drafts.bulkgate.application_id} onChange={(v) => setBulkgate({ application_id: v })} error={err('application_id')} />
                                <Field
                                    id="bg-application_token"
                                    type="password"
                                    label={t('channels.sms.bulkgate.token')}
                                    value={drafts.bulkgate.application_token}
                                    onChange={(v) => setBulkgate({ application_token: v })}
                                    error={err('application_token')}
                                />
                                <div className="igr:space-y-1.5">
                                    <Label htmlFor="bg-sender_id">{t('channels.sms.bulkgate.sender')}</Label>
                                    <Select id="bg-sender_id" value={sender} onChange={(e) => setBulkgate({ sender_id: e.target.value as BulkGateSender })}>
                                        {BULKGATE_SENDERS.map((s) => (
                                            <option key={s} value={s}>
                                                {t(`channels.sms.bulkgate.senders.${s}`)}
                                            </option>
                                        ))}
                                    </Select>
                                    <FieldError message={err('sender_id')} />
                                </div>
                                {bulkgateNeedsValue(sender) ? (
                                    <Field
                                        id="bg-sender_value"
                                        label={t(`channels.sms.bulkgate.value.${sender}`)}
                                        value={drafts.bulkgate.sender_value}
                                        onChange={(v) => setBulkgate({ sender_value: v })}
                                        error={err('sender_value')}
                                    />
                                ) : null}
                            </div>
                        ) : null}
                    </form>
                )}
                <DialogFooter>
                    {done ? (
                        <Button onClick={close}>{t('common.close')}</Button>
                    ) : (
                        <>
                            <Button variant="outline" onClick={close}>
                                {t('common.cancel')}
                            </Button>
                            <Button type="submit" form="igr-sms-form" disabled={missing.length > 0} loading={connect.isPending}>
                                {t('channels.wa.connect')}
                            </Button>
                        </>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { CopyField } from '@/components/ui/copy-field';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { type Provider, useEmailWebhookSecret } from './api';
import { MANUAL_EMAIL_WEBHOOK_PROVIDERS, webhookSecretProblem } from './providers';
import { fieldError } from './shared';

/**
 * El webhook que se pega a mano en el panel de un proveedor (0.58.0): el menú exacto y qué marcar
 * (`channels.webhookSetup.<proveedor>`) y la URL con su botón de copiar. En Resend, además, dónde pegar su «Signing
 * secret» (`accountId`), sin el que el hub no puede comprobar los avisos.
 */
export function ProviderWebhook({ provider, url, accountId }: { provider: Provider; url: string; accountId?: string }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-2">
            <p className="igr:text-support igr:text-muted-foreground">{t(`channels.webhookSetup.${provider}`)}</p>
            <CopyField label={t('channels.webhookSetup.url')} value={url} mono />
            {accountId && (MANUAL_EMAIL_WEBHOOK_PROVIDERS as readonly string[]).includes(provider) ? <WebhookSecretField accountId={accountId} /> : null}
        </div>
    );
}

/** El paso de después de conectar: el título («Último paso: pega este webhook en …») y el webhook. */
export function ProviderWebhookStep({ provider, url, accountId }: { provider: Provider; url: string; accountId?: string }) {
    const { t } = useTranslation();
    return (
        <section className="igr:space-y-2 igr:rounded-lg igr:border igr:p-3">
            <h3 className="igr:text-support igr:font-semibold">{t('channels.webhookSetup.title', { provider: t(`channels.provider.${provider}`) })}</h3>
            <ProviderWebhook provider={provider} url={url} accountId={accountId} />
        </section>
    );
}

/** Resend: el «Signing secret» del webhook creado a mano (`POST channels/{id}/webhook-secret`). */
function WebhookSecretField({ accountId }: { accountId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useEmailWebhookSecret(workspace.id);
    const [secret, setSecret] = useState('');
    const problem = webhookSecretProblem(secret);

    // Sin <form>: este paso puede quedar dentro del formulario del diálogo.
    const submit = () => {
        if (problem !== null) return;
        save.mutate(
            { id: accountId, secret: secret.trim() },
            {
                onSuccess: () => {
                    setSecret('');
                    toast.success(t('channels.webhookSetup.secretSaved'));
                },
            },
        );
    };

    return (
        <div className="igr:space-y-1">
            <Label htmlFor={`wh-secret-${accountId}`}>{t('channels.webhookSetup.secret')}</Label>
            <div className="igr:flex igr:gap-2">
                <Input
                    id={`wh-secret-${accountId}`}
                    type="password"
                    autoComplete="off"
                    placeholder="whsec_…"
                    value={secret}
                    onChange={(e) => setSecret(e.target.value)}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            submit();
                        }
                    }}
                />
                <Button type="button" size="sm" variant="outline" disabled={problem !== null} loading={save.isPending} onClick={submit}>
                    {t('channels.webhookSetup.secretSave')}
                </Button>
            </div>
            <FieldError message={fieldError(save.error, 'secret') ?? (problem === 'format' ? t('channels.webhookSetup.secretFormat') : undefined)} />
            <p className="igr:text-caption igr:text-muted-foreground">{t('channels.webhookSetup.secretHelp')}</p>
        </div>
    );
}

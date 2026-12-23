import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { CopyField } from '@/components/ui/copy-field';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { type ChannelAccount, useZenderWebhook } from './api';
import { fieldError } from './shared';
import { ZENDER_SECRET_MIN, zenderSecretOk } from './zenderSecret';

/**
 * El aviso de mensajes entrantes de Zender (revisión 2026-12): Zender genera el secreto de cada webhook y no deja
 * escribir uno propio, así que el dueño crea el webhook allá con la URL de la cuenta, marca solo WhatsApp, copia el
 * secreto («Copiar el secreto del webhook») y lo pega aquí. Sin ese secreto el hub rechaza los avisos.
 */
export function ZenderWebhook({ account, onSaved }: { account: Pick<ChannelAccount, 'id' | 'webhook_url'>; onSaved?: (account: ChannelAccount) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useZenderWebhook(workspace.id);
    const [secret, setSecret] = useState('');

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        save.mutate(
            { id: account.id, secret: secret.trim() },
            {
                onSuccess: (r) => {
                    setSecret('');
                    toast.success(t('channels.zender.webhook.saved'));
                    onSaved?.(r.data);
                },
            },
        );
    };

    return (
        <form onSubmit={submit} className="igr:space-y-3 igr:rounded-lg igr:border igr:p-3" aria-label={t('channels.zender.webhook.title')}>
            <p className="igr:text-support igr:font-medium">{t('channels.zender.webhook.title')}</p>
            <ol className="igr:list-decimal igr:space-y-2 igr:pl-5 igr:text-support igr:text-muted-foreground">
                <li>{t('channels.zender.webhook.step1')}</li>
                <li>{account.webhook_url ? <CopyField label={t('channels.zender.webhook.url')} value={account.webhook_url} mono /> : null}</li>
                <li>{t('channels.zender.webhook.step3')}</li>
                <li>{t('channels.zender.webhook.step4')}</li>
            </ol>
            <div className="igr:space-y-1">
                <Label htmlFor={`zender-secret-${account.id}`}>{t('channels.zender.webhook.secret')}</Label>
                <Input
                    id={`zender-secret-${account.id}`}
                    type="password"
                    autoComplete="off"
                    required
                    minLength={ZENDER_SECRET_MIN}
                    maxLength={255}
                    value={secret}
                    onChange={(e) => setSecret(e.target.value)}
                />
                <FieldError message={fieldError(save.error, 'secret')} />
                <p className="igr:text-caption igr:text-muted-foreground">{t('channels.zender.webhook.secretHelp')}</p>
            </div>
            <Button type="submit" size="sm" disabled={!zenderSecretOk(secret)} loading={save.isPending}>
                {t('channels.zender.webhook.save')}
            </Button>
        </form>
    );
}

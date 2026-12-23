import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { CopyField } from '@/components/ui/copy-field';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { type ChannelAccount, useImaginaWhatsWebhook } from './api';
import { fieldError } from './shared';

/**
 * Conectar a mano el aviso de mensajes entrantes de Imagina Whats (0.43.1): cuando el plan o la clave no dejan que el hub
 * lo cree por la API, el dueño lo crea allá con esta URL y estos eventos y pega aquí el secreto, que Imagina Whats
 * muestra una sola vez. Luego «Probar» en Imagina Whats confirma que llega (la tarjeta dice cuándo llegó el último).
 */
export function IwManualWebhook({ account, onSaved }: { account: Pick<ChannelAccount, 'id' | 'webhook_url' | 'webhook_events'>; onSaved?: (account: ChannelAccount) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useImaginaWhatsWebhook(workspace.id);
    const [secret, setSecret] = useState('');
    const events = account.webhook_events ?? [];

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        save.mutate(
            { id: account.id, secret: secret.trim() },
            {
                onSuccess: (r) => {
                    setSecret('');
                    toast.success(t('channels.imaginaWhats.manual.saved'));
                    onSaved?.(r.data);
                },
            },
        );
    };

    return (
        <form onSubmit={submit} className="igr:space-y-3 igr:rounded-lg igr:border igr:p-3" aria-label={t('channels.imaginaWhats.manual.title')}>
            <p className="igr:text-support igr:font-medium">{t('channels.imaginaWhats.manual.title')}</p>
            <ol className="igr:list-decimal igr:space-y-2 igr:pl-5 igr:text-support igr:text-muted-foreground">
                <li>{t('channels.imaginaWhats.manual.step1')}</li>
                <li>
                    {account.webhook_url ? <CopyField label={t('channels.imaginaWhats.manual.url')} value={account.webhook_url} mono /> : null}
                </li>
                <li>
                    {t('channels.imaginaWhats.manual.events', { count: events.length })}{' '}
                    <span className="igr:inline-flex igr:flex-wrap igr:gap-1 igr:align-middle">
                        {events.map((ev) => (
                            <code key={ev} className="igr:rounded igr:bg-muted igr:px-1 igr:py-0.5 igr:text-caption igr:text-foreground">
                                {ev}
                            </code>
                        ))}
                    </span>
                </li>
                <li>{t('channels.imaginaWhats.manual.step4')}</li>
            </ol>
            <div className="igr:space-y-1">
                <Label htmlFor={`iw-secret-${account.id}`}>{t('channels.imaginaWhats.manual.secret')}</Label>
                <Input id={`iw-secret-${account.id}`} type="password" autoComplete="off" required minLength={8} maxLength={255} value={secret} onChange={(e) => setSecret(e.target.value)} />
                <FieldError message={fieldError(save.error, 'secret')} />
                <p className="igr:text-caption igr:text-muted-foreground">{t('channels.imaginaWhats.manual.secretHelp')}</p>
            </div>
            <Button type="submit" size="sm" disabled={secret.trim().length < 8} loading={save.isPending}>
                {t('channels.imaginaWhats.manual.save')}
            </Button>
        </form>
    );
}

import { KeyRound, ShieldCheck } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { CopyButton } from '@/components/ui/copy-field';
import { textList } from '@/features/guides/model';
import type { BackupsPayload } from './backups-api';
import { keysView } from './backups-model';

/*
 * Las llaves que abren los datos (0.84.0, docs/despliegue.md §6). Los nombres, correos y teléfonos van cifrados en la base:
 * sin APP_KEY e IGR_BLIND_INDEX_KEY una copia se restaura, pero nadie la puede leer. Si el destino va cifrado con la frase,
 * viajan con cada copia; si no, se guardan a mano. El panel nunca recibe ni muestra una llave.
 */

/** Los comandos exactos: el de ver las dos llaves y el que vuelve a leer el .env (`growth-system reload-env`). */
export const SHOW_KEYS = "sudo grep -E '^(APP_KEY|IGR_BLIND_INDEX_KEY)=' /opt/growth/shared/.env";
export const RELOAD_ENV = 'sudo /opt/growth/current/bin/growth-system reload-env';

type When = (iso: string | null | undefined) => string;

/** «Con esta copia se recupera todo», dentro del estado de las copias. Si falta algo, lo dice `KeysHelp` arriba. */
export function KeysStatus({ data, when }: { data: BackupsPayload; when: When }) {
    const { t } = useTranslation();
    const view = keysView(data);
    if (view !== 'saved' && view !== 'pending') return null;
    const saved = view === 'saved';
    const readable = data.keys?.readable_at ?? null;
    const Icon = saved ? ShieldCheck : KeyRound;
    return (
        <div className="igr:flex igr:items-start igr:gap-3 igr:rounded-lg igr:bg-muted/60 igr:p-3 igr:text-support" role="status">
            <Icon className={saved ? 'igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon' : 'igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-info-icon'} aria-hidden />
            <div className="igr:min-w-0 igr:max-w-prose">
                <p className="igr:font-semibold igr:text-foreground">{t(`platform.backups.keys.${view}.title`)}</p>
                <p className="igr:mt-0.5 igr:text-muted-foreground">{t(`platform.backups.keys.${view}.body`, { date: when(data.schedule.mariadb) })}</p>
                {saved ? (
                    <p data-keys-test className={readable ? 'igr:mt-1 igr:font-medium igr:text-success' : 'igr:mt-1 igr:text-muted-foreground'}>
                        {readable ? t('platform.backups.keys.readable', { date: when(readable) }) : t('platform.backups.keys.untested')}
                    </p>
                ) : null}
            </div>
        </div>
    );
}

/** «Faltan las llaves: guárdalas así», con los pasos exactos; o qué hacer si la prueba no pudo abrir los datos. */
export function KeysHelp({ data, when }: { data: BackupsPayload; when: When }) {
    const { t } = useTranslation();
    const view = keysView(data);
    if (view !== 'not_encrypted' && view !== 'failed' && view !== 'mismatch') return null;
    const mismatch = view === 'mismatch';
    const readable = data.keys?.readable_at ?? null;
    return (
        <Callout tone={mismatch ? 'danger' : 'warning'} icon={mismatch ? undefined : KeyRound} title={t(`platform.backups.keys.${view}.title`)}>
            <p className="igr:max-w-prose">{t(`platform.backups.keys.${view}.body`)}</p>
            {mismatch && readable ? <p className="igr:mt-1 igr:font-medium igr:text-foreground">{t('platform.backups.keys.lastReadable', { date: when(readable) })}</p> : null}
            <ol className="igr:mt-2 igr:max-w-prose igr:list-decimal igr:space-y-1 igr:pl-5">
                {textList(t(`platform.backups.keys.${mismatch ? 'mismatch' : 'byHand'}.steps`, { returnObjects: true })).map((step) => (
                    <li key={step}>{step}</li>
                ))}
            </ol>
            <CommandLine command={mismatch ? RELOAD_ENV : SHOW_KEYS} />
            {view === 'not_encrypted' ? <p className="igr:mt-2 igr:max-w-prose">{t('platform.backups.keys.not_encrypted.orHere')}</p> : null}
        </Callout>
    );
}

/** Un comando de la consola del servidor, listo para copiar. */
export function CommandLine({ command }: { command: string }) {
    const { t } = useTranslation();
    return (
        <div className="igr:mt-2 igr:flex igr:max-w-2xl igr:items-start igr:gap-2">
            <code className="igr:block igr:min-w-0 igr:flex-1 igr:rounded-md igr:border igr:bg-card igr:px-3 igr:py-2 igr:font-mono igr:text-caption igr:break-all igr:text-foreground">{command}</code>
            <CopyButton value={command} label={t('platform.backups.keys.copy')} />
        </div>
    );
}

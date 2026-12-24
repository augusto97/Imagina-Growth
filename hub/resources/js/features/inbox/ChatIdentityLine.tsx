import { ShieldAlert, ShieldCheck, ShieldQuestionMark } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { HelpTip } from '@/components/ui/help-tip';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { identityLine } from './chatIdentity';
import type { ChatIdentity } from './types';

const ICONS = { proven: ShieldCheck, asked: ShieldQuestionMark, problem: ShieldAlert };
const TONES = { proven: 'igr:text-success-icon', asked: '', problem: 'igr:text-warning-icon' };

/**
 * «Comprobó su correo a las 10:42» en la cabecera de un chat de la web (0.90.0, docs/diseno/conexiones-abiertas.md §6), para saber de un
 * vistazo si ya se le pueden dar sus datos. Con qué correo y hasta cuándo vale, en la ayuda. Sin ancho para todo, lo que se recorta es
 * el sitio de donde llega el chat y no la hora; en el celular va en dos palabras: lo demás está en la conversación.
 */
export function ChatIdentityLine({ identity }: { identity: ChatIdentity }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const line = identityLine(identity, workspace.locale, workspace.timezone);
    const Icon = ICONS[line.tone];
    return (
        <p className={cn('igr:flex igr:max-w-full igr:shrink-0 igr:items-center igr:gap-1 igr:text-caption', line.tone === 'proven' ? 'igr:font-medium igr:text-foreground' : 'igr:text-muted-foreground')} data-testid="chat-identity">
            <Icon className={cn('igr:size-3.5 igr:shrink-0', TONES[line.tone])} aria-hidden />
            <span className={line.short ? 'igr:truncate igr:@max-2xl:sr-only' : 'igr:truncate'}>{t(line.key, line.values)}</span>
            {line.short ? (
                <span className="igr:truncate igr:@2xl:hidden" aria-hidden>
                    {t(line.short)}
                </span>
            ) : null}
            <HelpTip content={t(line.help, line.helpValues)} label={t('chatVerify.line.help')} />
        </p>
    );
}

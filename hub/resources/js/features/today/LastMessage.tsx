import { useTranslation } from 'react-i18next';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatRelative } from '@/lib/format';
import { lastMessageLine } from './logic';
import type { TodayLastMessage } from './types';

/**
 * Lo último que escribió el cliente (K3), recortado por el hub: se responde sabiendo de qué se habla. Lo usan «Hoy» y
 * «Escribirles uno por uno» (K4).
 */
export function LastMessage({ message }: { message: TodayLastMessage | null | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const now = useNow();
    const line = lastMessageLine(message);
    if (!line || !message) return null;
    return (
        <div className="igr:mt-2 igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2">
            <p className="igr:text-caption igr:text-muted-foreground">{t('today.chat.wrote', { when: formatRelative(message.at, workspace.locale, now) })}</p>
            {'text' in line ? (
                <blockquote className="igr:mt-0.5 igr:line-clamp-3 igr:text-support igr:break-words">«{line.text}»</blockquote>
            ) : (
                <p className="igr:mt-0.5 igr:text-support igr:italic">{t(`today.chat.media.${line.media}`)}</p>
            )}
        </div>
    );
}

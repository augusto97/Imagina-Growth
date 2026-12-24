import { Bot } from 'lucide-react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { RecoverButton } from '@/features/channels/OtherAssistant';
import { heldByOther } from './lib';
import type { ConversationDetail } from './types';

/**
 * Otro asistente contesta este chat (0.87.0), por ejemplo el agente de IA de Meta: toma el lugar de la barra de la IA, que aquí no
 * responde. En los demás chats de un número que ya no recibe lo nuevo, avisa que puede no llegar; no, si el negocio reparte los
 * chats a propósito y pidió que no se lo digan más. El editor no se bloquea: una persona puede intentarlo.
 */
export function OtherAssistantNotice({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const titleId = useId();
    const held = heldByOther(c);
    const number = c.account?.other_assistant ?? null;
    if (c.blocked || (!held && (number?.level !== 'all' || number.quiet))) return null;
    return (
        <div
            role="status"
            aria-labelledby={titleId}
            className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1.5 igr:border-b igr:border-warning-line igr:bg-warning-soft igr:px-3 igr:py-2 igr:text-support igr:md:px-4"
        >
            <Bot className="igr:size-4 igr:shrink-0 igr:self-start igr:text-warning-icon igr:mt-0.5" aria-hidden />
            <p className="igr:min-w-0 igr:flex-1 igr:basis-56 igr:text-pretty igr:text-muted-foreground">
                <span id={titleId} className="igr:font-medium igr:text-foreground">
                    {t(held ? 'otherAssistant.chat.title' : 'otherAssistant.card.all')}
                </span>
                {'. '}
                {t(held ? 'otherAssistant.chat.help' : 'otherAssistant.chat.numberHelp')}
            </p>
            <RecoverButton className="igr:max-sm:ml-6" />
        </div>
    );
}

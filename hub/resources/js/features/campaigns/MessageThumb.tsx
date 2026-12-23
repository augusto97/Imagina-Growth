import { Mail, MessageCircle, Smartphone } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useVariableExamples } from '@/features/templates/api';
import { readableExcerpt } from '@/features/templates/content';
import { SMS_SCREEN, SMS_SURFACE, WA_CHAT, WA_SURFACE } from '@/features/templates/waColors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import type { CampaignChannel, ListMessage } from './types';

/** Los ejemplos del catálogo de variables (una sola consulta, guardada para siempre) para leer los textos. */
export function useExamples(): Record<string, string> {
    const { workspace } = useWorkspace();
    return useVariableExamples(workspace.id);
}

/**
 * La miniatura del mensaje de una campaña en la lista (0.61.0): la burbuja de WhatsApp sobre el fondo del chat, el
 * mensaje de texto o el correo con su asunto, con los datos de ejemplo en lugar de las variables. Sin mensaje, el ícono
 * del canal sobre un fondo punteado (todavía falta elegirlo).
 */
export function MessageThumb({ channel, message, examples, className }: { channel: CampaignChannel; message: ListMessage | null | undefined; examples: Record<string, string>; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const text = readableExcerpt(message?.preview ?? null, { business: workspace.name, examples, max: 140 });
    const base = 'igr:relative igr:h-16 igr:w-[92px] igr:shrink-0 igr:overflow-hidden igr:rounded-lg igr:border';
    if (!message) {
        const Icon = channel === 'email' ? Mail : channel === 'sms' ? Smartphone : MessageCircle;
        return (
            <div className={cn(base, 'igr:grid igr:place-items-center igr:border-dashed igr:bg-muted/30 igr:text-muted-foreground', className)} title={t('campaigns.listV2.noMessage')}>
                <Icon className="igr:size-5" aria-hidden />
            </div>
        );
    }
    if (channel === 'email') {
        return (
            <div className={cn(base, 'igr:bg-white igr:p-1.5 igr:text-left igr:dark:bg-slate-100', className)} aria-hidden>
                <div className="igr:mb-1 igr:h-1.5 igr:w-8 igr:rounded-full igr:bg-primary/60" />
                <p className="igr:line-clamp-2 igr:text-[8.5px] igr:leading-[11px] igr:font-semibold igr:text-slate-900">{readableExcerpt(message.subject ?? message.name, { business: workspace.name, examples })}</p>
                <div className="igr:mt-1 igr:space-y-0.5">
                    <div className="igr:h-1 igr:w-full igr:rounded-full igr:bg-slate-200" />
                    <div className="igr:h-1 igr:w-4/5 igr:rounded-full igr:bg-slate-200" />
                    <div className="igr:h-1 igr:w-3/5 igr:rounded-full igr:bg-slate-200" />
                </div>
            </div>
        );
    }
    return (
        <div className={cn(base, channel === 'whatsapp' ? WA_CHAT : SMS_SCREEN, 'igr:p-1.5', className)} aria-hidden>
            <div className={cn('igr:max-w-full igr:rounded-md igr:px-1.5 igr:py-1 igr:shadow-[0_1px_0.5px_rgba(11,20,26,0.13)]', channel === 'whatsapp' ? cn('igr:rounded-tl-none', WA_SURFACE) : cn('igr:rounded-bl-sm', SMS_SURFACE))}>
                <p className="igr:line-clamp-4 igr:text-[8px] igr:leading-[10px] igr:break-words">{text || message.name}</p>
            </div>
        </div>
    );
}

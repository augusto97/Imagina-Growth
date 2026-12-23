import { CircleAlert, CircleCheck, Clock, Mail, PencilLine, Plus, Send } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { SMS_SCREEN, SMS_SURFACE, WA_CHAT, WA_SURFACE } from '@/features/templates/waColors';
import { cn } from '@/lib/cn';
import type { TemplateOption } from '../types';
import { type MetaState, messageParts, metaState, type StepChannel } from './messagePreview';

/*
 * El mensaje del paso en el panel (M3): la burbuja de WhatsApp o del SMS con las variables como fichas legibles, o el
 * correo con su asunto y primeras líneas; en WhatsApp oficial, en qué va la aprobación de Meta; y «Editar mensaje» o
 * «Crear mensaje» sin salir del flujo (el editor de plantillas vuelve a este paso).
 */

const META_STYLE: Record<MetaState, { icon: typeof CircleCheck; tone: string }> = {
    approved: { icon: CircleCheck, tone: 'igr:text-success' },
    pending: { icon: Clock, tone: 'igr:text-warning' },
    rejected: { icon: CircleAlert, tone: 'igr:text-destructive' },
    paused: { icon: CircleAlert, tone: 'igr:text-warning' },
    disabled: { icon: CircleAlert, tone: 'igr:text-destructive' },
    notSent: { icon: Send, tone: 'igr:text-info' },
};

export function MessageText({ text }: { text: string }) {
    const { t } = useTranslation();
    return (
        <>
            {messageParts(t, text).map((p, i) =>
                p.kind === 'text' ? (
                    <span key={i}>{p.text}</span>
                ) : (
                    <span key={i} className="igr:mx-px igr:inline-block igr:rounded igr:bg-black/[0.07] igr:px-1 igr:text-caption igr:font-medium igr:leading-[17px] igr:dark:bg-white/15" data-var="">
                        {p.label}
                    </span>
                ),
            )}
        </>
    );
}

function Bubble({ channel, text }: { channel: StepChannel; text: string }) {
    if (channel === 'sms') {
        return (
            <div className={cn('igr:max-w-[92%] igr:self-start igr:rounded-2xl igr:rounded-bl-sm igr:px-3 igr:py-2 igr:text-support igr:whitespace-pre-wrap igr:break-words', SMS_SURFACE)}>
                <MessageText text={text} />
            </div>
        );
    }
    return (
        <div className={cn('igr:max-w-[92%] igr:self-start igr:rounded-lg igr:rounded-tl-none igr:px-2.5 igr:py-1.5 igr:text-support igr:whitespace-pre-wrap igr:break-words igr:shadow-[0_1px_0.5px_rgba(11,20,26,0.13)]', WA_SURFACE)}>
            <MessageText text={text} />
        </div>
    );
}

export function MetaStatusLine({ template, official }: { template: TemplateOption; official: boolean }) {
    const { t } = useTranslation();
    const state = metaState(template);
    if (state === null || !official) return null;
    const { icon: Icon, tone } = META_STYLE[state];
    return (
        <p className={cn('igr:flex igr:items-start igr:gap-1.5 igr:text-support igr:leading-snug', tone)}>
            <Icon className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
            <span>
                {t(`flows.stepMessage.meta.${state}`)}
                {state === 'rejected' && template.wa_rejected_reason ? ` ${t('flows.stepMessage.meta.reason', { reason: template.wa_rejected_reason })}` : ''}
            </span>
        </p>
    );
}

interface Props {
    channel: StepChannel;
    template: TemplateOption | undefined;
    /** El WhatsApp del espacio de trabajo es oficial (Meta revisa las plantillas). */
    official: boolean;
    readOnly: boolean;
    creating?: boolean;
    onEdit?: (templateId: string) => void;
    onCreate?: () => void;
}

export function StepMessage({ channel, template, official, readOnly, creating = false, onEdit, onCreate }: Props) {
    const { t } = useTranslation();
    const text = template?.preview ?? null;

    return (
        <section aria-label={t('flows.stepMessage.title')} className="igr:space-y-2">
            <h3 className="igr:text-support igr:font-medium">{t('flows.stepMessage.title')}</h3>
            {template ? (
                <>
                    {channel === 'email' ? (
                        <div className="igr:overflow-hidden igr:rounded-lg igr:border igr:bg-card">
                            <div className="igr:flex igr:items-center igr:gap-2 igr:border-b igr:bg-muted/40 igr:px-3 igr:py-2">
                                <Mail className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                <p className="igr:line-clamp-2 igr:min-w-0 igr:text-support igr:font-semibold igr:break-words">{template.subject ? <MessageText text={template.subject} /> : t('flows.stepMessage.noSubject')}</p>
                            </div>
                            <p className="igr:line-clamp-4 igr:px-3 igr:py-2 igr:text-support igr:leading-[18px] igr:whitespace-pre-line igr:text-muted-foreground">
                                {text ? <MessageText text={text} /> : t('flows.stepMessage.noText')}
                            </p>
                        </div>
                    ) : (
                        <div className={cn('igr:flex igr:flex-col igr:rounded-lg igr:p-2.5', channel === 'whatsapp' ? WA_CHAT : cn('igr:border', SMS_SCREEN))}>
                            {text ? <Bubble channel={channel} text={text} /> : <p className="igr:text-support igr:text-slate-600 igr:dark:text-slate-300">{t('flows.stepMessage.noText')}</p>}
                        </div>
                    )}
                    <MetaStatusLine template={template} official={official} />
                    {!readOnly ? (
                        <div className="igr:flex igr:flex-wrap igr:gap-2">
                            <Button type="button" size="sm" variant="outline" onClick={() => onEdit?.(template.id)}>
                                <PencilLine />
                                {t('flows.stepMessage.edit')}
                            </Button>
                            <Button type="button" size="sm" variant="ghost" disabled={creating} onClick={onCreate}>
                                <Plus />
                                {t('flows.stepMessage.createOther')}
                            </Button>
                        </div>
                    ) : null}
                </>
            ) : (
                <div className="igr:space-y-2 igr:rounded-lg igr:bg-muted/60 igr:p-3">
                    <p className="igr:text-support igr:text-muted-foreground">{t('flows.stepMessage.empty')}</p>
                    {!readOnly ? (
                        <Button type="button" size="sm" variant="soft" disabled={creating} onClick={onCreate}>
                            <Plus />
                            {creating ? t('flows.stepMessage.creating') : t('flows.stepMessage.create')}
                        </Button>
                    ) : null}
                </div>
            )}
        </section>
    );
}

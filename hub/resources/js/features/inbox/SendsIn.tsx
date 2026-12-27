import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { MAX_PARTS, type SendPlan } from './textParts';

/**
 * «Saldrá en 2 mensajes» o, si pasa de los que salen seguidos, cuántas letras recortar (0.85.0). Nada si va en uno solo. Con `id`
 * es el contador de un campo (`aria-describedby`): al lector de pantalla le avisa `SendsInStatus`, no cada letra.
 */
export function SendsIn({ plan, id, short = false, className }: { plan: SendPlan | null; id?: string; short?: boolean; className?: string }) {
    const { t } = useTranslation();
    if (!plan?.split) return null;
    const over = plan.over > 0;
    return (
        <span id={id} aria-hidden={id !== undefined || undefined} className={cn('igr:text-caption igr:tabular-nums', over ? 'igr:font-medium igr:text-destructive' : 'igr:text-muted-foreground', className)}>
            {over && plan.mail ? t('inboxEmail.reply.trim', { count: plan.over }) : over ? t(short ? 'inbox.composer.trim' : 'inbox.composer.trimWhy', { count: plan.over, max: MAX_PARTS }) : t('inbox.composer.split', { count: plan.messages })}
        </span>
    );
}

/** Lo mismo para el lector de pantalla: habla cuando cambia en cuántos sale o si se pasa. */
export function SendsInStatus({ plan }: { plan: SendPlan | null }) {
    const { t } = useTranslation();
    return (
        <span role="status" className="igr:sr-only">
            {!plan?.split ? '' : plan.over > 0 ? (plan.mail ? t('inboxEmail.reply.tooLong') : t('inbox.composer.tooLong', { max: MAX_PARTS })) : t('inbox.composer.split', { count: plan.messages })}
        </span>
    );
}

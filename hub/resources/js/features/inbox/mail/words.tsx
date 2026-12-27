import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import type { MailPerson, MailReason, OtherMailRow } from './api';

/* Cómo se dice lo de «Otros correos» (0.96.0) en la lista y en la hoja. */

/** Quién: su nombre y, si no lo trae, su correo. */
export const personName = (who: MailPerson): string => who.name ?? who.email;

/** De qué dominio dice ser: «gmail.com». */
export const domainOf = (email: string): string => email.split('@')[1] ?? email;

/** Un enlace por el sitio y la página a los que lleva, sin lo que sigue: en un boletín todos son del mismo sitio. */
export function linkLabel({ host, url }: { host: string; url: string }): string {
    const path = url.replace(/^https?:\/\/[^/?#]*/i, '').replace(/[?#].*$/, '');
    return host + path.replace(/\/+$/, '');
}

/** Por qué no fue un chat. Solo resalta lo que conviene no tocar sin mirar. */
export function ReasonBadge({ reason, className }: { reason: MailReason; className?: string }) {
    const { t } = useTranslation();
    return (
        <Badge variant={reason === 'spam' || reason === 'virus' ? 'warning' : 'secondary'} className={className}>
            {t(`otherMail.reason.${reason}`)}
        </Badge>
    );
}

export function useMailWords(row: OtherMailRow): { who: string; email: string | null; subject: string } {
    const { t } = useTranslation();
    return {
        who: row.from ? personName(row.from) : t('otherMail.nobody'),
        email: row.from?.name ? row.from.email : null,
        subject: row.subject.trim() === '' ? t('otherMail.noSubject') : row.subject,
    };
}

import { Share2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button, type ButtonProps } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import type { PaymentLink } from './api';

const canShare = () => typeof navigator.share === 'function';
const whatsapp = (text: string, url: string) => `https://wa.me/?text=${encodeURIComponent(`${text} ${url}`)}`;

/** Abre lo que ofrece el celular para compartir y, donde no existe, WhatsApp para elegir a quién. Cerrarlo sin compartir no es un error. */
export function share(text: string, url: string): void {
    if (canShare()) void navigator.share({ text, url }).catch(() => undefined);
    else window.open(whatsapp(text, url), '_blank', 'noopener');
}

/** «Limpieza: $120.000. Puedes pagarlo aquí:», lo que acompaña al enlace. */
export function useShareText() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (link: Pick<PaymentLink, 'concept' | 'amount' | 'currency'>) => t('common.sharePay', { concept: link.concept, amount: formatMoney(link.amount, link.currency, workspace.locale) });
}

/** «Compartir» un enlace de pago que no salió por el chat (0.84.0), con el mensaje ya escrito. */
export function ShareLink({ link, url, variant }: { link: Pick<PaymentLink, 'concept' | 'amount' | 'currency'>; url: string; variant?: ButtonProps['variant'] }) {
    const { t } = useTranslation();
    const text = useShareText()(link);
    const content = (
        <>
            <Share2 aria-hidden />
            {t('common.share')}
        </>
    );
    return canShare() ? (
        <Button variant={variant} onClick={() => share(text, url)}>
            {content}
        </Button>
    ) : (
        <Button asChild variant={variant}>
            <a href={whatsapp(text, url)} target="_blank" rel="noopener noreferrer">
                {content}
            </a>
        </Button>
    );
}

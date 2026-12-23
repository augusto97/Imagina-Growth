import { useTranslation } from 'react-i18next';
import { focusMain } from '@/lib/focus';

/**
 * Lo primero que encuentra el teclado (0.84.0): ir directo al contenido sin pasar por el menú. Está fuera de la vista hasta que recibe el
 * foco; ahí sale como un botón encima de la esquina. Con un chat abierto, la bandeja suma el suyo («Ir a la caja de escribir»).
 */
export function SkipLinks() {
    const { t } = useTranslation();
    return (
        <a
            href="#igr-main"
            className="igr:sr-only igr:focus:not-sr-only igr:focus:fixed igr:focus:top-3 igr:focus:left-3 igr:focus:z-[70] igr:focus:rounded-lg igr:focus:bg-primary igr:focus:px-4 igr:focus:py-2.5 igr:focus:text-body igr:focus:font-medium igr:focus:text-primary-foreground igr:focus:shadow-lg"
            onClick={(e) => {
                e.preventDefault();
                focusMain();
            }}
        >
            {t('ui.skip.content')}
        </a>
    );
}

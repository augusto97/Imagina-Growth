import { ChevronRight, Mail } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { InboxAccount } from '../types';

/*
 * Cómo se llega a «Otros correos» desde la lista de chats (0.96.0): está donde se busca lo que no se ve, sin un número ni un punto que pida mirarlo.
 */

/** ¿El negocio recibe correos? */
export const receivesMail = (accounts: readonly InboxAccount[] | undefined): boolean => accounts?.some((a) => a.channel === 'email') ?? false;

export const otherMailPath = (ws: string, q = ''): string => `/w/${ws}/bandeja/otros-correos${q === '' ? '' : `?q=${encodeURIComponent(q)}`}`;

/** En «Más», debajo de las vistas. */
export function OtherMailItem() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <>
            <DropdownMenuSeparator />
            <DropdownMenuItem asChild>
                <Link to={otherMailPath(workspace.id)}>
                    <Mail aria-hidden />
                    {t('otherMail.title')}
                </Link>
            </DropdownMenuItem>
        </>
    );
}

/** En la hoja de vistas y filtros del celular. */
export function OtherMailRowLink() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Link to={otherMailPath(workspace.id)} className="igr:flex igr:min-h-11 igr:items-center igr:gap-2.5 igr:border-t igr:pt-3 igr:text-support igr:font-medium">
            <Mail className="igr:size-4 igr:text-muted-foreground" aria-hidden />
            <span className="igr:flex-1">{t('otherMail.title')}</span>
            <ChevronRight className="igr:size-4 igr:text-muted-foreground" aria-hidden />
        </Link>
    );
}

/** Al no encontrar un chat: puede ser un correo que no abrió ninguno. */
export function FindInOtherMail({ q }: { q: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <p className="igr:text-support igr:text-muted-foreground">
            {t('otherMail.find')}{' '}
            <Link to={otherMailPath(workspace.id, q)} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                {t('otherMail.findOpen')}
            </Link>
        </p>
    );
}

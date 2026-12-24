import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button, type ButtonProps } from '@/components/ui/button';
import type { PortableKind } from '@/features/agency/api';
import { rememberSupportOrigin } from '@/features/agency/support';
import { useWorkspace } from '@/hooks/useWorkspace';
import { piecePath } from './path';

/** «Abrir en su cuenta» (0.94.0): el editor de esa pieza en el cliente. «Volver a la agencia» regresa a este mismo panel. */
export function OpenThere({ client, kind, piece, ...button }: { client: { id: string; name: string }; kind: PortableKind; piece: string } & Pick<ButtonProps, 'variant' | 'className'>) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const label = t('agencyRollout.act.open');
    return (
        <Button asChild size="sm" {...button}>
            <Link to={piecePath(client.id, kind, piece)} onClick={() => rememberSupportOrigin(workspace.id)} aria-label={`${label}: ${client.name}`}>
                {label}
            </Link>
        </Button>
    );
}

import { Lock } from 'lucide-react';
import { useContext } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { useMembers } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { WorkspaceContext } from '@/hooks/useWorkspace';

/** Cuántas personas se nombran: con más, la frase deja de servir. */
const NAMES = 3;

/** «Laura Dueña o Beto Admin»: quién administra el negocio, el dueño primero. Vacío mientras carga, si falló o si no hay nadie. */
export function useAdministrators(ws: string): string {
    const { i18n } = useTranslation();
    const people = useMembers(ws).data?.members ?? [];
    const names = [...people.filter((m) => m.role === 'owner'), ...people.filter((m) => m.role === 'admin')].slice(0, NAMES).map((m) => m.name);
    return new Intl.ListFormat(i18n.language, { type: 'disjunction' }).format(names);
}

/**
 * Lo que el rol de la persona no ve (0.84.0, P20): qué pasa, a quién pedírselo por su nombre y una salida. No es un error, así que no
 * va en rojo ni ofrece «Reintentar»: volver a pedirlo da lo mismo. `reason`: por qué, cuando el hub lo explica.
 */
export function NoAccess({ reason }: { reason?: string | undefined }) {
    const { t } = useTranslation();
    const ctx = useContext(WorkspaceContext);
    return (
        <div role="status" className="igr:flex igr:items-start igr:gap-3 igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:text-support igr:shadow-xs igr:sm:p-5">
            <Lock className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            <div className="igr:min-w-0">
                <p className="igr:font-semibold igr:text-foreground">{t('errors.noAccess.title')}</p>
                <p className="igr:mt-1 igr:max-w-prose igr:text-muted-foreground">{reason ?? (ctx ? <AskWhom ws={ctx.workspace.id} /> : t('errors.noAccess.bodyNoNames'))}</p>
                <Button asChild variant="outline" size="sm" className="igr:mt-3">
                    <Link to={ctx ? `/w/${ctx.workspace.id}` : '/'}>{t('errors.noAccess.home')}</Link>
                </Button>
            </div>
        </div>
    );
}

function AskWhom({ ws }: { ws: string }) {
    const { t } = useTranslation();
    const names = useAdministrators(ws);
    return names === '' ? t('errors.noAccess.bodyNoNames') : t('errors.noAccess.body', { names });
}

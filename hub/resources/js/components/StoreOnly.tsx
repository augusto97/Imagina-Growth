import { ArrowRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { useWorkspace } from '@/hooks/useWorkspace';

/**
 * Una pantalla que solo sirve con una tienda en línea, abierta en un negocio que no la tiene (0.84.0): el menú y ⌘K ya no la ofrecen,
 * pero un enlace guardado sí llega. Dice por qué no aplica y a dónde ir, en lugar de mostrar ajustes que no harían nada.
 */
export function StoreOnly() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card>
            <EmptyState
                illustration="web"
                title={t('common.storeOnly.title')}
                description={t('common.storeOnly.body')}
                action={
                    <Button asChild variant="outline">
                        <Link to={`/w/${workspace.id}/estrategias`}>
                            {t('common.storeOnly.action')}
                            <ArrowRight aria-hidden />
                        </Link>
                    </Button>
                }
            />
        </Card>
    );
}

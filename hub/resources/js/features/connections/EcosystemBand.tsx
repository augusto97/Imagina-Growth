import { ArrowRight, Plug } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { useIntegrations } from '@/features/integrations/api';
import { connectedProducts } from '@/features/integrations/ecosystem';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';

/**
 * Ecosistema primero (0.34.0, revisión de módulos A14): arriba en Conexiones, los productos de Imagina que se conectan
 * sin copiar claves (CRM, Base, Reports…), con cuántos están conectados y el paso a «API e integraciones». Solo para
 * quien administra la API (quien llama).
 */
export function EcosystemBand({ className }: { className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const overview = useIntegrations(workspace.id);
    if (!overview.data) return null;
    const presets = overview.data.ecosystem;
    const on = connectedProducts(presets);
    const names = new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(presets.filter((p) => p.connected).map((p) => p.name));
    return (
        <Card className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-4 igr:p-4', className)} data-testid="ecosystem-band">
            <IconTile icon={Plug} tone="brand" />
            {/* En el celular el botón baja a su línea en lugar de dejar el texto en una columna angosta (0.59.0). */}
            <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                <p className="igr:text-support igr:font-semibold">{t('connections.hub.ecosystem.title')}</p>
                <p className="igr:text-support igr:text-muted-foreground">
                    {on > 0 ? t('connections.hub.ecosystem.connected', { count: on, names }) : t('connections.hub.ecosystem.none')}
                </p>
            </div>
            <Button size="sm" variant={on > 0 ? 'outline' : 'default'} asChild>
                <Link to={`/w/${workspace.id}/integraciones`}>
                    {on > 0 ? t('connections.hub.ecosystem.manage') : t('connections.hub.ecosystem.connect')}
                    <ArrowRight aria-hidden />
                </Link>
            </Button>
        </Card>
    );
}

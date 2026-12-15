import { BellRing } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { useWorkspace } from '@/hooks/useWorkspace';

/** La entrada a «Avisos del navegador» desde Popups y formularios (solo tiendas): qué logra y el botón, sin pedir datos. */
export function PushEntry() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card data-push-entry className="igr:flex igr:flex-col igr:gap-3 igr:p-4 igr:sm:flex-row igr:sm:items-center igr:sm:p-5">
            <IconTile icon={BellRing} tone="orange" />
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:font-semibold igr:text-foreground">{t('webPush.entry.title')}</p>
                <p className="igr:text-support igr:text-muted-foreground">{t('webPush.entry.body')}</p>
            </div>
            <Button asChild variant="outline" size="sm">
                <Link to={`/w/${workspace.id}/en-el-sitio/avisos-del-navegador`}>{t('webPush.entry.action')}</Link>
            </Button>
        </Card>
    );
}

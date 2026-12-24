import { useTranslation } from 'react-i18next';
import { Link, useLocation, useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { LockedState } from '@/components/ui/locked-state';
import { PageHeader } from '@/components/ui/misc';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { CaseRules } from './CaseRules';
import { CaseFormSettings } from './form/CaseFormSettings';

/**
 * Los ajustes de los casos (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.7): cómo se atienden (`casos/ajustes`) y la página pública para recibirlos
 * (`casos/formulario`). Cada pestaña es una dirección con su propio «Guardar»: así nunca hay dos a la vista, y al cambiar se pregunta por lo que
 * esté sin guardar. Las dos direcciones son la misma pantalla (`routes.tsx`): con las flechas del teclado, el foco se queda en las pestañas.
 */
export function CaseSettingsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const allowed = useCan('manageInbox');
    const { pathname } = useLocation();
    const navigate = useNavigate();
    const base = `/w/${workspace.id}/casos`;
    const tab = /\/formulario\/?$/.test(pathname) ? 'page' : 'rules';
    return (
        <>
            <PageHeader title={t('cases.settings.title')} description={t('cases.settings.description')} />
            {allowed ? (
                <Tabs value={tab} onValueChange={(next) => void navigate(`${base}/${next === 'page' ? 'formulario' : 'ajustes'}`)}>
                    <TabsList aria-label={t('cases.settings.title')}>
                        <TabsTrigger value="rules">{t('cases.settings.tabs.rules')}</TabsTrigger>
                        <TabsTrigger value="page">{t('cases.settings.tabs.page')}</TabsTrigger>
                    </TabsList>
                    <TabsContent value="rules">
                        <CaseRules />
                    </TabsContent>
                    <TabsContent value="page">
                        <CaseFormSettings
                            kindsAction={
                                <Button asChild variant="link" size="sm" className="igr:px-0">
                                    <Link to={`${base}/ajustes`}>{t('cases.settings.goKinds')}</Link>
                                </Button>
                            }
                        />
                    </TabsContent>
                </Tabs>
            ) : (
                <LockedState title={t('cases.settings.forbiddenTitle')} description={t('cases.settings.forbidden')} />
            )}
        </>
    );
}

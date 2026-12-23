import { Building2, Library, Plus, Wand2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { PageHeader } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { CHANNELS } from './api';
import { BusinessProfileDialog } from './TemplateDialogs';
import { TemplateGallery } from './TemplateGallery';
import { CHANNEL_ICON } from './TemplateItems';
import { TemplateList } from './TemplateList';

/** Plantillas (modulos.md M08): las tuyas, con la aprobación de Meta en palabras, y la galería por objetivo. */
export function TemplatesPage() {
    const { t } = useTranslation();
    const [params, setParams] = useSearchParams();
    // `?tab=biblioteca` (de antes) abre la galería.
    const tab = params.get('tab') === 'galeria' || params.get('tab') === 'biblioteca' ? 'gallery' : 'mine';
    const canEdit = useCan('manageMarketing');
    const canManage = useCan('manageWorkspace');
    const { workspace } = useWorkspace();
    // «Crear con IA» ya no está en el menú (0.34.0, M13): su página (lo creado y el tono de la marca) se abre desde aquí.
    const aiOn = workspace.modules == null || workspace.modules.includes('ai');
    const [profileOpen, setProfileOpen] = useState(false);
    const goGallery = () => setParams({ tab: 'galeria' }, { replace: true });

    return (
        <>
            <PageHeader
                title={t('templates.title')}
                description={t('templates.description')}
                actions={
                    <>
                        {aiOn ? (
                            <Button asChild variant="outline">
                                <Link to={`/w/${workspace.id}/copiloto`}>
                                    <Wand2 />
                                    {t('nav.copilot')}
                                </Link>
                            </Button>
                        ) : null}
                        {canEdit ? (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button>
                                        <Plus />
                                        {t('templates.new')}
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    <DropdownMenuItem onSelect={goGallery}>
                                        <Library />
                                        {t('templates.gallery.fromGallery')}
                                    </DropdownMenuItem>
                                    <DropdownMenuSeparator />
                                    {CHANNELS.map((c) => {
                                        const Icon = CHANNEL_ICON[c];
                                        return (
                                            <DropdownMenuItem key={c} asChild>
                                                <Link to={`/w/${workspace.id}/plantillas/nueva?canal=${c}`}>
                                                    <Icon />
                                                    {t('templates.newBlank', { channel: t(`templates.channels.${c}`) })}
                                                </Link>
                                            </DropdownMenuItem>
                                        );
                                    })}
                                </DropdownMenuContent>
                            </DropdownMenu>
                        ) : null}
                        <MoreMenu label={t('templates.more')}>
                            <DropdownMenuItem onSelect={() => setProfileOpen(true)}>
                                <Building2 />
                                {t('templates.business.open')}
                            </DropdownMenuItem>
                        </MoreMenu>
                    </>
                }
            />
            <Tabs value={tab} onValueChange={(v) => setParams(v === 'gallery' ? { tab: 'galeria' } : {}, { replace: true })}>
                <TabsList>
                    <TabsTrigger value="mine">{t('templates.tabs.mine')}</TabsTrigger>
                    <TabsTrigger value="gallery">{t('templates.tabs.gallery')}</TabsTrigger>
                </TabsList>
                <TabsContent value="mine">
                    <TemplateList onGoGallery={goGallery} />
                </TabsContent>
                <TabsContent value="gallery">
                    <TemplateGallery />
                </TabsContent>
            </Tabs>
            <BusinessProfileDialog open={profileOpen} onOpenChange={setProfileOpen} canManage={canManage} />
        </>
    );
}

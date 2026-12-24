import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/ui/empty-state';
import { ErrorState } from '@/components/ui/misc';
import { SkeletonCard } from '@/components/ui/skeleton';
import { SourceDialog } from '@/features/agent/KnowledgeTab';
import { useKnowledge } from '@/features/agent/knowledgeApi';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useChooseHelp, useHelpItems, useHelpPage } from './api';
import { ChooseDialog, type Choosing } from './ChooseDialog';
import { InStoreCard } from './InStoreCard';
import { Preview } from './Preview';
import { SearchesCard } from './SearchesCard';
import { ShownCard } from './ShownCard';
import { StatusCard } from './StatusCard';

/**
 * «Página de ayuda» en «Lo que sabe» (0.91.0, docs/diseno/casos-pqr-ayuda.md §6): una parte de lo que el agente ya sabe, publicada para que
 * un cliente encuentre la respuesta sin escribir. La primera vez dice para qué sirve y empieza por elegir; después, a la izquierda lo que se
 * cambia y a la derecha la página de verdad. Todo se guarda al tocarlo.
 */
export function HelpPagePart() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const page = useHelpPage(workspace.id);
    const items = useHelpItems(workspace.id);
    const choose = useChooseHelp(workspace.id);
    const [choosing, setChoosing] = useState<Choosing | null>(null);
    const [editing, setEditing] = useState<{ id: string; show: boolean } | null>(null);

    if (blockedByError(page)) return <ErrorState error={page.error} onRetry={() => void page.refetch()} />;
    if (blockedByError(items)) return <ErrorState error={items.error} onRetry={() => void items.refetch()} />;
    if (!page.data || !items.data) {
        return (
            <div className="igr:space-y-4">
                <SkeletonCard />
                <SkeletonCard />
            </div>
        );
    }
    const data = page.data;
    const all = items.data.items;
    const fresh = !data.settings.on && all.every((item) => item.state === 'off');
    /** Lo que buscaron y el agente ya sabe: se muestra de una vez, o se lee antes si parece del equipo. */
    const showKnown = (id: string) => {
        const item = all.find((x) => x.id === id);
        if (item && item.findings.length > 0) return setChoosing({ reading: id });
        choose.mutate([{ id, show: true }], { onSuccess: ({ pending }) => (pending.length > 0 ? setChoosing({ reading: id }) : toast.success(t(data.settings.on ? 'helpPage.choose.shown' : 'helpPage.choose.ready', { count: 1 }))) });
    };

    return (
        <div className="igr:space-y-4">
            <StaleLine query={[page, items]} />
            {fresh ? (
                <EmptyState
                    illustration="web"
                    as="h2"
                    title={t('helpPage.intro.title')}
                    description={all.length === 0 ? t('helpPage.intro.nothing') : t('helpPage.intro.body')}
                    steps={all.length === 0 ? undefined : [t('helpPage.intro.steps.choose'), t('helpPage.intro.steps.look'), t('helpPage.intro.steps.publish')]}
                    action={
                        !data.can_manage ? undefined : all.length === 0 ? (
                            <Button asChild>
                                <Link to={`/w/${workspace.id}/bandeja/agente?seccion=conocimiento`}>{t('helpPage.intro.write')}</Link>
                            </Button>
                        ) : (
                            <Button type="button" onClick={() => setChoosing({})}>
                                {t('helpPage.shown.choose')}
                            </Button>
                        )
                    }
                />
            ) : (
                <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_23rem]">
                    <div className="igr:min-w-0 igr:space-y-4">
                        <StatusCard page={data} />
                        <ShownCard page={data} items={all} onChoose={() => setChoosing({})} onRead={(id) => setChoosing(id === undefined ? { review: true } : { reading: id })} onEdit={(item) => setEditing({ id: item.id, show: false })} />
                        <SearchesCard published={data.settings.on} canManage={data.can_manage} onShow={showKnown} />
                        <InStoreCard page={data} />
                    </div>
                    <Preview page={data} items={all} />
                </div>
            )}
            {choosing ? (
                <ChooseDialog items={all} topics={data.settings.topics} published={data.settings.on} start={choosing} onEdit={(item) => setEditing({ id: item.id, show: true })} onClose={() => setChoosing(null)} />
            ) : null}
            {editing ? <EditAnswer id={editing.id} show={editing.show} onClose={() => setEditing(null)} /> : null}
        </div>
    );
}

/** La misma ventana de la biblioteca: se corrige en un lugar. `show`: se abrió para mostrarla. */
function EditAnswer({ id, show, onClose }: { id: string; show: boolean; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const knowledge = useKnowledge(workspace.id);
    const source = knowledge.data?.sources.find((x) => x.id === id);
    const gone = blockedByError(knowledge) || (knowledge.data !== undefined && !knowledge.isFetching && source === undefined);
    useEffect(() => {
        if (!gone) return;
        toast.error(t('errors.byCode.not_found'));
        onClose();
    }, [gone, onClose, t]);
    return knowledge.data && source ? <SourceDialog kind={source.kind} source={source} help={show} limits={knowledge.data.limits} onClose={onClose} /> : null;
}

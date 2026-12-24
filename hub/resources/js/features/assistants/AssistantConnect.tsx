import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Card, CardHeading } from '@/components/ui/card';
import { CopyField } from '@/components/ui/copy-field';
import { Fold } from '@/components/ui/fold';
import { SegmentedControl } from '@/components/ui/segmented';
import { GuideBullets, GuideLinks, GuideProblems } from '@/features/guides/GuideParts';
import { CONNECTION_LINKS, problemList, textList } from '@/features/guides/model';
import { useWorkspace } from '@/hooks/useWorkspace';
import { exampleKinds } from './examples';

const GUIDE = 'guides.connections.mcp';

/**
 * Cómo se conecta Claude o ChatGPT con el negocio (0.84.0; con ChatGPT, los leads y las tareas desde la 0.90.0): la dirección, que es la
 * misma para los dos, los pasos de cada uno y, al lado, qué pedirle. Sale en API e integraciones y en el estudio del agente, donde también
 * la ve un asesor: cada persona conecta el suyo y puede lo mismo que en el panel. `children`, lo propio de cada pantalla, plegado abajo.
 */
export function AssistantConnect({ url, inPlan, children }: { url: string; inPlan: boolean; children?: ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [app, setApp] = useState<'claude' | 'chatgpt'>('claude');
    const list = (key: string) => textList(t(key, { returnObjects: true }));
    const claude = app === 'claude';
    const need = claude ? [...list(`${GUIDE}.need`), ...list(`${GUIDE}.notes`)] : list('assistants.chatgpt.notes');
    const problems = problemList(t(`${GUIDE}.problems`, { returnObjects: true })).filter((p) => claude || !(p.only ?? []).includes('claude'));

    return (
        <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,19rem)]">
            <Card className="igr:overflow-hidden">
                <CardHeading title={t('assistants.title')} description={t('assistants.description')} action={inPlan ? null : <Badge variant="warning">{t('assistants.notInPlan')}</Badge>} />
                <div className="igr:space-y-4 igr:px-4 igr:pb-5 igr:text-support igr:sm:px-5">
                    <CopyField label={t('assistants.url')} value={url} mono />
                    <SegmentedControl
                        value={app}
                        onChange={setApp}
                        label={t('assistants.which')}
                        options={[
                            { value: 'claude', label: 'Claude' },
                            { value: 'chatgpt', label: 'ChatGPT' },
                        ]}
                    />
                    <ol className="igr:list-decimal igr:space-y-1.5 igr:pl-5 igr:marker:font-semibold igr:marker:text-muted-foreground">
                        {list(claude ? `${GUIDE}.steps` : 'assistants.chatgpt.steps').map((s) => (
                            <li key={s}>{s}</li>
                        ))}
                    </ol>
                    {claude ? <GuideLinks links={CONNECTION_LINKS.mcp ?? []} /> : null}
                </div>
                <Fold label={t('guides.ui.connection.problems')} className="igr:border-t">
                    <div className="igr:space-y-4 igr:px-4 igr:pt-1 igr:pb-5 igr:sm:px-5">
                        <GuideBullets items={need} />
                        {/* El enlace a los conectores ya está arriba: aquí solo se dice qué hacer. */}
                        <GuideProblems problems={problems.map((p) => ({ ...p, links: [] }))} />
                    </div>
                </Fold>
                {children}
            </Card>
            <Card>
                <CardHeading title={t('assistants.ask.title')} description={t('assistants.ask.hint')} />
                <ul className="igr:space-y-2.5 igr:px-4 igr:pb-4 igr:text-support igr:sm:px-5 igr:sm:pb-5">
                    {exampleKinds(workspace)
                        .flatMap((kind) => list(`assistants.ask.${kind}`))
                        .map((q) => (
                            <li key={q} className="igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2">
                                {q}
                            </li>
                        ))}
                </ul>
            </Card>
        </div>
    );
}

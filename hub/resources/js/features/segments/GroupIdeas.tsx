import { CakeSlice, Flame, Hourglass, MessageCircle, MessageCircleQuestion, Plus, ShoppingBag, UserRoundSearch, type LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { useSegmentPreview } from './api';
import { groupIdeas, type GroupIdea, type IdeaKey } from './ideas';
import type { DuplicateState } from './SegmentBuilderPage';

const LOOK: Record<IdeaKey, { icon: LucideIcon; tone: IconTone }> = {
    oneOrder: { icon: ShoppingBag, tone: 'emerald' },
    lapsed: { icon: Hourglass, tone: 'amber' },
    askedNoPurchase: { icon: MessageCircleQuestion, tone: 'sky' },
    whatsapp: { icon: MessageCircle, tone: 'emerald' },
    wroteNoLead: { icon: UserRoundSearch, tone: 'violet' },
    birthday: { icon: CakeSlice, tone: 'rose' },
    hotLeads: { icon: Flame, tone: 'orange' },
};

/**
 * «Ideas para empezar» (0.61.0): sin grupos propios, en lugar de un dibujo, grupos útiles con cuántas personas entrarían
 * hoy (la vista previa del hub). «Crear este grupo» abre el constructor con las condiciones puestas para revisarlas.
 */
export function GroupIdeas({ store, services }: { store: boolean; services: boolean }) {
    const { t } = useTranslation();
    const ideas = groupIdeas(store, services);
    return (
        <section aria-labelledby="ideas-grupos" className="igr:mb-5">
            <div className="igr:mb-3 igr:flex igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-2">
                <div>
                    <h2 id="ideas-grupos" className="igr:text-body igr:font-semibold igr:tracking-tight">
                        {t('segments.ideas.title')}
                    </h2>
                    <p className="igr:text-support igr:text-muted-foreground">{t('segments.ideas.help')}</p>
                </div>
            </div>
            <div className="igr:-mx-4 igr:flex igr:snap-x igr:snap-mandatory igr:gap-3 igr:overflow-x-auto igr:px-4 igr:pb-1 igr:sm:mx-0 igr:sm:grid igr:sm:grid-cols-2 igr:sm:overflow-visible igr:sm:px-0 igr:sm:pb-0 igr:xl:grid-cols-4">
                {ideas.map((idea) => (
                    <IdeaCard key={idea.key} idea={idea} />
                ))}
            </div>
        </section>
    );
}

function IdeaCard({ idea }: { idea: GroupIdea }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const preview = useSegmentPreview(workspace.id, idea.definition);
    const look = LOOK[idea.key];
    const name = t(`segments.ideas.${idea.key}.name`);
    const create = () => {
        const state: DuplicateState = { idea: { name, description: t(`segments.ideas.${idea.key}.help`), definition: idea.definition } };
        void navigate(`/w/${workspace.id}/segmentos/nuevo`, { state });
    };

    return (
        <Card className="igr:flex igr:w-[78%] igr:shrink-0 igr:snap-start igr:flex-col igr:p-4 igr:sm:w-auto">
            <div className="igr:flex igr:items-start igr:justify-between igr:gap-3">
                <IconTile icon={look.icon} tone={look.tone} size="sm" />
                <div className="igr:text-right" aria-live="polite">
                    {preview.isPending ? (
                        <Skeleton className="igr:ml-auto igr:h-6 igr:w-14" />
                    ) : preview.isError ? (
                        <span className="igr:text-caption igr:text-muted-foreground">—</span>
                    ) : (
                        <span className="igr:text-section igr:leading-6 igr:font-semibold igr:tabular-nums">{formatNumber(preview.data.count, workspace.locale)}</span>
                    )}
                    <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('segments.ideas.today')}</span>
                </div>
            </div>
            <p className="igr:mt-3 igr:text-support igr:font-medium">{name}</p>
            <p className="igr:mt-0.5 igr:line-clamp-2 igr:text-caption igr:text-muted-foreground">{t(`segments.ideas.${idea.key}.help`)}</p>
            <Button size="sm" variant="soft" className="igr:mt-3 igr:self-start" onClick={create}>
                <Plus />
                {t('segments.ideas.create')}
            </Button>
        </Card>
    );
}

/**
 * En el constructor de un grupo nuevo, mientras no hay condiciones (0.61.0): las mismas ideas en una lista compacta al
 * lado, con su cifra de hoy. Elegir una pone sus condiciones (y su nombre, si todavía no tiene).
 */
export function IdeaPicker({ store, services, onPick }: { store: boolean; services: boolean; onPick: (idea: { name: string; description: string; definition: GroupIdea['definition'] }) => void }) {
    const { t } = useTranslation();
    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:border-b igr:px-4 igr:py-3">
                <p className="igr:text-support igr:font-semibold">{t('segments.ideas.pickTitle')}</p>
                <p className="igr:text-caption igr:text-muted-foreground">{t('segments.ideas.pickHelp')}</p>
            </div>
            <ul className="igr:divide-y">
                {groupIdeas(store, services).map((idea) => (
                    <IdeaRow key={idea.key} idea={idea} onPick={onPick} />
                ))}
            </ul>
        </Card>
    );
}

function IdeaRow({ idea, onPick }: { idea: GroupIdea; onPick: (idea: { name: string; description: string; definition: GroupIdea['definition'] }) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const preview = useSegmentPreview(workspace.id, idea.definition);
    const look = LOOK[idea.key];
    const name = t(`segments.ideas.${idea.key}.name`);
    const help = t(`segments.ideas.${idea.key}.help`);
    return (
        <li>
            <button
                type="button"
                onClick={() => onPick({ name, description: help, definition: idea.definition })}
                className="igr:flex igr:w-full igr:items-center igr:gap-3 igr:px-4 igr:py-3 igr:text-left igr:outline-none igr:hover:bg-accent/60 igr:focus-visible:bg-accent/60"
            >
                <IconTile icon={look.icon} tone={look.tone} size="sm" />
                <span className="igr:min-w-0 igr:flex-1">
                    <span className="igr:block igr:truncate igr:text-support igr:font-medium">{name}</span>
                    <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{help}</span>
                </span>
                <span className="igr:shrink-0 igr:text-right">
                    {preview.isPending ? (
                        <Skeleton className="igr:h-4 igr:w-10" />
                    ) : (
                        <span className="igr:text-support igr:font-semibold igr:tabular-nums">{preview.isError ? '—' : formatNumber(preview.data.count, workspace.locale)}</span>
                    )}
                </span>
            </button>
        </li>
    );
}

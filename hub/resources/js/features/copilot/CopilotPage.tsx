import { ChevronRight, Sparkles } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROW_LINK, CARD_ROWS, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { CopyButton } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { HScroll } from '@/components/ui/hscroll';
import { EmptyState, ErrorState, FieldError, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatRelative } from '@/lib/format';
import { useCopilotStatus, useDraft, useDrafts, useLearnTone } from './api';
import { HeroCard } from '@/components/ui/hero-card';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { CopilotDialog, CreateWithAiButton, copilotError, useExamples } from './CopilotDialog';
import { BY_HAND, CopilotOff, useCopilotOff } from './CopilotOff';
import { contentBlocks } from './content';
import type { ExampleItem } from './ideas';
import type { ContentDraft, DraftKind } from './types';

const STATUS_VARIANT = { draft: 'secondary', applied: 'success', discarded: 'outline' } as const;

/**
 * Crear con IA (ruta `copiloto`): ideas para empezar, lo que ya se pidió y el tono de la marca. Sin IA (0.84.0) se dice una vez y
 * primero, y las ideas llevan a hacerlas a mano: antes salían dos avisos iguales y botones que terminaban en un error.
 */
export function CopilotPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [kind, setKind] = useState<DraftKind | undefined>(undefined);
    const drafts = useDrafts(workspace.id, kind);
    const rows = drafts.data?.pages.flatMap((p) => p.data) ?? [];
    const [openId, setOpenId] = useState<string | null>(null);
    const open = useDraft(workspace.id, openId);
    const off = useCopilotOff();
    const canUse = useCan('useAi');
    const [asking, setAsking] = useState<{ kind: 'campaign' | 'flow'; prompt: string } | null>(null);
    const ideas = { campaign: useExamples('campaign'), flow: useExamples('flow') };
    const withData = [...ideas.campaign, ...ideas.flow].some((i) => i.fromData);
    const byHand = off !== null || !canUse;
    const noHistory = off !== null && kind === undefined && drafts.data !== undefined && rows.length === 0;

    return (
        <>
            <PageHeader
                title={t('copilot.page.title')}
                description={t('copilot.page.description')}
                actions={
                    byHand ? undefined : (
                        <>
                            <CreateWithAiButton kind="flow" label={t('copilot.page.newFlow')} />
                            <CreateWithAiButton kind="campaign" label={t('copilot.page.newCampaign')} />
                        </>
                    )
                }
            />
            {off ? <CopilotOff notice={off} className="igr:mb-6" /> : null}
            <HeroCard icon={Sparkles} eyebrow={t('copilot.page.howEyebrow')} title={t('copilot.page.howTitle')} description={t('copilot.page.howDescription')} illustration="strategies" className="igr:mb-6">
                <ol className="igr:max-w-prose igr:list-decimal igr:space-y-1.5 igr:pl-5 igr:text-support igr:text-muted-foreground igr:marker:font-semibold igr:marker:text-foreground">
                    {(['step1', 'step2', 'step3'] as const).map((step) => (
                        <li key={step}>{t(`copilot.page.${step}`)}</li>
                    ))}
                </ol>
            </HeroCard>
            <section aria-labelledby="copilot-examples" className="igr:mb-6 igr:space-y-3">
                <div>
                    <h2 id="copilot-examples" className="igr:text-section igr:font-semibold">
                        {t('copilot.page.examplesTitle')}
                    </h2>
                    <p className="igr:text-support igr:text-muted-foreground">
                        {t(byHand ? 'copilot.page.examplesByHand' : 'copilot.page.examplesHelp')} {withData ? t('copilot.ideas.withData') : null}
                    </p>
                </div>
                <div className="igr:grid igr:gap-4 igr:lg:grid-cols-2">
                    {(['campaign', 'flow'] as const).map((k) => (
                        <ExampleList key={k} kind={k} examples={ideas[k]} onPick={byHand ? null : (prompt) => setAsking({ kind: k, prompt })} />
                    ))}
                </div>
            </section>
            <div className={cn('igr:grid igr:gap-4', !noHistory && 'igr:lg:grid-cols-[minmax(0,1fr)_320px] igr:lg:items-start')}>
                {noHistory ? null : (
                    <Card>
                        <CardHeader className="igr:flex igr:flex-row igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                            <CardTitle>{t('copilot.page.history')}</CardTitle>
                            {rows.length > 0 || kind !== undefined ? (
                                <HScroll role="group" aria-label={t('copilot.page.filter')} className="igr:flex igr:max-w-full igr:gap-1">
                                    {([undefined, 'campaign', 'flow', 'content'] as const).map((k) => (
                                        <Button key={k ?? 'all'} size="sm" className="igr:shrink-0" variant={kind === k ? 'secondary' : 'ghost'} aria-pressed={kind === k} onClick={() => setKind(k)}>
                                            {t(`copilot.kind.${k ?? 'all'}`)}
                                        </Button>
                                    ))}
                                </HScroll>
                            ) : null}
                        </CardHeader>
                        <CardContent>
                            <StaleLine query={drafts} />
                            {drafts.isPending ? (
                                <div className="igr:space-y-2">
                                    <Skeleton className="igr:h-12" />
                                    <Skeleton className="igr:h-12" />
                                </div>
                            ) : blockedByError(drafts) ? (
                                <ErrorState error={drafts.error} onRetry={() => void drafts.refetch()} />
                            ) : rows.length === 0 ? (
                                <EmptyState size="compact" bordered={false} icon={Sparkles} title={t('copilot.page.empty')} description={t('copilot.page.emptyHelp')} />
                            ) : (
                                <>
                                    <ul className="igr:divide-y">
                                        {rows.map((d) => (
                                            <li key={d.id} className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-x-3 igr:gap-y-2 igr:py-3">
                                                <div className="igr:min-w-0 igr:flex-[1_1_14rem]">
                                                    <p className="igr:text-body igr:font-medium igr:break-words">{d.kind === 'content' ? t(`copilot.contentType.${d.name ?? 'subjects'}`) : d.name}</p>
                                                    <p className="igr:line-clamp-2 igr:text-support igr:text-muted-foreground">«{d.prompt}»</p>
                                                    <p className="igr:text-caption igr:text-muted-foreground">
                                                        {t(`copilot.kind.${d.kind}`)} · {formatRelative(d.created_at, workspace.locale)}
                                                    </p>
                                                </div>
                                                <div className="igr:flex igr:shrink-0 igr:items-center igr:gap-2">
                                                    <Badge variant={STATUS_VARIANT[d.status]}>{t(`copilot.status.${d.status}`)}</Badge>
                                                    {d.kind !== 'content' && d.status === 'applied' && d.applied[0] ? (
                                                        <Button asChild size="sm" variant="ghost">
                                                            <Link to={d.kind === 'flow' ? `/w/${workspace.id}/flujos/${d.applied[0].id}` : `/w/${workspace.id}/campanas/${d.applied[0].id}/editar`}>{t('copilot.page.openApplied')}</Link>
                                                        </Button>
                                                    ) : (
                                                        <Button size="sm" variant="ghost" onClick={() => setOpenId(d.id)}>
                                                            {t(d.kind === 'content' ? 'copilot.page.openContent' : 'copilot.page.review')}
                                                        </Button>
                                                    )}
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                    {drafts.hasNextPage ? (
                                        <Button size="sm" variant="outline" className="igr:mt-3 igr:w-full" loading={drafts.isFetchingNextPage} onClick={() => void drafts.fetchNextPage()}>
                                            {t('copilot.page.more')}
                                        </Button>
                                    ) : null}
                                </>
                            )}
                        </CardContent>
                    </Card>
                )}
                <ToneCard off={off !== null} />
            </div>
            {openId !== null && open.data?.kind === 'content' ? <ContentDialog draft={open.data} onClose={() => setOpenId(null)} /> : null}
            {openId !== null && open.data && open.data.kind !== 'content' ? <CopilotDialog kind={open.data.kind} initial={open.data} onClose={() => setOpenId(null)} /> : null}
            {asking !== null ? <CopilotDialog kind={asking.kind} initialPrompt={asking.prompt} onClose={() => setAsking(null)} /> : null}
        </>
    );
}

/** Lo que escribió la IA desde un editor (0.81.0): se lee entero y se copia. */
function ContentDialog({ draft, onClose }: { draft: ContentDraft; onClose: () => void }) {
    const { t } = useTranslation();
    const blocks = contentBlocks(draft.proposal.output);
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-h-[85vh] igr:overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t(`copilot.contentType.${draft.name ?? 'subjects'}`)}</DialogTitle>
                    <DialogDescription>«{draft.prompt}»</DialogDescription>
                </DialogHeader>
                {blocks.length === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('copilot.page.contentEmpty')}</p> : null}
                <ul className="igr:space-y-2">
                    {blocks.map((block, i) => (
                        <li key={i} className="igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:border igr:p-3">
                            <p className="igr:min-w-0 igr:flex-1 igr:break-words igr:whitespace-pre-line igr:text-body">{block}</p>
                            <CopyButton value={block} variant="ghost" />
                        </li>
                    ))}
                </ul>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Ideas para este tipo de negocio, primero las que salen de sus datos. Al tocar una se abre «Crear con IA» con el pedido escrito; sin IA
 * (`onPick` null) se leen y un botón lleva a hacerla a mano.
 */
function ExampleList({ kind, examples, onPick }: { kind: 'campaign' | 'flow'; examples: ExampleItem[]; onPick: ((prompt: string) => void) | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:px-4 igr:py-3 igr:sm:px-5">
                <h3 className="igr:text-body igr:font-semibold">{t(`copilot.page.examples.${kind}`)}</h3>
                {onPick === null ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/${BY_HAND[kind]}`}>{t(`copilot.off.byHand.${kind}`)}</Link>
                    </Button>
                ) : null}
            </div>
            <ul className={CARD_ROWS}>
                {examples.map((ex) => (
                    <li key={ex.text}>
                        {onPick === null ? (
                            <p className={cn(CARD_ROW, 'igr:text-body')}>{ex.text}</p>
                        ) : (
                            <button type="button" onClick={() => onPick(ex.text)} className={cn(CARD_ROW, CARD_ROW_LINK, 'igr:w-full igr:text-left igr:text-body')}>
                                <span className="igr:min-w-0 igr:flex-1">{ex.text}</span>
                                <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            </button>
                        )}
                    </li>
                ))}
            </ul>
        </Card>
    );
}

/** El tono de la marca. Sin IA no se puede aprender: queda el que ya se conoce, o nada. */
function ToneCard({ off }: { off: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const status = useCopilotStatus(workspace.id);
    const learn = useLearnTone(workspace.id);
    const canLearn = useCan('manageMarketing');
    const tone = status.data?.tone ?? null;
    if (off && tone === null) {
        return null;
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('copilot.tone.title')}</CardTitle>
            </CardHeader>
            <CardContent className="igr:space-y-2 igr:text-support">
                {status.isPending ? (
                    <Skeleton className="igr:h-20" />
                ) : tone === null ? (
                    <p className="igr:text-muted-foreground">{t('copilot.tone.empty')}</p>
                ) : (
                    <>
                        <p>{tone.summary}</p>
                        <div className="igr:flex igr:flex-wrap igr:gap-1">
                            {tone.traits.map((x) => (
                                <Badge key={x} variant="secondary">
                                    {x}
                                </Badge>
                            ))}
                        </div>
                        {tone.examples.length > 0 ? <p className="igr:text-support igr:text-muted-foreground">«{tone.examples[0]}»</p> : null}
                        <p className="igr:text-caption igr:text-muted-foreground">{t('copilot.tone.updated', { when: formatRelative(tone.updated_at, workspace.locale) })}</p>
                    </>
                )}
                <FieldError message={learn.isError ? copilotError(learn.error, t('copilot.errors.generic')) : undefined} />
                {canLearn && !off ? (
                    <Button size="sm" variant="outline" loading={learn.isPending} onClick={() => learn.mutate()}>
                        <Sparkles />
                        {tone === null ? t('copilot.tone.learn') : t('copilot.tone.relearn')}
                    </Button>
                ) : null}
            </CardContent>
        </Card>
    );
}

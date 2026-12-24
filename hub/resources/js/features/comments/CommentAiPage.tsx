import { FlaskConical } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { SaveBar } from '@/components/SaveBar';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardHeading } from '@/components/ui/card';
import { LockedState } from '@/components/ui/locked-state';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { SkeletonCard } from '@/components/ui/skeleton';
import { aiUnavailableNotice } from '@/features/agent/aiUnavailable';
import { ConflictDialog } from '@/features/agent/ConflictDialog';
import { useDraftForm } from '@/features/agent/draftForm';
import { errorMessage } from '@/features/contacts/errors';
import { useMedia, XL_QUERY } from '@/hooks/useMedia';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { AiAccounts } from './AiAccounts';
import { ExamplesCard, KnowsCard } from './AiExamples';
import { ActionsCard, AvoidCard, VoiceCard } from './AiVoice';
import { type CommentAiPageData, newExample, overlaps, PAGE_PARTS, pageConflict, type PageForm, pageForm, pageProblems, reveal, savedForm, type SavedPage, useClearOfBar, useCommentAiPage, useSaveCommentAiPage } from './aiPage';
import { TryComment, useTrial } from './TryComment';

/**
 * «La IA en los comentarios» (0.86.0, docs/diseno/comentarios-ia.md): `comentarios/ia?cuenta=cha_…`. En redes todos leen la respuesta, así
 * que no sirve la misma forma de hablar del chat: aquí se elige en qué cuentas atiende, cómo suena, qué responde en público, lo que
 * evita, sus ejemplos y si usa lo que sabe el agente. Un solo formulario y una sola barra de guardar; «Pruébala» lo muestra antes.
 */
export function CommentAiPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const allowed = useCan('useInbox');
    const query = useCommentAiPage(workspace.id, allowed);
    const data = query.data?.data;
    const header = <PageHeader title={t('comments.ai.title')} description={t('comments.ai.page.description')} />;

    if (!allowed) {
        return (
            <div className="igr:space-y-5">
                {header}
                <LockedState title={t('comments.forbiddenTitle')} description={t('comments.forbidden')} />
            </div>
        );
    }
    return (
        <div className="igr:space-y-5">
            {header}
            {blockedByError(query) ? (
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
            ) : data === undefined ? (
                <div className="igr:space-y-5 igr:xl:max-w-3xl" aria-busy>
                    <SkeletonCard lines={3} />
                    <SkeletonCard lines={5} />
                    <SkeletonCard lines={4} />
                </div>
            ) : (
                <>
                    <StaleLine query={query} />
                    <Editor data={data} />
                </>
            )}
        </div>
    );
}

/** De qué tarjeta es cada parte del formulario, para decir en qué chocaron dos personas. */
const CARD_OF: Record<string, string> = { actions: 'actions', topics: 'avoid', topic_action: 'avoid', banned: 'avoid', examples: 'examples', use_knowledge: 'knows' };

function Editor({ data }: { data: CommentAiPageData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params] = useSearchParams();
    const wide = useMedia(XL_QUERY);
    const canTry = useCan('useAi');
    const asked = params.get('cuenta');
    const server = useMemo(() => pageForm(data), [data]);
    const draft = useDraftForm(server, savedForm, PAGE_PARTS);
    const save = useSaveCommentAiPage(workspace.id);
    const [tried, setTried] = useState(false);
    const [conflict, setConflict] = useState<string[] | null>(null);
    const [opened, setOpened] = useState<string[]>(asked === null ? [] : [asked]);
    const [editing, setEditing] = useState<string[]>([]);
    const [trying, setTrying] = useState(false);
    const { form, base, change } = draft;
    const trial = useTrial(workspace.id, data, form, asked);
    const problems = pageProblems(form, data);
    const canEdit = data.can_edit;
    const dirty = canEdit && draft.dirty;
    const set = (next: Partial<PageForm>) => change((f) => ({ ...f, ...next }));

    // Con varias cuentas, la del enlace queda a la vista.
    useEffect(() => {
        if (asked !== null) reveal(document.getElementById(`cuenta-${asked}`));
    }, [asked]);

    const send = () =>
        save.mutate(
            { base, form, data },
            {
                onSuccess: (res) => {
                    draft.saved(form, pageForm(res.data));
                    setTried(false);
                    setConflict(null);
                    setEditing([]);
                    announce(res.data);
                },
                onError: (error) => {
                    const now = pageConflict(error);
                    const fields = now === null ? [] : overlaps(base, form, pageForm(now));
                    if (fields.length > 0) setConflict(fields);
                    else toast.error(errorMessage(error, t));
                },
            },
        );
    const announce = (saved: SavedPage) => {
        const failed = Object.entries(saved.subscription_errors ?? {});
        for (const [id, why] of failed) toast.info(t('comments.ai.page.subscriptionFailed', { name: saved.accounts.find((a) => a.id === id)?.name ?? '' }), why);
        if (failed.length === 0) toast.success(t(`comments.ai.page.${saved.accounts.length === 0 ? 'savedAlone' : saved.accounts.some((a) => a.settings.enabled) ? 'saved' : 'savedOff'}`));
    };
    const submit = () => {
        if (save.isPending) return;
        setTried(true);
        if (problems.any) return;
        // Lo que otra persona guardó mientras la página estaba abierta ya se ve; si tocó lo mismo, se pregunta antes de pisarlo.
        const fields = overlaps(base, form, server);
        if (fields.length > 0) setConflict(fields);
        else send();
    };
    useUnsaved(dirty, submit);
    const floats = useRef<HTMLDivElement>(null);
    useClearOfBar(floats, dirty);

    const place = (field: string) => (field.startsWith('accounts.') ? (data.accounts.find((a) => a.id === field.slice('accounts.'.length))?.name ?? '') : t(`comments.ai.${CARD_OF[field.split('.')[0] ?? ''] ?? 'voice'}.title`));
    const full = form.examples.length >= data.limits.examples;
    const bar = (
        <SaveBar
            dirty={dirty}
            saving={save.isPending}
            onSave={submit}
            onDiscard={() => {
                draft.reset();
                setTried(false);
                setEditing([]);
            }}
            disabled={tried && problems.any}
            hint={tried && problems.any ? t('comments.ai.page.fix') : undefined}
            className={wide || !canTry ? undefined : 'igr:pointer-events-auto igr:static igr:mt-0 igr:w-full'}
        />
    );
    const tester = (
        <TryComment
            trial={trial}
            data={data}
            signature={form.signature}
            onExample={canEdit && !full ? (comment, reply) => change((f) => ({ ...f, examples: [...f.examples, newExample(comment.slice(0, data.limits.example_comment), reply)] })) : null}
        />
    );

    return (
        <>
            <div className="igr:space-y-3 igr:empty:hidden">
                <Unavailable reason={data.ai_unavailable} />
                {canEdit ? null : <Callout tone="neutral">{t('comments.ai.readOnly')}</Callout>}
            </div>
            <div className={cn('igr:grid igr:gap-6 igr:xl:items-start', canTry ? 'igr:xl:grid-cols-[minmax(0,1fr)_380px]' : 'igr:xl:max-w-4xl')}>
                <div className="igr:min-w-0">
                    <fieldset disabled={!canEdit} className="igr:min-w-0 igr:space-y-5">
                        {data.accounts.length > 0 ? (
                            <AiAccounts
                                accounts={data.accounts}
                                forms={form.accounts}
                                limits={data.limits}
                                problems={problems.accounts}
                                tried={tried}
                                opened={opened}
                                onOpen={(id) => setOpened((ids) => [...ids, id])}
                                onChange={(id, account) => change((f) => ({ ...f, accounts: { ...f.accounts, [id]: account } }))}
                            />
                        ) : (
                            <NoAccounts canEdit={canEdit} />
                        )}
                        <VoiceCard form={form} limits={data.limits} linkedin={data.accounts.some((a) => a.network === 'linkedin')} onChange={set} />
                        <ActionsCard form={form} onChange={set} />
                        <AvoidCard form={form} limits={data.limits} canEdit={canEdit} onChange={set} />
                        <ExamplesCard data={data} examples={form.examples} problems={problems.examples} tried={tried} editing={editing} onEditing={setEditing} onChange={(examples) => set({ examples })} />
                        <KnowsCard data={data} on={form.use_knowledge} onChange={(use_knowledge) => set({ use_knowledge })} />
                    </fieldset>
                    {/* Sin caja propia: lo que flota se pega al fondo de esta columna. */}
                    <div ref={floats} className="igr:contents">
                        {wide || !canTry ? (
                            bar
                        ) : (
                            // Lo que se toca flota sobre la página; el aire entre los dos deja pasar el toque a lo de abajo.
                            <div className="igr:pointer-events-none igr:sticky igr:bottom-3 igr:z-10 igr:mt-4 igr:flex igr:flex-col igr:items-end igr:gap-2">
                                <Button type="button" variant="outline" className="igr:pointer-events-auto igr:rounded-full igr:bg-popover igr:shadow-lg" onClick={() => setTrying(true)}>
                                    <FlaskConical className="igr:text-ai-icon" />
                                    {t('comments.ai.try.open')}
                                </Button>
                                {bar}
                            </div>
                        )}
                    </div>
                </div>
                {wide && canTry ? (
                    <aside className="igr:sticky igr:top-4 igr:max-h-[calc(100dvh-50px)] igr:overflow-y-auto igr:pb-1">
                        <Card>
                            <CardHeading title={t('comments.ai.try.title')} description={t('comments.ai.try.description')} />
                            <div className="igr:px-5 igr:pb-5">{tester}</div>
                        </Card>
                    </aside>
                ) : null}
            </div>
            {canTry && !wide ? (
                <Sheet open={trying} onOpenChange={setTrying}>
                    <SheetContent dirty={false}>
                        <SheetHeader>
                            <SheetTitle>{t('comments.ai.try.title')}</SheetTitle>
                            <SheetDescription>{t('comments.ai.try.description')}</SheetDescription>
                        </SheetHeader>
                        <SheetBody>{tester}</SheetBody>
                    </SheetContent>
                </Sheet>
            ) : null}
            <ConflictDialog
                fields={conflict === null ? null : conflict.map(place)}
                saving={save.isPending}
                onClose={() => setConflict(null)}
                onKeepMine={send}
                onTakeTheirs={() => {
                    draft.take(server, conflict ?? []);
                    setConflict(null);
                    setTried(false);
                }}
            />
        </>
    );
}

/** La IA no puede responder: por qué y dónde se arregla (o a quién pedírselo). */
function Unavailable({ reason }: { reason: string | null }) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    if (reason === null) return null;
    const { action, ask } = aiUnavailableNotice(reason, me.user.is_platform_admin, workspace.abilities.includes('manageWorkspace'));
    return (
        <Callout
            tone="warning"
            action={
                action ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/${action.to}`}>{t(action.label)}</Link>
                    </Button>
                ) : null
            }
        >
            {t(`comments.ai.unavailable.${reason}`)} {ask ? t(ask) : null}
        </Callout>
    );
}

/** Sin redes conectadas: qué gana al conectarlas; mientras tanto, la forma de hablar se puede dejar lista. */
function NoAccounts({ canEdit }: { canEdit: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card>
            <CardHeading
                title={t('comments.ai.page.noAccountsTitle')}
                description={t('comments.ai.page.noAccounts')}
                action={
                    canEdit ? (
                        <Button asChild>
                            <Link to={`/w/${workspace.id}/conexiones?tarjeta=meta`}>{t('comments.ai.page.connect')}</Link>
                        </Button>
                    ) : null
                }
            />
        </Card>
    );
}

import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { FxNote } from '@/components/ui/fx-note';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { EmailMock, PhoneMock, SmsBubble, WaBubble } from '@/features/templates/editor/MessageMock';
import { useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber, tightCurrency } from '@/lib/format';
import { numberFormat } from '@/lib/intlCache';
import { blockedByError } from '@/lib/staleQuery';
import { useFlowOptions, useSuggestionDetail } from './api';
import { describeNode } from './builder/describe';
import { messageExcerpt } from './builder/messagePreview';
import { FlowOutlineList, type StepMark } from './builder/MobileFlowView';
import { PHONE_QUERY } from './builder/prefs';
import { SheetSection } from './reviewParts';
import type { FlowOptions, Graph, SuggestionDecision, SuggestionDetail, SuggestionMessage } from './types';
import { useDecide } from './useDecide';

type View = 'before' | 'after';
type Change = SuggestionDetail & { graph: { before: Graph; after: Graph } };

/** Qué se decidió, en cuál y, si queda para ajustar, el paso por donde empezar. */
export type OnDecided = (decision: SuggestionDecision, flowId: string, step: string | null) => void;

/**
 * El antes y después de la mejora de la semana (0.89.0, docs/diseno/se-mantiene-solo.md §4): qué pasa hoy, qué cambia, cuánto cuesta y el recorrido
 * con lo que cambia marcado y los mensajes nuevos como le llegan a la persona. Nada se crea ni se envía hasta que alguien elige.
 */
export function SuggestionSheet({ id, onClose, onDecided }: { id: string | null; onClose: () => void; onDecided?: OnDecided | undefined }) {
    return (
        <Sheet open={id !== null} onOpenChange={(o) => !o && onClose()}>
            {/* Mirar no escribe nada: cerrar no pregunta. */}
            <SheetContent className="igr:overflow-hidden igr:sm:max-w-xl" dirty={false}>
                {id !== null ? <Content key={id} id={id} onClose={onClose} onDecided={onDecided} /> : null}
            </SheetContent>
        </Sheet>
    );
}

function Content({ id, onClose, onDecided }: { id: string; onClose: () => void; onDecided: OnDecided | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const suggestion = useSuggestionDetail(workspace.id, id);
    // Los nombres de las plantillas y los grupos. Si no cargan, el recorrido se ve igual, sin ellos.
    const options = useFlowOptions(workspace.id);
    const phone = useMedia(PHONE_QUERY);
    const data = suggestion.data;
    const decide = useDecide((decision, flowId) => {
        onClose();
        onDecided?.(decision, flowId, data ? stepToAdjust(data) : null);
    });
    const ready = data?.note === null && data.graph !== null;
    const choice = (decision: SuggestionDecision) => ({
        loading: decide.isPending && decide.variables.decision === decision,
        disabled: !ready || decide.isPending,
        onClick: () => decide.mutate({ id, flowId: data?.flow.id ?? '', decision }),
    });

    return (
        <>
            <SheetHeader>
                <SheetTitle>{data?.title ?? t('flowSuggestion.week')}</SheetTitle>
                <SheetDescription>{data ? t('flowSuggestion.in', { name: data.flow.name }) : ' '}</SheetDescription>
            </SheetHeader>
            <SheetBody className="igr:space-y-6">
                {blockedByError(suggestion) ? (
                    <ErrorState error={suggestion.error} onRetry={() => void suggestion.refetch()} />
                ) : !data || options.isPending ? (
                    <div className="igr:space-y-3" aria-busy="true">
                        <Skeleton className="igr:h-20 igr:rounded-lg" />
                        <Skeleton className="igr:h-64 igr:rounded-xl" />
                    </div>
                ) : (
                    <>
                        {data.note !== null ? <Callout tone="neutral">{data.note}</Callout> : null}
                        <div className="igr:space-y-2">
                            <p>{data.why}</p>
                            <p className="igr:font-medium">{data.change}</p>
                        </div>
                        {isChange(data) ? <Preview data={data} options={options.data} /> : null}
                    </>
                )}
            </SheetBody>
            {data && data.note !== null ? (
                <SheetFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('flowSuggestion.close')}
                    </Button>
                </SheetFooter>
            ) : (
                <SheetFooter className="igr:items-center">
                    <p className="igr:mr-auto igr:basis-full igr:text-support igr:text-muted-foreground">{t('flowSuggestion.running')}</p>
                    <Button variant="ghost" className="igr:mr-auto" {...choice('dismiss')}>
                        {t('flowSuggestion.no')}
                    </Button>
                    {/* Los pasos se cambian en una computadora. */}
                    {phone ? null : (
                        <Button variant="outline" {...choice('draft')}>
                            {t('flowSuggestion.adjust')}
                        </Button>
                    )}
                    <Button {...choice('apply')}>{t('flowSuggestion.apply')}</Button>
                </SheetFooter>
            )}
        </>
    );
}

const isChange = (data: SuggestionDetail): data is Change => data.note === null && data.graph !== null;

/** Lo primero que alguien ajustaría: el mensaje nuevo o, si no hay, lo primero que cambia. Null si solo se quitan pasos. */
function stepToAdjust({ graph, marks }: SuggestionDetail): string | null {
    const ids = [...(marks?.added ?? []), ...(marks?.changed ?? [])];
    return ids.find((id) => graph?.after.nodes.find((n) => n.id === id)?.type.startsWith('send_')) ?? ids[0] ?? null;
}

function Preview({ data, options }: { data: Change; options: FlowOptions | undefined }) {
    const { t } = useTranslation();
    return (
        <>
            {data.approval ? <Callout tone="info">{data.approval}</Callout> : null}
            {data.subjects ? (
                <SheetSection title={t('flowSuggestion.subjects.title')}>
                    <dl className="igr:grid igr:grid-cols-[auto_minmax(0,1fr)] igr:gap-x-4 igr:gap-y-1.5">
                        <dt className="igr:text-muted-foreground">{t('flowSuggestion.subjects.before')}</dt>
                        <dd>{messageExcerpt(t, data.subjects.before, 200)}</dd>
                        <dt className="igr:text-muted-foreground">{t('flowSuggestion.subjects.after')}</dt>
                        <dd className="igr:font-medium">{messageExcerpt(t, data.subjects.after, 200)}</dd>
                    </dl>
                </SheetSection>
            ) : null}
            {data.cost ? <Cost cost={data.cost} /> : null}
            <Journey data={data} options={options} />
        </>
    );
}

/** Lo que cobraría Meta por los WhatsApp que se agregan, en la moneda del negocio. */
function Cost({ cost }: { cost: NonNullable<SuggestionDetail['cost']> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { locale } = workspace;
    const inLocal = cost.month.local !== null && cost.currency !== 'USD';
    // Un mensaje puede costar centavos de dólar: con dos decimales, 0,0125 se vería como 0,01.
    const unit = inLocal ? formatMoney(cost.unit.local, cost.currency, locale) : tightCurrency(numberFormat(locale, { style: 'currency', currency: 'USD', maximumFractionDigits: 4 }).format(cost.unit.usd));
    const month = inLocal ? formatMoney(cost.month.local, cost.currency, locale) : formatMoney(cost.month.usd, 'USD', locale);
    return (
        <SheetSection title={t('flowSuggestion.cost.title')}>
            <div className="igr:space-y-1">
                <p>{t('flowSuggestion.cost.unit', { amount: unit })}</p>
                <p>{t('flowSuggestion.cost.month', { count: cost.people, n: formatNumber(cost.people, locale), amount: month })}</p>
                <FxNote meta={cost.fx} locale={locale} />
            </div>
        </SheetSection>
    );
}

/** El recorrido con el cambio y el de hoy. Si solo se quitan pasos, empieza por el de hoy: es donde se ve qué se va. */
function Journey({ data, options }: { data: Change; options: FlowOptions | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { added = [], changed = [], removed = [] } = data.marks ?? {};
    const [view, setView] = useState<View>(added.length + changed.length > 0 ? 'after' : 'before');
    // Los mensajes nuevos todavía no existen en el negocio: su nombre llega con la mejora.
    const names: FlowOptions | undefined = options && { ...options, templates: [...options.templates, ...(data.templates ?? [])] };
    const trigger = data.trigger ?? { type: null };
    const goal = data.goal ?? null;

    const nodeIn = (which: View, id: string) => data.graph[which].nodes.find((n) => n.id === id);
    const words = (which: View, id: string) => {
        const node = nodeIn(which, id);
        return node ? describeNode(t, node, { options: names, trigger, goal }).summary : undefined;
    };
    const marks: Record<string, StepMark> = {};
    for (const id of view === 'after' ? added : removed) {
        marks[id] = { kind: view === 'after' ? 'added' : 'removed' };
    }
    for (const id of changed) {
        const was = words('before', id);
        const same = JSON.stringify(nodeIn('before', id)?.config) === JSON.stringify(nodeIn('after', id)?.config);
        marks[id] = { kind: same ? 'moved' : 'changed', was: view === 'after' && was !== words('after', id) ? was : undefined };
    }

    const messages = data.messages ?? {};
    return (
        <section className="igr:space-y-3">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <h3 className="igr:text-body igr:font-semibold">{t('flowSuggestion.journey')}</h3>
                <SegmentedControl
                    size="sm"
                    label={t('flowSuggestion.compare')}
                    value={view}
                    onChange={setView}
                    options={[
                        { value: 'after', label: t('flowSuggestion.view.after') },
                        { value: 'before', label: t('flowSuggestion.view.before') },
                    ]}
                />
            </div>
            <FlowOutlineList
                graph={data.graph[view]}
                options={names}
                trigger={trigger}
                goal={goal}
                issues={{}}
                marks={marks}
                renderExtra={(node) => (view === 'after' && messages[node.id] ? <NewMessage message={messages[node.id] as SuggestionMessage} business={workspace.name} /> : null)}
            />
            {view === 'after' && removed.length > 0 ? <Note>{t('flowSuggestion.gone', { count: removed.length })}</Note> : null}
            {view === 'after' && Object.keys(messages).length > 0 ? <Note>{t('flowSuggestion.sample')}</Note> : null}
        </section>
    );
}

function Note({ children }: { children: ReactNode }) {
    return <p className="igr:text-caption igr:text-muted-foreground">{children}</p>;
}

/** El mensaje completo, como le llega a la persona. */
function NewMessage({ message: m, business }: { message: SuggestionMessage; business: string }) {
    if (m.channel === 'email') {
        return <EmailMock business={business} subject={m.subject} preheader={m.preheader} text={m.text} html={m.html} htmlHeight={320} className="igr:mt-2" />;
    }
    return (
        <PhoneMock business={business} variant={m.channel === 'sms' ? 'sms' : 'whatsapp'} compact className="igr:mx-0 igr:mt-2 igr:max-w-[300px]">
            {m.channel === 'sms' ? <SmsBubble text={m.text} /> : <WaBubble body={m.text} footer={m.footer} buttons={m.buttons} />}
        </PhoneMock>
    );
}

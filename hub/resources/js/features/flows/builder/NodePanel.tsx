import { ArrowDown, ArrowUp, CircleAlert, Plus, Trash2, X } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ListInput } from '@/components/ui/list-input';
import { MoneyInput } from '@/components/ui/money-input';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { marketingBlocked } from '@/features/channels/capabilities';
import { TemplateAsTextNote } from '@/features/channels/CapabilityNotes';
import { SaysField } from '@/features/says/SaysField';
import { useSegmentOptions } from '@/features/segments/api';
import { defaultCondition } from '@/features/segments/ast';
import { BuilderContext } from '@/features/segments/builder/context';
import { AddConditionMenu, GroupEditor } from '@/features/segments/builder/GroupEditor';
import type { Group } from '@/features/segments/types';
import type { ChatFormKind } from '@/features/channels/api';
import { ChatFormPicker } from '@/features/channels/ChatFormPicker';
import { businessKind } from '../business';
import { CHAT_REPLY_MAX, eventLabel, metaOf } from '../catalog';
import { groupedEvents } from '../eventGroups';
import { completeGroup } from '../definition';
import { AiReactivateConfig } from './nodes/AiReactivateConfig';
import { FilterRows } from './FilterRows';
import { SendingNumber } from '@/features/templates/wa/SendingNumber';
import { SendPushConfig } from './nodes/SendPushConfig';
import { StepMessage } from './StepMessage';
import { stepChannel, type StepChannel, stepTemplate } from './messagePreview';
import { couponBefore, fitTemplates, triggerData } from '../templateFit';
import { dataWords } from '@/features/templates/scope';
import type { Filter, FlowOptions, Graph, GraphNode, Trigger, WatchUnit } from '../types';

type Config = Record<string, unknown>;

interface Props {
    node: GraphNode;
    options: FlowOptions;
    issues: string[];
    readOnly: boolean;
    webhookSecret: string | null;
    onChange: (config: Config) => void;
    onDelete: () => void;
    /** Cómo empieza y el recorrido (0.84.0): el paso de envío ofrece primero los mensajes que sirven para ese inicio. */
    trigger?: Trigger;
    graph?: Graph;
    /** «Editar mensaje» y «Crear mensaje» del paso de envío (M3): el constructor guarda y abre el editor de plantillas. */
    onEditTemplate?: (templateId: string) => void;
    onCreateTemplate?: (channel: StepChannel, kind: string) => void;
    creatingTemplate?: boolean;
}

const str = (v: unknown, fallback = '') => (typeof v === 'string' ? v : typeof v === 'number' ? String(v) : fallback);
const list = (v: unknown): string[] => (Array.isArray(v) ? v.map((x) => String(x)) : []);

export function Field({ label, htmlFor, help, children }: { label: string; htmlFor?: string; help?: ReactNode; children: ReactNode }) {
    return (
        <div className="igr:space-y-1">
            <Label htmlFor={htmlFor}>{label}</Label>
            {children}
            {help ? <p className="igr:text-caption igr:text-muted-foreground">{help}</p> : null}
        </div>
    );
}

export function DurationInput({ id, value, onChange, disabled, units = ['minutes', 'hours', 'days'] }: { id: string; value: unknown; onChange: (v: { value: number; unit: string }) => void; disabled: boolean; units?: WatchUnit[] }) {
    const { t } = useTranslation();
    const d = (value ?? {}) as { value?: number; unit?: string };
    const amount = typeof d.value === 'number' ? d.value : 1;
    const unit = d.unit ?? 'hours';
    return (
        <div className="igr:flex igr:gap-2">
            <Input id={id} type="number" min={1} max={365} className="igr:w-24" value={amount} disabled={disabled} onChange={(e) => onChange({ value: Math.max(1, Number(e.target.value) || 1), unit })} />
            <Select aria-label={t('flows.config.unit')} value={unit} disabled={disabled} onChange={(e) => onChange({ value: amount, unit: e.target.value })}>
                {units.map((u) => (
                    <option key={u} value={u}>
                        {t(`flows.unitNames.${u}`)}
                    </option>
                ))}
            </Select>
        </div>
    );
}

export function NodePanel({ node, options, issues, readOnly, webhookSecret, onChange, onDelete, trigger, graph, onEditTemplate, onCreateTemplate, creatingTemplate = false }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const c = node.config;
    const set = (patch: Config) => onChange({ ...c, ...patch });
    const meta = metaOf(node.type);
    const id = (name: string) => `node-${node.id}-${name}`;

    let body: ReactNode = null;
    if (meta.phase) {
        body = <p className="igr:text-support igr:text-muted-foreground">{t('flows.config.laterPhase', { phase: meta.phase })}</p>;
    } else {
        switch (node.type) {
            case 'wait': {
                const mode = str(c.mode, 'duration');
                const days = Array.isArray(c.weekdays) ? (c.weekdays as number[]) : [1, 2, 3, 4, 5, 6, 7];
                const switchMode = (next: string) =>
                    onChange(
                        next === 'until_time'
                            ? { mode: 'until_time', hour: 9, minute: 0, weekdays: [1, 2, 3, 4, 5, 6] }
                            : next === 'until_date'
                              ? { mode: 'until_date', anchor: 'appointment', offset: { value: 24, unit: 'hours' }, direction: 'before', if_past: 'continue' }
                              : { mode: 'duration', duration: { value: 1, unit: 'hours' } },
                    );
                body = (
                    <>
                        <Field label={t('flows.config.waitMode')} htmlFor={id('mode')}>
                            <Select id={id('mode')} value={mode} disabled={readOnly} onChange={(e) => switchMode(e.target.value)}>
                                <option value="duration">{t('flows.config.duration')}</option>
                                <option value="until_time">{t('flows.config.untilTime')}</option>
                                <option value="until_date">{t('flows.config.untilDate')}</option>
                            </Select>
                        </Field>
                        {mode === 'until_date' ? (
                            <DateAnchorFields nodeId={node.id} config={c} readOnly={readOnly} onChange={set} kind="wait" />
                        ) : mode === 'until_time' ? (
                            <>
                                <div className="igr:grid igr:grid-cols-2 igr:gap-2">
                                    <Field label={t('flows.config.hour')} htmlFor={id('hour')}>
                                        <Input id={id('hour')} type="number" min={0} max={23} value={str(c.hour, '9')} disabled={readOnly} onChange={(e) => set({ hour: Math.min(23, Math.max(0, Number(e.target.value) || 0)) })} />
                                    </Field>
                                    <Field label={t('flows.config.minute')} htmlFor={id('minute')}>
                                        <Input id={id('minute')} type="number" min={0} max={59} value={str(c.minute, '0')} disabled={readOnly} onChange={(e) => set({ minute: Math.min(59, Math.max(0, Number(e.target.value) || 0)) })} />
                                    </Field>
                                </div>
                                <fieldset className="igr:space-y-1">
                                    <legend className="igr:text-support igr:font-medium">{t('flows.config.weekdays')}</legend>
                                    <div className="igr:flex igr:flex-wrap igr:gap-1">
                                        {[1, 2, 3, 4, 5, 6, 7].map((d) => (
                                            <label key={d} className="igr:flex igr:items-center igr:gap-1 igr:rounded-md igr:border igr:px-2 igr:py-1 igr:text-caption">
                                                <input type="checkbox" checked={days.includes(d)} disabled={readOnly} onChange={(e) => set({ weekdays: e.target.checked ? [...days, d].sort() : days.filter((x) => x !== d) })} />
                                                {t(`flows.weekdaysShort.${d}`)}
                                            </label>
                                        ))}
                                    </div>
                                </fieldset>
                            </>
                        ) : (
                            <Field label={t('flows.config.durationValue')} htmlFor={id('duration')}>
                                <DurationInput id={id('duration')} value={c.duration} disabled={readOnly} onChange={(duration) => set({ duration })} />
                            </Field>
                        )}
                    </>
                );
                break;
            }
            case 'wait_event':
                body = (
                    <>
                        <Field label={t('flows.config.event')} htmlFor={id('event')}>
                            <EventSelect id={id('event')} value={str(c.event)} events={options.events} disabled={readOnly} onChange={(event) => set({ event })} />
                        </Field>
                        <Field label={t('flows.config.timeout')} htmlFor={id('timeout')}>
                            <DurationInput id={id('timeout')} value={c.timeout} disabled={readOnly} onChange={(timeout) => set({ timeout })} />
                        </Field>
                        <Field label={t('flows.config.filter')}>
                            <FilterRows event={str(c.event)} options={options} value={(Array.isArray(c.filters) ? c.filters : []) as Filter[]} disabled={readOnly} onChange={(filters) => set({ filters })} />
                        </Field>
                    </>
                );
                break;
            case 'condition':
                body = <ConditionConfig nodeId={node.id} config={c} readOnly={readOnly} onChange={onChange} />;
                break;
            case 'ab_split': {
                const variants = (Array.isArray(c.variants) ? c.variants : []) as { key: string; weight: number }[];
                const sum = variants.reduce((acc, v) => acc + (Number.isFinite(v.weight) ? v.weight : 0), 0);
                body = (
                    <Field label={t('flows.config.variants')} help={sum !== 100 ? <span className="igr:text-destructive">{t('flows.config.weightsSum', { sum })}</span> : undefined}>
                        <div className="igr:space-y-1.5">
                            {variants.map((v, i) => (
                                <div key={v.key} className="igr:flex igr:items-center igr:gap-2">
                                    <span className="igr:w-20 igr:text-support">{t('flows.branches.variant', { key: v.key.toUpperCase() })}</span>
                                    <Input type="number" min={1} max={99} aria-label={t('flows.config.weight')} className="igr:w-24" value={v.weight} disabled={readOnly} onChange={(e) => set({ variants: variants.map((x, j) => (j === i ? { ...x, weight: Number(e.target.value) || 0 } : x)) })} />
                                    {variants.length > 2 && !readOnly ? (
                                        <Button variant="ghost" size="icon" className="igr:size-7" aria-label={t('flows.config.remove')} onClick={() => set({ variants: variants.filter((_, j) => j !== i) })}>
                                            <X />
                                        </Button>
                                    ) : null}
                                </div>
                            ))}
                            {variants.length < 4 && !readOnly ? (
                                <Button variant="outline" size="sm" onClick={() => set({ variants: [...variants, { key: ['a', 'b', 'c', 'd'].find((k) => !variants.some((v) => v.key === k)) ?? 'd', weight: 0 }] })}>
                                    <Plus />
                                    {t('flows.config.addVariant')}
                                </Button>
                            ) : null}
                        </div>
                    </Field>
                );
                break;
            }
            case 'channel_split': {
                const channels = list(c.channels);
                const move = (i: number, dir: -1 | 1) => {
                    const next = [...channels];
                    const [item] = next.splice(i, 1);
                    next.splice(i + dir, 0, item as string);
                    set({ channels: next });
                };
                body = (
                    <Field label={t('flows.config.channels')} help={t('flows.config.channelsHelp')}>
                        <ul className="igr:space-y-1">
                            {(['whatsapp', 'email', 'sms'] as const).map((ch) => {
                                const i = channels.indexOf(ch);
                                return (
                                    <li key={ch} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                        <label className="igr:flex igr:flex-1 igr:items-center igr:gap-2">
                                            <input type="checkbox" checked={i >= 0} disabled={readOnly} onChange={(e) => set({ channels: e.target.checked ? [...channels, ch] : channels.filter((x) => x !== ch) })} />
                                            {i >= 0 ? <span className="igr:tabular-nums igr:text-muted-foreground">{i + 1}.</span> : null}
                                            {t(`flows.channels.${ch}`)}
                                        </label>
                                        {i >= 0 && !readOnly ? (
                                            <>
                                                <Button variant="ghost" size="icon" className="igr:size-7" disabled={i === 0} aria-label="↑" onClick={() => move(i, -1)}>
                                                    <ArrowUp />
                                                </Button>
                                                <Button variant="ghost" size="icon" className="igr:size-7" disabled={i === channels.length - 1} aria-label="↓" onClick={() => move(i, 1)}>
                                                    <ArrowDown />
                                                </Button>
                                            </>
                                        ) : null}
                                    </li>
                                );
                            })}
                        </ul>
                    </Field>
                );
                break;
            }
            case 'send_whatsapp':
            case 'send_email':
            case 'send_sms': {
                const channel = stepChannel(node.type) ?? 'sms';
                const templates = options.templates.filter((tpl) => tpl.channel === channel);
                const fitted = fitTemplates(templates, triggerData(trigger, options), graph ? couponBefore(graph, node.id) : true);
                const fits = fitted.filter((f) => f.missing.length === 0);
                const others = fitted.filter((f) => f.missing.length > 0);
                const selected = stepTemplate(node, options.templates);
                const kind = str(c.kind, 'marketing');
                body = (
                    <>
                        <StepMessage
                            channel={channel}
                            template={selected}
                            official={channel === 'whatsapp' && (options.whatsapp?.official ?? false)}
                            readOnly={readOnly || !onCreateTemplate}
                            creating={creatingTemplate}
                            onEdit={onEditTemplate}
                            onCreate={() => onCreateTemplate?.(channel, kind)}
                        />
                        <Field
                            label={t('flows.config.template')}
                            htmlFor={id('template')}
                            help={templates.length === 0 ? t('flows.config.noTemplates') : !selected && typeof c.template_key === 'string' ? t('flows.config.libraryKey', { key: c.template_key }) : undefined}
                        >
                            <Select id={id('template')} value={selected?.id ?? ''} disabled={readOnly} onChange={(e) => set({ template_id: e.target.value || null, template_key: templates.find((tpl) => tpl.id === e.target.value)?.library_key ?? null })}>
                                <option value="">{t('flows.config.pickTemplate')}</option>
                                {fits.map(({ template: tpl }) => (
                                    <option key={tpl.id} value={tpl.id}>
                                        {tpl.name}
                                    </option>
                                ))}
                                {others.length > 0 ? (
                                    <optgroup label={t('flows.config.needsOther')}>
                                        {others.map(({ template: tpl, missing }) => (
                                            <option key={tpl.id} value={tpl.id}>
                                                {t('flows.config.needsOtherOption', { name: tpl.name, data: dataWords(t, missing) })}
                                            </option>
                                        ))}
                                    </optgroup>
                                ) : null}
                            </Select>
                        </Field>
                        <Field label={t('flows.config.kind')} htmlFor={id('kind')} help={t('flows.config.kindHelp')}>
                            <Select id={id('kind')} value={kind} disabled={readOnly} onChange={(e) => set({ kind: e.target.value })}>
                                {(['marketing', 'utility', 'transactional'] as const).map((k) => (
                                    <option key={k} value={k}>
                                        {t(`flows.kinds.${k}`)}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                        {channel === 'whatsapp' && options.whatsapp && marketingBlocked(options.whatsapp, kind) ? (
                            <Callout tone="warning">{t('flows.config.unofficialMarketing', { name: options.whatsapp.name })}</Callout>
                        ) : channel === 'whatsapp' && options.whatsapp ? (
                            <TemplateAsTextNote caps={options.whatsapp} name={options.whatsapp.name} />
                        ) : null}
                        {channel === 'whatsapp' ? (
                            <SendingNumber
                                id={id('number')}
                                numbers={options.whatsapp_numbers ?? []}
                                value={typeof c.channel_account_id === 'string' && c.channel_account_id !== '' ? c.channel_account_id : null}
                                onChange={(v) => set({ channel_account_id: v })}
                                disabled={readOnly}
                                templateId={selected?.id ?? null}
                                canSubmit={!readOnly}
                            />
                        ) : null}
                        {kind !== 'marketing' ? (
                            <Field label={t('flows.config.reason')} htmlFor={id('reason')} help={t('flows.config.reasonHelp')}>
                                <Textarea id={id('reason')} className="igr:min-h-16" maxLength={300} value={str(c.reclassify_reason)} disabled={readOnly} onChange={(e) => set({ reclassify_reason: e.target.value })} />
                            </Field>
                        ) : null}
                    </>
                );
                break;
            }
            case 'send_push':
                body = <SendPushConfig nodeId={node.id} config={c} options={options} readOnly={readOnly} onChange={set} />;
                break;
            case 'coupon': {
                const kind = str(c.kind, 'percent');
                body = (
                    <>
                        <Field label={t('flows.config.couponKind')} htmlFor={id('kind')}>
                            <Select id={id('kind')} value={kind} disabled={readOnly} onChange={(e) => set({ kind: e.target.value })}>
                                <option value="percent">{t('flows.config.couponPercent')}</option>
                                <option value="fixed_cart">{t('flows.config.couponFixed')}</option>
                                <option value="free_shipping">{t('flows.config.couponShipping')}</option>
                            </Select>
                        </Field>
                        <div className="igr:grid igr:grid-cols-2 igr:gap-2">
                            {kind !== 'free_shipping' ? (
                                <Field label={t('flows.config.amount')} htmlFor={id('amount')}>
                                    <MoneyInput id={id('amount')} currency={workspace.currency} locale={workspace.locale} percent={kind === 'percent'} value={str(c.amount)} disabled={readOnly} onValueChange={(amount) => set({ amount })} />
                                </Field>
                            ) : null}
                            <Field label={t('flows.config.expires')} htmlFor={id('expires')}>
                                <Input id={id('expires')} type="number" min={1} max={90} value={str(c.expires_in_days, '7')} disabled={readOnly} onChange={(e) => set({ expires_in_days: Number(e.target.value) || 1 })} />
                            </Field>
                            <Field label={t('flows.config.prefix')} htmlFor={id('prefix')}>
                                <Input id={id('prefix')} maxLength={12} value={str(c.prefix, 'IGR')} disabled={readOnly} onChange={(e) => set({ prefix: e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '') })} />
                            </Field>
                            <Field label={t('flows.config.minimum')} htmlFor={id('minimum')}>
                                <MoneyInput id={id('minimum')} currency={workspace.currency} locale={workspace.locale} value={str(c.minimum_amount)} disabled={readOnly} onValueChange={(v) => set({ minimum_amount: v })} />
                            </Field>
                        </div>
                    </>
                );
                break;
            }
            case 'tag':
                body = (
                    <>
                        <Field label={t('flows.config.tagsAdd')} htmlFor={id('add')}>
                            <ListInput id={id('add')} value={list(c.add)} disabled={readOnly} onValueChange={(add) => set({ add })} />
                        </Field>
                        <Field label={t('flows.config.tagsRemove')} htmlFor={id('remove')}>
                            <ListInput id={id('remove')} value={list(c.remove)} disabled={readOnly} onValueChange={(remove) => set({ remove })} />
                        </Field>
                    </>
                );
                break;
            case 'update_attribute':
                body = (
                    <>
                        <Field label={t('flows.config.attributeKey')} htmlFor={id('key')}>
                            <Input id={id('key')} maxLength={40} placeholder="interes_principal" value={str(c.key)} disabled={readOnly} onChange={(e) => set({ key: e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, '_') })} />
                        </Field>
                        <Field label={t('flows.config.attributeValue')} htmlFor={id('value')}>
                            <Input id={id('value')} maxLength={500} value={str(c.value)} disabled={readOnly} onChange={(e) => set({ value: e.target.value })} />
                        </Field>
                    </>
                );
                break;
            case 'notify_team':
                body = (
                    <>
                        <Field label={t('flows.config.notifyChannel')} htmlFor={id('channel')}>
                            <Select id={id('channel')} value={str(c.channel, 'email')} disabled={readOnly} onChange={(e) => set({ channel: e.target.value })}>
                                <option value="email">{t('flows.channels.email')}</option>
                                <option value="whatsapp">{t('flows.channels.whatsapp')}</option>
                            </Select>
                        </Field>
                        {str(c.channel, 'email') === 'email' ? (
                            <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                <input type="checkbox" checked={c.to_owners !== false} disabled={readOnly} onChange={(e) => set({ to_owners: e.target.checked })} />
                                {t('flows.config.toOwners')}
                            </label>
                        ) : null}
                        <Field label={t('flows.config.recipients')} htmlFor={id('recipients')}>
                            <ListInput id={id('recipients')} value={list(c.recipients)} disabled={readOnly} onValueChange={(recipients) => set({ recipients })} />
                        </Field>
                        <Field label={t('flows.config.message')} htmlFor={id('message')}>
                            <Textarea id={id('message')} className="igr:min-h-20" maxLength={500} value={str(c.message)} disabled={readOnly} onChange={(e) => set({ message: e.target.value })} />
                        </Field>
                    </>
                );
                break;
            case 'give_points':
                body = (
                    <Field label={t('loyalty.flowNode.points')} htmlFor={id('points')} help={t('loyalty.flowNode.pointsHelp')}>
                        <Input id={id('points')} type="number" min={1} max={100000} className="igr:w-32" value={str(c.points, '')} disabled={readOnly} onChange={(e) => set({ points: Math.max(0, Math.min(100000, Math.round(Number(e.target.value) || 0))) })} />
                    </Field>
                );
                break;
            case 'give_wallet':
                body = (
                    <Field label={t('loyalty.flowNode.amount', { currency: workspace.currency })} htmlFor={id('amount')} help={t('loyalty.flowNode.amountHelp')}>
                        <MoneyInput id={id('amount')} className="igr:w-36" currency={workspace.currency} locale={workspace.locale} value={str(c.amount)} disabled={readOnly} onValueChange={(amount) => set({ amount })} />
                    </Field>
                );
                break;
            case 'webhook':
                body = (
                    <>
                        <Field label={t('flows.config.url')} htmlFor={id('url')}>
                            <Input id={id('url')} type="url" placeholder="https://" value={str(c.url)} disabled={readOnly} onChange={(e) => set({ url: e.target.value.trim() })} />
                        </Field>
                        {webhookSecret ? (
                            <Field label={t('flows.config.secret')}>
                                <code className="igr:block igr:break-all igr:rounded-md igr:bg-muted igr:px-2 igr:py-1 igr:text-caption">{webhookSecret}</code>
                            </Field>
                        ) : null}
                    </>
                );
                break;
            case 'assign_agent': {
                const mode = str(c.mode, 'auto');
                body = (
                    <>
                        <Field label={t('flows.config.assignMode')} htmlFor={id('mode')} help={t('flows.config.assignHelp')}>
                            <Select id={id('mode')} value={mode} disabled={readOnly} onChange={(e) => set({ mode: e.target.value, user_id: e.target.value === 'user' ? (c.user_id ?? null) : null })}>
                                <option value="auto">{t('flows.config.assignAuto')}</option>
                                <option value="user">{t('flows.config.assignUser')}</option>
                            </Select>
                        </Field>
                        {mode === 'user' ? <PersonSelect id={id('user')} value={str(c.user_id)} team={options.team ?? []} disabled={readOnly} onChange={(user_id) => set({ user_id })} /> : null}
                    </>
                );
                break;
            }
            case 'lead_stage': {
                const stages = options.lead_stages ?? [];
                body = (
                    <>
                        <Field label={t('flows.config.stage')} htmlFor={id('stage')} help={t('flows.config.stageHelp')}>
                            <Select id={id('stage')} value={str(c.stage)} disabled={readOnly} onChange={(e) => set({ stage: e.target.value })}>
                                <option value="">—</option>
                                {stages.map((st) => (
                                    <option key={st.key} value={st.key}>
                                        {st.label}
                                        {new Set(stages.map((x) => x.pipeline)).size > 1 ? ` · ${st.pipeline}` : ''}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                        {stages.find((st) => st.key === c.stage)?.kind === 'lost' ? (
                            <>
                                {/* El motivo de la lista del negocio (0.92.0) y, aparte, el detalle. */}
                                <Field label={t('flows.config.lostReason')} htmlFor={id('reason-key')}>
                                    <Select id={id('reason-key')} value={str(c.lost_reason_key)} disabled={readOnly} onChange={(e) => set({ lost_reason_key: e.target.value })}>
                                        <option value="">{t('flows.config.lostReasonNone')}</option>
                                        {(options.lost_reasons ?? [])
                                            .filter((r) => !r.off || r.id === c.lost_reason_key)
                                            .map((r) => (
                                                <option key={r.id} value={r.id}>
                                                    {r.name}
                                                </option>
                                            ))}
                                    </Select>
                                </Field>
                                <Field label={t('flows.config.lostDetail')} htmlFor={id('reason')}>
                                    <Input id={id('reason')} maxLength={120} value={str(c.lost_reason)} disabled={readOnly} onChange={(e) => set({ lost_reason: e.target.value })} />
                                </Field>
                            </>
                        ) : null}
                    </>
                );
                break;
            }
            case 'crm_task': {
                const assign = str(c.assign, 'lead_owner');
                body = (
                    <>
                        <Field label={t('flows.config.taskTitle')} htmlFor={id('title')} help={t('flows.config.taskHelp')}>
                            <Input id={id('title')} maxLength={160} placeholder={t('flows.config.taskTitlePlaceholder')} value={str(c.title)} disabled={readOnly} onChange={(e) => set({ title: e.target.value })} />
                        </Field>
                        <Field label={t('flows.config.taskKind')} htmlFor={id('kind')}>
                            <Select id={id('kind')} value={str(c.kind, 'task')} disabled={readOnly} onChange={(e) => set({ kind: e.target.value })}>
                                {(['task', 'call'] as const).map((k) => (
                                    <option key={k} value={k}>
                                        {t(`flows.config.taskKinds.${k}`)}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                        <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                            <input type="checkbox" checked={c.due_in === null || c.due_in === undefined} disabled={readOnly} onChange={(e) => set({ due_in: e.target.checked ? null : { value: 1, unit: 'days' } })} />
                            {t('flows.config.taskDueToday')}
                        </label>
                        {c.due_in ? (
                            <Field label={t('flows.config.taskDue')} htmlFor={id('due')}>
                                <DurationInput id={id('due')} value={c.due_in} disabled={readOnly} onChange={(due_in) => set({ due_in })} />
                            </Field>
                        ) : null}
                        <Field label={t('flows.config.taskAssign')} htmlFor={id('assign')}>
                            <Select id={id('assign')} value={assign} disabled={readOnly} onChange={(e) => set({ assign: e.target.value, user_id: e.target.value === 'user' ? (c.user_id ?? null) : null })}>
                                <option value="lead_owner">{t('flows.config.taskLeadOwner')}</option>
                                <option value="user">{t('flows.config.assignUser')}</option>
                            </Select>
                        </Field>
                        {assign === 'user' ? <PersonSelect id={id('user')} value={str(c.user_id)} team={options.team ?? []} disabled={readOnly} onChange={(user_id) => set({ user_id })} /> : null}
                    </>
                );
                break;
            }
            case 'lead_followup': {
                const channels = list(c.channels);
                const templates = options.templates.filter((tpl) => tpl.channel === 'whatsapp' && tpl.category === 'marketing');
                body = (
                    <>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('flows.config.followUpHelp')}</p>
                        <fieldset className="igr:space-y-1">
                            <legend className="igr:text-support igr:font-medium">{t('flows.config.followUpChannels')}</legend>
                            {(['whatsapp', 'email'] as const).map((ch) => (
                                <label key={ch} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                    <input
                                        type="checkbox"
                                        checked={channels.includes(ch)}
                                        disabled={readOnly}
                                        onChange={(e) => set({ channels: (['whatsapp', 'email'] as const).filter((x) => (x === ch ? e.target.checked : channels.includes(x))) })}
                                    />
                                    {t(`flows.channels.${ch}`)}
                                </label>
                            ))}
                        </fieldset>
                        <Field label={t('flows.config.followUpStep')} htmlFor={id('step')}>
                            <Input id={id('step')} type="number" min={1} max={10} className="igr:w-24" value={str(c.step, '1')} disabled={readOnly} onChange={(e) => set({ step: Math.max(1, Math.min(10, Math.round(Number(e.target.value) || 1))) })} />
                        </Field>
                        {channels.includes('whatsapp') ? (
                            <Field label={t('flows.config.followUpTemplate')} htmlFor={id('template')}>
                                <Select id={id('template')} value={str(c.template_id)} disabled={readOnly} onChange={(e) => set({ template_id: e.target.value || null })}>
                                    <option value="">{t('flows.config.followUpTemplateDefault')}</option>
                                    {templates.map((tpl) => (
                                        <option key={tpl.id} value={tpl.id}>
                                            {tpl.name}
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                        ) : null}
                    </>
                );
                break;
            }
            case 'chat_reply':
                body = (
                    <Field label={t('flows.config.chatReplyText')} htmlFor={id('text')} help={t('flows.config.chatReplyHelp', { variable: '{{ contacto.nombre }}' })}>
                        <Textarea id={id('text')} className="igr:min-h-24" maxLength={CHAT_REPLY_MAX} value={str(c.text)} disabled={readOnly} onChange={(e) => set({ text: e.target.value })} />
                    </Field>
                );
                break;
            case 'chat_form':
                body = (
                    <Field label={t('channels.forms.label')} htmlFor={id('form')} help={t('flows.config.chatFormHelp')}>
                        <ChatFormPicker
                            id={id('form')}
                            kinds={['booking', 'quote', 'qualify']}
                            value={str(c.source_id) ? { kind: str(c.form) as ChatFormKind, source: str(c.source_id) } : null}
                            disabled={readOnly}
                            onChange={(ref) => set({ form: ref?.kind ?? null, source_id: ref?.source ?? null })}
                        />
                    </Field>
                );
                break;
            case 'ai_reactivate':
                body = <AiReactivateConfig nodeId={node.id} config={c} options={options} readOnly={readOnly} onChange={set} />;
                break;
            case 'exit':
                body = <p className="igr:text-support igr:text-muted-foreground">{t('flows.config.exitHelp')}</p>;
                break;
        }
    }

    return (
        <div className="igr:space-y-4">
            {/* Lo que le falta, primero: es a lo que viene quien abre un paso marcado en rojo. El nombre del paso está en la cabecera. */}
            {issues.length > 0 ? (
                <ul className="igr:space-y-1 igr:rounded-lg igr:bg-destructive-soft igr:px-3 igr:py-2.5 igr:text-support igr:text-destructive">
                    {issues.map((m) => (
                        <li key={m} className="igr:flex igr:gap-2">
                            <CircleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden />
                            {m}
                        </li>
                    ))}
                </ul>
            ) : null}
            {t(`flows.nodeHelp.${node.type}`, { defaultValue: '' }) !== '' ? <p className="igr:text-support igr:text-pretty igr:text-muted-foreground">{t(`flows.nodeHelp.${node.type}`)}</p> : null}
            {body}
            {!readOnly ? (
                <div className="igr:border-t igr:pt-3">
                    <Button variant="ghost" size="sm" className="igr:-ml-2 igr:text-muted-foreground igr:hover:text-destructive" onClick={onDelete}>
                        <Trash2 />
                        {t('flows.builder.deleteNode')}
                    </Button>
                </div>
            ) : null}
        </div>
    );
}

/** Una persona del equipo (asignar o dueño de la tarea). */
function PersonSelect({ id, value, team, disabled, onChange }: { id: string; value: string; team: { id: string; name: string }[]; disabled: boolean; onChange: (v: string | null) => void }) {
    const { t } = useTranslation();
    return (
        <Field label={t('flows.config.person')} htmlFor={id}>
            <Select id={id} value={value} disabled={disabled} onChange={(e) => onChange(e.target.value || null)}>
                <option value="">—</option>
                {team.map((m) => (
                    <option key={m.id} value={m.id}>
                        {m.name}
                    </option>
                ))}
            </Select>
        </Field>
    );
}

/** Qué tiene que pasar, por grupos y con lo del negocio primero (`eventGroups.ts`). `empty`: qué significa no elegir nada. */
export function EventSelect({ id, value, events, onChange, disabled, empty }: { id?: string; value: string; events: string[]; onChange: (v: string) => void; disabled: boolean; empty?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Select id={id} value={value} disabled={disabled} onChange={(e) => onChange(e.target.value)}>
            <option value="">{empty ?? t('flows.settings.pickEvent')}</option>
            {groupedEvents(events, businessKind(workspace), value).map(({ group, events: list }) =>
                group === null ? (
                    list.map((ev) => (
                        <option key={ev} value={ev}>
                            {eventLabel(t, ev)}
                        </option>
                    ))
                ) : (
                    <optgroup key={group} label={t(`flows.eventGroups.${group}`)}>
                        {list.map((ev) => (
                            <option key={ev} value={ev}>
                                {eventLabel(t, ev)}
                            </option>
                        ))}
                    </optgroup>
                ),
            )}
        </Select>
    );
}

function ConditionConfig({ nodeId, config, readOnly, onChange }: { nodeId: string; config: Config; readOnly: boolean; onChange: (c: Config) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { flowId = '' } = useParams();
    const segmentOptions = useSegmentOptions(workspace.id);
    const mode = str(config.mode, 'segment');
    const definition = completeGroup((config.definition ?? { op: 'and', conditions: [] }) as Group);
    const exitIfNo = config.exit_if_no === true;
    const switchMode = (next: string) =>
        onChange(
            next === 'context'
                ? { mode: 'context', path: 'last_event.props.button_payload', operator: 'eq', value: '', exit_if_no: exitIfNo }
                : next === 'date'
                  ? { mode: 'date', anchor: 'appointment', offset: { value: 48, unit: 'hours' }, exit_if_no: exitIfNo }
                  : next === 'says'
                    ? { mode: 'says', phrase: '', exit_if_no: exitIfNo }
                    : { mode: 'segment', definition: { op: 'and', conditions: [] }, exit_if_no: exitIfNo },
        );

    if (mode === 'date') {
        return (
            <>
                <Field label={t('flows.config.conditionMode')} htmlFor="cond-mode">
                    <ConditionModeSelect value={mode} disabled={readOnly} onChange={switchMode} />
                </Field>
                <DateAnchorFields nodeId={nodeId} config={config} readOnly={readOnly} onChange={(patch) => onChange({ ...config, ...patch })} kind="condition" />
                <label className="igr:flex igr:items-start igr:gap-2 igr:text-support">
                    <input type="checkbox" className="igr:mt-0.5" checked={exitIfNo} disabled={readOnly} onChange={(e) => onChange({ ...config, exit_if_no: e.target.checked })} />
                    {t('flows.config.exitIfNo')}
                </label>
            </>
        );
    }

    return (
        <>
            <Field label={t('flows.config.conditionMode')} htmlFor="cond-mode">
                <ConditionModeSelect value={mode} disabled={readOnly} onChange={switchMode} />
            </Field>
            {mode === 'says' ? (
                <SaysField id={`cond-says-${nodeId}`} value={str(config.phrase)} path={`flujos/${flowId}`} readOnly={readOnly} hint={`${t('says.hint')} ${t('flows.config.saysHelp')}`} onChange={(phrase) => onChange({ ...config, phrase })} />
            ) : mode === 'context' ? (
                <>
                    <Field label={t('flows.config.contextPath')} htmlFor="cond-path" help={t('flows.config.contextHelp')}>
                        <Input id="cond-path" value={str(config.path)} disabled={readOnly} onChange={(e) => onChange({ ...config, path: e.target.value.trim() })} />
                    </Field>
                    <div className="igr:grid igr:grid-cols-[auto_1fr] igr:gap-2">
                        <Select aria-label="operador" value={str(config.operator, 'eq')} disabled={readOnly} onChange={(e) => onChange({ ...config, operator: e.target.value })}>
                            {['eq', 'neq', 'gte', 'lte', 'contains', 'exists'].map((op) => (
                                <option key={op} value={op}>
                                    {t(`flows.operators.${op}`)}
                                </option>
                            ))}
                        </Select>
                        <Input aria-label={t('flows.config.filterValue')} value={str(config.value)} disabled={readOnly} onChange={(e) => onChange({ ...config, value: e.target.value })} />
                    </div>
                </>
            ) : segmentOptions.isPending ? (
                <Skeleton className="igr:h-24" />
            ) : segmentOptions.data ? (
                <BuilderContext.Provider value={{ ws: workspace.id, options: segmentOptions.data, readOnly, errors: {}, currency: workspace.currency, locale: workspace.locale }}>
                    <div className="igr:rounded-lg igr:bg-muted/60 igr:p-2.5">
                        {definition.conditions.length === 0 ? (
                            readOnly ? null : <AddConditionMenu onAdd={(type) => onChange({ ...config, definition: { ...definition, conditions: [defaultCondition(type)] } })} />
                        ) : (
                            <GroupEditor group={definition} path={[]} root={definition} setRoot={(g) => onChange({ ...config, definition: g })} />
                        )}
                    </div>
                </BuilderContext.Provider>
            ) : null}
            <label className="igr:flex igr:items-start igr:gap-2 igr:text-support">
                <input type="checkbox" className="igr:mt-0.5" checked={exitIfNo} disabled={readOnly} onChange={(e) => onChange({ ...config, exit_if_no: e.target.checked })} />
                {t('flows.config.exitIfNo')}
            </label>
        </>
    );
}

function ConditionModeSelect({ value, disabled, onChange }: { value: string; disabled: boolean; onChange: (mode: string) => void }) {
    const { t } = useTranslation();
    return (
        <Select id="cond-mode" value={value} disabled={disabled} onChange={(e) => onChange(e.target.value)}>
            <option value="segment">{t('flows.config.segmentMode')}</option>
            <option value="says">{t('flows.config.saysMode')}</option>
            <option value="context">{t('flows.config.contextMode')}</option>
            <option value="date">{t('flows.config.dateMode')}</option>
        </Select>
    );
}

/** Fechas que llegan con el disparador y se pueden elegir sin escribir la ruta. */
const DATE_PATHS = ['fields.event_date', 'fields.date', 'renewal_at', 'order.created_at'];

/**
 * La fecha de referencia de una espera «hasta una fecha» (`wait` con `mode: until_date`) o de «¿falta más de…?»
 * (`condition` con `mode: date`): la cita que empezó la automatización o una fecha del disparador, cuánto antes o
 * después y qué hacer si ya pasó (hub/CLAUDE.md §7, FlowDates).
 */
function DateAnchorFields({ nodeId, config: c, readOnly, onChange, kind }: { nodeId: string; config: Config; readOnly: boolean; onChange: (patch: Config) => void; kind: 'wait' | 'condition' }) {
    const { t } = useTranslation();
    const id = (name: string) => `node-${nodeId}-${name}`;
    const anchor = str(c.anchor, 'appointment');
    const path = str(c.path);
    return (
        <>
            <Field label={t('flows.config.anchor')} htmlFor={id('anchor')} help={anchor === 'appointment' ? t('flows.config.anchorAppointmentHelp') : undefined}>
                <Select id={id('anchor')} value={anchor} disabled={readOnly} onChange={(e) => onChange(e.target.value === 'prop' ? { anchor: 'prop', path: path || 'fields.event_date' } : { anchor: 'appointment', path: undefined })}>
                    <option value="appointment">{t('flows.config.anchorAppointment')}</option>
                    <option value="prop">{t('flows.config.anchorProp')}</option>
                </Select>
            </Field>
            {anchor === 'prop' ? (
                <Field label={t('flows.config.anchorPath')} htmlFor={id('path')} help={t('flows.config.anchorPathHelp')}>
                    <Select id={id('path')} value={DATE_PATHS.includes(path) ? path : '__other'} disabled={readOnly} onChange={(e) => onChange({ path: e.target.value === '__other' ? '' : e.target.value })}>
                        {DATE_PATHS.map((p) => (
                            <option key={p} value={p}>
                                {t(`flows.anchors.paths.${p.replace(/\./g, '_')}`)}
                            </option>
                        ))}
                        <option value="__other">{t('flows.config.anchorOther')}</option>
                    </Select>
                    {!DATE_PATHS.includes(path) ? (
                        <Input
                            className="igr:mt-1.5"
                            aria-label={t('flows.config.anchorPathOther')}
                            placeholder={t('flows.config.anchorPathPlaceholder')}
                            value={path}
                            disabled={readOnly}
                            onChange={(e) => onChange({ path: e.target.value.trim() })}
                        />
                    ) : null}
                </Field>
            ) : null}
            {kind === 'wait' ? (
                <>
                    <Field label={t('flows.config.offset')} htmlFor={id('offset')}>
                        <div className="igr:space-y-1.5">
                            <DurationInput id={id('offset')} value={c.offset} disabled={readOnly} onChange={(offset) => onChange({ offset })} />
                            <Select aria-label={t('flows.config.direction')} value={str(c.direction, 'before')} disabled={readOnly} onChange={(e) => onChange({ direction: e.target.value })}>
                                <option value="before">{t('flows.config.before')}</option>
                                <option value="after">{t('flows.config.after')}</option>
                            </Select>
                        </div>
                    </Field>
                    <Field label={t('flows.config.ifPast')} htmlFor={id('if-past')} help={t('flows.config.ifPastHelp')}>
                        <Select id={id('if-past')} value={str(c.if_past, 'continue')} disabled={readOnly} onChange={(e) => onChange({ if_past: e.target.value })}>
                            <option value="continue">{t('flows.config.ifPastContinue')}</option>
                            <option value="exit">{t('flows.config.ifPastExit')}</option>
                        </Select>
                    </Field>
                </>
            ) : (
                <Field label={t('flows.config.moreThan')} htmlFor={id('offset')} help={t('flows.config.moreThanHelp')}>
                    <DurationInput id={id('offset')} value={c.offset} disabled={readOnly} onChange={(offset) => onChange({ offset })} />
                </Field>
            )}
        </>
    );
}


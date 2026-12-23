import { MessageCircle } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Card, CardHeading } from '@/components/ui/card';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { EmptyState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { waLanguageName } from '@/features/channels/waLanguage';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useWaSources, type WaVariables } from '../api';
import { missingWaSlots, waBodyOf } from '../content';
import { PhoneMock, WaBubble } from '../editor/MessageMock';
import { VariablePicker } from '../editor/VariablePicker';
import { useTokenText } from './useTokenText';

/*
 * «Usar una plantilla que ya está aprobada en Meta»: elegirla y decir qué dato va en cada parámetro. Es el camino de
 * antes (0.28.0: el principal es escribir el mensaje en el editor y enviarlo a Meta desde aquí).
 */

export interface WaMappingValue {
    wa_template_id: string | null;
    variables: WaVariables;
}

export function WaMappingEditor({ value, onChange, canEdit }: { value: WaMappingValue; onChange: (patch: Partial<WaMappingValue>) => void; canEdit: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const sources = useWaSources(workspace.id);
    const source = sources.data?.find((s) => s.id === value.wa_template_id);
    const missing = source ? missingWaSlots(source.slots, value.variables) : [];
    const setVar = (part: 'header' | 'body' | 'buttons', key: string, v: string) => onChange({ variables: { ...value.variables, [part]: { ...(value.variables[part] ?? {}), [key]: v } } });

    return (
        <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_340px]">
            <Card>
                <CardHeading title={t('templates.wa.title')} description={t('templates.wa.help')} className="igr:grid-cols-1" />
                <div className="igr:space-y-4 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                    {sources.isPending ? (
                        <Skeleton className="igr:h-9" />
                    ) : (sources.data ?? []).length === 0 ? (
                        <EmptyState icon={MessageCircle} title={t('templates.wa.noneTitle')} description={t('templates.wa.editor.noApproved')} />
                    ) : (
                        <Field label={t('templates.wa.source')}>
                            {(field) => (
                                <Select {...field} value={value.wa_template_id ?? ''} disabled={!canEdit} onChange={(e) => onChange({ wa_template_id: e.target.value || null, variables: {} })}>
                                    <option value="">{t('templates.wa.choose')}</option>
                                    {(sources.data ?? []).map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.name} · {waLanguageName(s.language)} · {t(`templates.wa.status.${s.status}`, { defaultValue: s.status })}
                                        </option>
                                    ))}
                                </Select>
                            )}
                        </Field>
                    )}
                    {source ? (
                        <>
                            {source.slots.header_media ? (
                                <MappingRow
                                    label={t('templates.wa.headerMedia', { kind: t(`templates.wa.media.${source.slots.header_media}`) })}
                                    value={value.variables.header_media ?? ''}
                                    onChange={(v) => onChange({ variables: { ...value.variables, header_media: v } })}
                                    disabled={!canEdit}
                                    missing={missing.includes('header_media')}
                                />
                            ) : null}
                            {source.slots.header.map((k) => (
                                <MappingRow key={`h${k}`} label={t('templates.wa.headerParam', { key: k })} value={value.variables.header?.[k] ?? ''} onChange={(v) => setVar('header', k, v)} disabled={!canEdit} missing={missing.includes(`header.${k}`)} />
                            ))}
                            {source.slots.body.map((k) => (
                                <MappingRow key={`b${k}`} label={t('templates.wa.bodyParam', { key: k })} value={value.variables.body?.[k] ?? ''} onChange={(v) => setVar('body', k, v)} disabled={!canEdit} missing={missing.includes(`body.${k}`)} />
                            ))}
                            {source.slots.buttons.map((b) =>
                                b.needs_value || b.type === 'quick_reply' ? (
                                    <MappingRow
                                        key={`btn${b.index}`}
                                        label={t(b.type === 'quick_reply' ? 'templates.wa.buttonPayload' : b.type === 'copy_code' ? 'templates.wa.buttonCode' : 'templates.wa.buttonUrl', { text: b.text })}
                                        value={value.variables.buttons?.[String(b.index)] ?? ''}
                                        onChange={(v) => setVar('buttons', String(b.index), v)}
                                        disabled={!canEdit}
                                        missing={missing.includes(`buttons.${b.index}`)}
                                    />
                                ) : null,
                            )}
                            {source.slots.header.length + source.slots.body.length + source.slots.buttons.length === 0 && !source.slots.header_media ? (
                                <p className="igr:text-support igr:text-muted-foreground">{t('templates.wa.noParams')}</p>
                            ) : null}
                        </>
                    ) : null}
                </div>
            </Card>
            {source ? (
                <div className="igr:space-y-2">
                    <PhoneMock business={workspace.name}>
                        <WaBubble body={waBodyOf(source)?.body ?? ''} />
                    </PhoneMock>
                    <p className="igr:text-center igr:text-caption igr:text-muted-foreground">{t('templates.wa.editor.approvedHelp')}</p>
                </div>
            ) : null}
        </div>
    );
}

function MappingRow({ label, value, onChange, disabled, missing }: { label: string; value: string; onChange: (v: string) => void; disabled: boolean; missing: boolean }) {
    const { t } = useTranslation();
    const { text, write, insert } = useTokenText(value, onChange);
    return (
        <Field label={label} error={missing ? t('templates.wa.missing') : undefined}>
            {(field) => (
                <div className="igr:flex igr:gap-2">
                    <Input {...field} value={text} onChange={(e) => write(e.target.value)} disabled={disabled} placeholder={t('templates.wa.placeholder')} />
                    <VariablePicker size="icon" disabled={disabled} label={t('templates.variables.insertIn', { field: label })} onPick={(expr) => insert(expr, field.id)} />
                </div>
            )}
        </Field>
    );
}

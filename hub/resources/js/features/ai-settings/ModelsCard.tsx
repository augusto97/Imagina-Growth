import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { SaveBar } from '@/components/SaveBar';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Fold } from '@/components/ui/fold';
import { Select } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { SettingsRow } from '@/components/ui/settings';
import { errorMessage } from '@/features/contacts/errors';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useSaveAiModels } from './api';
import { type AiSettingsData, type AiTier, type ChoiceDraft, type ModelsDraft, connectedProviders, draftFrom, effortsOf, featureOverrides, featuresOf, parseChoiceValue, sameDraft, tierMissing, withValue } from './logic';
import { useEffortName, useModelName } from './names';

const TIERS: readonly AiTier[] = ['main', 'fast'];
/** El aire de una fila dentro de la tarjeta (el de `CARD_ROW`). */
const ROW = 'igr:px-4 igr:py-4 igr:first:pt-4 igr:last:pb-4 igr:sm:px-5';

/** Qué modelo usa cada cosa con la clave propia (0.70.0): los dos grupos y, plegado, una función con otro modelo. */
export function ModelsCard({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveAiModels(workspace.id);
    const initial = draftFrom(data);
    const [draft, setDraft] = useState<ModelsDraft>(initial);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const dirty = !sameDraft(draft, initial);
    const overrides = featureOverrides(draft);

    const submit = () =>
        save.mutate(draft, {
            onSuccess: () => {
                setErrors({});
                toast.success(t('aiSettings.models.saved'));
            },
            onError: (e) => {
                if (isApiError(e) && Object.keys(e.fieldErrors).length > 0) setErrors(e.fieldErrors);
                toast.error(errorMessage(e, t));
            },
        });
    useUnsaved(dirty, submit);

    const setTier = (tier: AiTier, value: ChoiceDraft) => setDraft((d) => ({ ...d, [tier]: value }));
    const setFeature = (key: string, value: ChoiceDraft) => setDraft((d) => ({ ...d, features: { ...d.features, [key]: value } }));

    return (
        <div>
            <Card className="igr:overflow-hidden">
                <CardHeading title={t('aiSettings.models.title')} description={t(data.can_manage ? 'aiSettings.models.description' : 'aiSettings.models.readOnly')} />
                <div className={CARD_ROWS}>
                    {TIERS.map((tier) => (
                        <SettingsRow key={tier} className={ROW} htmlFor={`ai-${tier}-model`} label={t(`aiSettings.tiers.${tier}.title`)} help={t(`aiSettings.tiers.${tier}.description`)}>
                            <ChoiceFields
                                data={data}
                                idPrefix={`ai-${tier}`}
                                value={draft[tier]}
                                onChange={(v) => setTier(tier, v)}
                                empty={data.access.platform_pays ? 'platform' : 'none'}
                                platformLabel={data.platform[tier]}
                                error={errors[tier]}
                            />
                            {tierMissing(draft, tier, data.access.platform_pays) ? <p className="igr:mt-1.5 igr:text-support igr:text-warning">{t('aiSettings.models.tierMissing')}</p> : null}
                        </SettingsRow>
                    ))}
                    <Fold label={t('aiSettings.models.advanced')} hint={overrides > 0 ? t('aiSettings.models.overrides', { count: overrides }) : t('aiSettings.models.advancedHelp')}>
                        <div className={CARD_ROWS}>
                            {TIERS.flatMap((tier) =>
                                featuresOf(data.features, tier).map((f) => (
                                    <SettingsRow
                                        key={f.key}
                                        className={ROW}
                                        htmlFor={`ai-f-${f.key}-model`}
                                        label={t(`platformSettings.ai.features.${f.key}.name`, { defaultValue: f.key })}
                                        help={t(`platformSettings.ai.features.${f.key}.help`, { defaultValue: '' })}
                                    >
                                        <ChoiceFields
                                            data={data}
                                            idPrefix={`ai-f-${f.key}`}
                                            value={draft.features[f.key] ?? { value: '', effort: '' }}
                                            onChange={(v) => setFeature(f.key, v)}
                                            empty="group"
                                            platformLabel={f.platform}
                                            error={errors[`features.${f.key}`]}
                                        />
                                        <EffectiveLine feature={f} />
                                    </SettingsRow>
                                )),
                            )}
                        </div>
                    </Fold>
                </div>
            </Card>
            {data.can_manage ? <SaveBar dirty={dirty} saving={save.isPending} onSave={submit} onDiscard={() => setDraft(initial)} /> : null}
        </div>
    );
}

function EffectiveLine({ feature }: { feature: AiSettingsData['features'][number] }) {
    const { t } = useTranslation();
    const name = useModelName();
    const effort = useEffortName();
    const e = feature.effective;
    if (!e) return <p className="igr:mt-1.5 igr:text-support igr:text-warning">{t('aiSettings.models.noRoute')}</p>;
    return (
        <p className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">
            {t(e.own ? 'aiSettings.models.nowOwn' : 'aiSettings.models.nowPlatform', { model: name(e.model) })}
            {e.effort ? ` · ${effort(e.effort)}` : ''}
        </p>
    );
}

function ChoiceFields({
    data,
    idPrefix,
    value,
    onChange,
    empty,
    platformLabel,
    error,
}: {
    data: AiSettingsData;
    idPrefix: string;
    value: ChoiceDraft;
    onChange: (value: ChoiceDraft) => void;
    /** Qué dice la opción vacía: lo de la plataforma, «como su grupo» o «sin elegir». */
    empty: 'platform' | 'group' | 'none';
    platformLabel: { model: string; effort: string | null };
    error?: string | undefined;
}) {
    const { t } = useTranslation();
    const name = useModelName();
    const effortName = useEffortName();
    const parsed = parseChoiceValue(value.value);
    const efforts = parsed ? effortsOf(data, parsed.provider, parsed.model) : [];
    const disabled = !data.can_manage;
    const included = t('aiSettings.models.platformOption', { model: name(platformLabel.model), effort: effortName(platformLabel.effort) ?? '' });

    return (
        <div className="igr:space-y-1.5">
            <div className="igr:grid igr:gap-2">
                <Select
                    id={`${idPrefix}-model`}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={error ? `${idPrefix}-error` : undefined}
                    value={value.value}
                    disabled={disabled}
                    onChange={(e) => onChange(withValue(data, value, e.target.value))}
                >
                    <option value="">{empty === 'platform' ? included : empty === 'group' ? t('aiSettings.models.asGroup') : t('aiSettings.models.none')}</option>
                    {empty === 'group' && data.access.platform_pays ? <option value="platform">{included}</option> : null}
                    {connectedProviders(data.providers).map((p) => (
                        <optgroup key={p.key} label={t('aiSettings.models.yourKey', { provider: p.label })}>
                            {p.models.map((m) => (
                                <option key={m} value={`${p.key}::${m}`}>
                                    {name(m)}
                                </option>
                            ))}
                        </optgroup>
                    ))}
                </Select>
                {/* El esfuerzo solo sale cuando el modelo elegido lo tiene: sin elegir uno quedaba un desplegable apagado en cada fila. */}
                {efforts.length > 0 ? (
                    <Select aria-label={t('aiSettings.models.effort')} value={value.effort} disabled={disabled} onChange={(e) => onChange({ ...value, effort: e.target.value })}>
                        <option value="">{t('aiSettings.models.effortOf', { effort: t('aiSettings.models.effortDefault') })}</option>
                        {efforts.map((e) => (
                            <option key={e} value={e}>
                                {t('aiSettings.models.effortOf', { effort: effortName(e) })}
                            </option>
                        ))}
                    </Select>
                ) : null}
            </div>
            {parsed && parsed.provider !== 'platform' && parsed.provider !== 'anthropic' && value.effort !== '' ? (
                <p className="igr:text-caption igr:text-muted-foreground">{t('aiSettings.models.effortNote')}</p>
            ) : null}
            <FieldError id={`${idPrefix}-error`} htmlFor={`${idPrefix}-model`} message={error} />
        </div>
    );
}

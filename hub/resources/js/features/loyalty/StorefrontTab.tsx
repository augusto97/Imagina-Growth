import { Gift, Store } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { SaveBar } from '@/components/SaveBar';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { CopyField } from '@/components/ui/copy-field';
import { SegmentedControl } from '@/components/ui/segmented';
import { Switch } from '@/components/ui/switch';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { PluginDownloadButton } from '@/features/sites/PluginDownload';
import { useLoyaltyMutations } from './api';
import { singularOf } from './pointsName';
import { previewProgram } from './preview';
import { toProgramDraft, toTierDrafts } from './program';
import type { LauncherPosition, LoyaltyOverview, Storefront, StorePlugin } from './types';
import { LoyaltyWidgetPreview, PreviewAside } from './WidgetPreview';

/** Lo que se pega en la tienda para mostrar el programa (los bloques de Gutenberg pintan lo mismo). */
export const STOREFRONT_SHORTCODES = [
    { key: 'program', code: '[igr_program]' },
    { key: 'loyalty', code: '[igr_loyalty]' },
] as const;

/** Lo que el botón muestra hoy en la tienda: encendido, apagado o encendido con el programa sin activar (no sale). */
export function launcherState(storefront: Storefront, status: LoyaltyOverview['program']['status']): 'on' | 'off' | 'waiting' {
    if (!storefront.launcher) return 'off';
    return status === 'active' ? 'on' : 'waiting';
}

/**
 * «En tu tienda» (0.30.0, revisión de módulos W6): el botón flotante de recompensas y dónde aparece el programa
 * (Mi cuenta, la ficha, `[igr_program]` y `[igr_loyalty]` con sus bloques), con el aviso de los sitios con un plugin
 * anterior al que lo muestra.
 */
export function StorefrontTab({ data }: { data: LoyaltyOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const { saveStorefront } = useLoyaltyMutations(workspace.id);
    const [draft, setDraft] = useState<Storefront>(data.storefront);
    const dirty = draft.launcher !== data.storefront.launcher || draft.position !== data.storefront.position;
    const state = launcherState(data.storefront, data.program.status);
    const save = () =>
        saveStorefront.mutate(draft, {
            onSuccess: () => toast.success(t(draft.launcher ? 'loyalty.storefront.savedOn' : 'loyalty.storefront.savedOff')),
            onError: (error) => toast.error(errorMessage(error, t)),
        });
    useUnsaved(dirty, save, { within: ['tab'] });
    const preview = previewProgram({ ...toProgramDraft(data.program), rewards: data.rewards.filter((r) => r.status === 'active'), tiers: toTierDrafts(data.tiers) });
    const positions: { value: LauncherPosition; label: string }[] = [
        { value: 'left', label: t('loyalty.storefront.left') },
        { value: 'right', label: t('loyalty.storefront.right') },
    ];

    return (
        <div className="igr:space-y-4">
            <OldPlugin plugin={data.plugin} />
            <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_24rem]">
                <div className="igr:min-w-0 igr:space-y-4">
                    <Card>
                        <CardHeader>
                            <CardTitle className="igr:flex igr:items-center igr:gap-2">
                                <Gift className="igr:size-4 igr:text-primary" aria-hidden />
                                {t('loyalty.storefront.launcherTitle')}
                            </CardTitle>
                            <CardDescription>{t('loyalty.storefront.launcherHelp')}</CardDescription>
                        </CardHeader>
                        <CardContent className="igr:space-y-4">
                            <Switch
                                checked={draft.launcher}
                                onCheckedChange={(launcher) => setDraft((d) => ({ ...d, launcher }))}
                                disabled={!canManage}
                                label={t('loyalty.storefront.launcherLabel')}
                                description={t(`loyalty.storefront.state.${state}`)}
                            />
                            {draft.launcher ? (
                                <div className="igr:space-y-1.5">
                                    <p className="igr:text-support igr:font-medium">{t('loyalty.storefront.position')}</p>
                                    <SegmentedControl
                                        value={draft.position}
                                        onChange={(position) => canManage && setDraft((d) => ({ ...d, position }))}
                                        options={positions}
                                        label={t('loyalty.storefront.position')}
                                        size="sm"
                                    />
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('loyalty.storefront.positionHelp')}</p>
                                </div>
                            ) : null}
                            {canManage ? (
                                <SaveBar dirty={dirty} saving={saveStorefront.isPending} onSave={save} onDiscard={() => setDraft(data.storefront)} />
                            ) : (
                                <p className="igr:text-caption igr:text-muted-foreground">{t('loyalty.storefront.readOnly')}</p>
                            )}
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader>
                            <CardTitle className="igr:flex igr:items-center igr:gap-2">
                                <Store className="igr:size-4 igr:text-primary" aria-hidden />
                                {t('loyalty.storefront.whereTitle')}
                            </CardTitle>
                            <CardDescription>{t('loyalty.storefront.whereHelp')}</CardDescription>
                        </CardHeader>
                        <CardContent className="igr:space-y-4">
                            <ul className="igr:space-y-2 igr:text-support">
                                <li>
                                    <strong className="igr:font-medium">{t('loyalty.storefront.account')}</strong> {t('loyalty.storefront.accountHelp')}
                                </li>
                                <li>
                                    <strong className="igr:font-medium">{t('loyalty.storefront.product')}</strong> {t('loyalty.storefront.productHelp')}
                                </li>
                            </ul>
                            {STOREFRONT_SHORTCODES.map((s) => (
                                <CopyField key={s.key} mono label={t(`loyalty.storefront.codes.${s.key}.label`)} value={s.code} hint={t(`loyalty.storefront.codes.${s.key}.hint`)} />
                            ))}
                            <p className="igr:text-caption igr:text-muted-foreground">{t('loyalty.storefront.cache')}</p>
                        </CardContent>
                    </Card>
                </div>
                <PreviewAside
                    title={t('loyalty.preview.title')}
                    description={t(draft.launcher ? 'loyalty.storefront.previewOn' : 'loyalty.storefront.previewOff')}
                    initialView={draft.launcher ? 'panel' : 'product'}
                >
                    {({ view, device }) => (
                        <LoyaltyWidgetPreview
                            program={preview}
                            names={{ plural: data.program.currency_name, singular: singularOf(data.program) }}
                            position={draft.position}
                            launcher={draft.launcher}
                            view={draft.launcher ? view : 'product'}
                            device={device}
                        />
                    )}
                </PreviewAside>
            </div>
        </div>
    );
}

/** Los sitios con un plugin anterior al 0.1.10 solo muestran «Mis recompensas» en Mi cuenta: el aviso con la descarga. */
function OldPlugin({ plugin }: { plugin: StorePlugin }) {
    const { t } = useTranslation();
    if (plugin.old_sites.length === 0) return null;
    return (
        <Callout tone="info" title={t('loyalty.storefront.plugin.title', { version: plugin.version })} action={<PluginDownloadButton size="sm" />}>
            <p>{t('loyalty.storefront.plugin.body', { count: plugin.old_sites.length })}</p>
            <ul className="igr:mt-1 igr:list-disc igr:pl-4">
                {plugin.old_sites.map((s) => (
                    <li key={s.id}>
                        {s.plugin_version ? t('loyalty.storefront.plugin.site', { name: s.name, version: s.plugin_version }) : t('loyalty.storefront.plugin.siteUnknown', { name: s.name })}
                    </li>
                ))}
            </ul>
        </Callout>
    );
}

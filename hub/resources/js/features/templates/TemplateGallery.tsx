import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Select } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { businessKind } from '@/features/flows/business';
import { useGallery, useInstallFromGallery } from '@/features/gallery/api';
import { GalleryPreviewDialog } from '@/features/gallery/GalleryPreviewDialog';
import { GalleryThumb } from '@/features/gallery/GalleryThumb';
import { datesLast } from '@/features/gallery/order';
import type { GalleryChannel, GalleryEntry, GalleryGoal } from '@/features/gallery/types';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { CHANNEL_ICON, ITEM_CARD } from './TemplateItems';
import { notifySubmission, StateText } from './WaStatus';

const GOALS: GalleryGoal[] = ['welcome', 'promotion', 'news', 'reminder', 'event_invite', 'seasonal', 'survey', 'review', 'follow_up'];
const GRID = 'igr:grid igr:gap-4 igr:sm:grid-cols-2 igr:lg:grid-cols-3 igr:2xl:grid-cols-4';

/** La galería (modulos.md M08): mensajes listos por objetivo y para tu tipo de negocio, en WhatsApp y correo. */
export function TemplateGallery() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const canEdit = useCan('manageMarketing');
    const [goal, setGoal] = useState<GalleryGoal | 'all'>('all');
    const [channel, setChannel] = useState<'' | GalleryChannel>('');
    const [scope, setScope] = useState<'mine' | 'all'>('mine');
    const gallery = useGallery(workspace.id, scope === 'all' ? { vertical: 'all' } : {});
    const install = useInstallFromGallery(workspace.id);
    const [preview, setPreview] = useState<GalleryEntry | null>(null);
    const all = gallery.data?.data;
    const entries = useMemo(
        () =>
            (all ?? [])
                .filter((e) => (goal === 'all' || e.goal === goal) && (channel === '' || e.channel === channel))
                // Primero las de la galería (gal_*), luego las de las automatizaciones y al final las de cada fecha; WhatsApp antes que correo.
                .sort((a, b) => datesLast(a, b) || Number(a.flow !== null) - Number(b.flow !== null) || Number(a.channel !== 'whatsapp') - Number(b.channel !== 'whatsapp')),
        [all, goal, channel],
    );
    const goals = GOALS.filter((g) => g === goal || (all ?? []).some((e) => e.goal === g));
    const reset = () => {
        setGoal('all');
        setChannel('');
    };
    const openTemplate = (id: string) => void navigate(`/w/${workspace.id}/plantillas/${id}`);

    const run = (entry: GalleryEntry) =>
        install.mutate(
            { key: entry.key },
            {
                onSuccess: (res) => {
                    if (res.whatsapp_submission) notifySubmission(t, res.whatsapp_submission);
                    else toast.success(t('templates.gallery.installed', { name: res.name }));
                    setPreview(null);
                    openTemplate(res.id);
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );

    return (
        <div className="igr:space-y-4">
            <div className="igr:flex igr:flex-col igr:gap-3 igr:lg:flex-row igr:lg:items-center igr:lg:justify-between">
                <ChipGroup label={t('templates.gallery.goalsLabel')} scroll className="igr:min-w-0">
                    {(['all', ...goals] as const).map((g) => (
                        <Chip key={g} pressed={goal === g} onClick={() => setGoal(g)}>
                            {t(`templates.gallery.goals.${g}`)}
                        </Chip>
                    ))}
                </ChipGroup>
                <div className="igr:flex igr:shrink-0 igr:gap-2 igr:max-lg:order-first igr:max-sm:grid igr:max-sm:grid-cols-[1.2fr_1fr]">
                    <Select aria-label={t('templates.filters.channel')} value={channel} onChange={(e) => setChannel(e.target.value as '' | GalleryChannel)} className="igr:sm:w-auto">
                        <option value="">{t('templates.filters.allChannels')}</option>
                        <option value="whatsapp">{t('templates.channels.whatsapp')}</option>
                        <option value="email">{t('templates.channels.email')}</option>
                    </Select>
                    <Select aria-label={t('templates.gallery.scope')} value={scope} onChange={(e) => setScope(e.target.value === 'all' ? 'all' : 'mine')} className="igr:sm:w-auto">
                        <option value="mine">{t('templates.gallery.scopeMine', { context: businessKind(workspace) === 'store' ? 'store' : undefined })}</option>
                        <option value="all">{t('templates.gallery.scopeAll')}</option>
                    </Select>
                </div>
            </div>
            <StaleLine query={gallery} />
            {blockedByError(gallery) ? (
                <ErrorState error={gallery.error} onRetry={() => void gallery.refetch()} />
            ) : gallery.isPending ? (
                <div className={GRID} aria-busy>
                    {Array.from({ length: 8 }, (_, i) => (
                        <Skeleton key={i} className="igr:h-72 igr:rounded-xl" />
                    ))}
                </div>
            ) : entries.length === 0 ? (
                <EmptyState
                    size="compact"
                    title={t('templates.gallery.empty')}
                    action={
                        <Button variant="outline" onClick={reset}>
                            {t('templates.filters.clear')}
                        </Button>
                    }
                />
            ) : (
                <ul className={GRID}>
                    {entries.map((entry) => (
                        <GalleryCard
                            key={entry.key}
                            entry={entry}
                            canEdit={canEdit}
                            busy={install.isPending && install.variables.key === entry.key}
                            onPreview={() => setPreview(entry)}
                            onInstall={() => run(entry)}
                            onOpen={() => entry.installed && openTemplate(entry.installed.id)}
                        />
                    ))}
                </ul>
            )}
            <GalleryPreviewDialog
                entry={preview}
                onClose={() => setPreview(null)}
                footer={(entry) =>
                    !entry.installed && canEdit ? (
                        <>
                            <Button variant="outline" onClick={() => setPreview(null)}>
                                {t('common.close')}
                            </Button>
                            <Button loading={install.isPending} onClick={() => run(entry)}>
                                {entry.channel === 'whatsapp' ? t('templates.gallery.installWa') : t('templates.gallery.install')}
                            </Button>
                        </>
                    ) : null
                }
            />
        </div>
    );
}

function GalleryCard({ entry, canEdit, busy, onPreview, onInstall, onOpen }: { entry: GalleryEntry; canEdit: boolean; busy: boolean; onPreview: () => void; onInstall: () => void; onOpen: () => void }) {
    const { t } = useTranslation();
    const Icon = CHANNEL_ICON[entry.channel];
    const waiting = entry.channel === 'whatsapp' && entry.installed !== null && !entry.installed.linked;
    return (
        <li className={ITEM_CARD}>
            {/* Lo mismo que «Ver», más grande para el mouse y el dedo: el teclado y el lector usan el botón. */}
            <button type="button" tabIndex={-1} aria-hidden onClick={onPreview} className="igr:block igr:w-full igr:cursor-pointer igr:overflow-hidden igr:border-b igr:text-left">
                <GalleryThumb entry={entry} height={148} />
            </button>
            <div className="igr:flex igr:flex-1 igr:flex-col igr:px-4 igr:py-3">
                <h3 className="igr:font-medium igr:text-pretty">{entry.name}</h3>
                <p className="igr:mt-0.5 igr:line-clamp-2 igr:text-support igr:text-muted-foreground" title={entry.description}>
                    {entry.description}
                </p>
                <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-start igr:gap-x-3 igr:text-support igr:text-muted-foreground">
                    <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                        <Icon className="igr:size-3.5" aria-hidden />
                        {t(`templates.channels.${entry.channel}`)}
                        {entry.category !== 'marketing' ? ` · ${t(`templates.categories.${entry.category}`)}` : ''}
                    </span>
                    {entry.installed ? <StateText state={waiting ? 'submit' : 'approved'} label={t(waiting ? 'templates.gallery.installedDraft' : 'templates.gallery.inUse')} /> : null}
                </div>
                <div className="igr:mt-auto igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:pt-3">
                    {entry.installed ? (
                        <Button size="sm" variant="outline" onClick={onOpen}>
                            {t('templates.actions.open')}
                        </Button>
                    ) : canEdit ? (
                        <Button size="sm" variant="soft" loading={busy} onClick={onInstall}>
                            {entry.channel === 'whatsapp' ? t('templates.gallery.installWa') : t('templates.gallery.install')}
                        </Button>
                    ) : null}
                    <Button size="sm" variant="ghost" onClick={onPreview} aria-label={t('templates.gallery.previewNamed', { name: entry.name })}>
                        {t('templates.gallery.preview')}
                    </Button>
                </div>
            </div>
        </li>
    );
}

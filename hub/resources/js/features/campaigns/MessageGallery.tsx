import { Eye, Loader2, Plus, Search } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useGallery } from '@/features/gallery/api';
import { GalleryPreviewDialog } from '@/features/gallery/GalleryPreviewDialog';
import { GalleryThumb } from '@/features/gallery/GalleryThumb';
import type { GalleryEntry } from '@/features/gallery/types';
import { type TemplateSummary, useTemplates, useVariableExamples } from '@/features/templates/api';
import { TemplatePreview } from '@/features/templates/editor/TemplatePreview';
import { TemplateThumb } from '@/features/templates/Thumbs';
import { WaStatusText } from '@/features/templates/WaStatus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { automationOnlyCount, designChoices, LIBRARY_PAGE, libraryChoices } from './message';
import type { CampaignChannel, MessageStart } from './types';

/* La galería de «¿Con qué empiezas?»: en blanco, una de «Tus plantillas» o un «Diseño listo» (0.62.0). */

type Tab = 'mine' | 'designs';

/** «Tus plantillas» y «Diseños listos» con «En blanco» siempre primero. */
export function MessageGallery({ channel, canManage, busy, onPick }: { channel: CampaignChannel; canManage: boolean; busy: string | null; onPick: (from: MessageStart, key: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const examples = useVariableExamples(workspace.id);
    const library = useTemplates(workspace.id, { channel });
    const gallery = useGallery(workspace.id, channel === 'sms' ? {} : { channel }, channel !== 'sms');
    const [tab, setTab] = useState<Tab | null>(null);
    const [q, setQ] = useState('');
    const [limit, setLimit] = useState(LIBRARY_PAGE);
    const [previewTpl, setPreviewTpl] = useState<TemplateSummary | null>(null);
    const [previewDesign, setPreviewDesign] = useState<GalleryEntry | null>(null);
    const textOnly = library.data?.meta?.whatsapp_text_only ?? false;
    const connected = library.data?.meta?.whatsapp_connected ?? false;
    const mine = libraryChoices(library.data?.data ?? [], { channel, textOnly, q });
    const designs = designChoices(gallery.data?.data ?? [], channel, q);
    const allMine = libraryChoices(library.data?.data ?? [], { channel, textOnly });
    const allDesigns = designChoices(gallery.data?.data ?? [], channel);
    const automationOnly = automationOnlyCount(library.data?.data ?? [], channel);
    const withDesigns = channel !== 'sms';
    const loading = library.isPending || (withDesigns && gallery.isPending);
    // Sin plantillas propias, se abre en «Diseños listos».
    const shown: Tab = !withDesigns ? 'mine' : (tab ?? (allMine.length > 0 || allDesigns.length === 0 ? 'mine' : 'designs'));
    const list = shown === 'mine' ? mine : designs;
    const visible = list.slice(0, limit);
    const disabled = !canManage || busy !== null;
    const blank = channel === 'whatsapp' ? { title: t('campaigns.gallery.blankWa'), help: t('campaigns.gallery.blankWaHelp') } : { title: t('campaigns.gallery.blank'), help: t('campaigns.gallery.blankHelp') };

    const changeTab = (next: Tab) => {
        setTab(next);
        setLimit(LIBRARY_PAGE);
    };

    return (
        <div className="igr:space-y-4">
            <div className="igr:flex igr:flex-col igr:gap-3 igr:sm:flex-row igr:sm:items-center igr:sm:justify-between">
                {withDesigns ? (
                    <SegmentedControl<Tab>
                        label={t('campaigns.gallery.tabsLabel')}
                        value={shown}
                        onChange={changeTab}
                        options={[
                            { value: 'mine', label: t('campaigns.gallery.tabMine', { n: formatNumber(allMine.length, workspace.locale) }) },
                            { value: 'designs', label: t('campaigns.gallery.tabDesigns', { n: formatNumber(allDesigns.length, workspace.locale) }) },
                        ]}
                    />
                ) : (
                    <h3 className="igr:text-support igr:font-semibold">{t('campaigns.gallery.mineTitle')}</h3>
                )}
                <div className="igr:relative igr:w-full igr:sm:w-72">
                    <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                    <Input
                        type="search"
                        value={q}
                        onChange={(e) => {
                            setQ(e.target.value);
                            setLimit(LIBRARY_PAGE);
                        }}
                        placeholder={t('campaigns.gallery.search')}
                        aria-label={t('campaigns.gallery.search')}
                        className="igr:pl-8"
                    />
                </div>
            </div>

            <ul className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:lg:grid-cols-3 igr:2xl:grid-cols-4" aria-busy={loading || undefined}>
                <li>
                    <button
                        type="button"
                        onClick={() => onPick({ from: 'blank' }, 'blank')}
                        disabled={disabled}
                        className="igr:group igr:flex igr:h-full igr:min-h-56 igr:w-full igr:flex-col igr:items-center igr:justify-center igr:gap-2.5 igr:rounded-xl igr:border igr:border-dashed igr:border-input-strong igr:bg-card igr:p-6 igr:text-center igr:transition-colors igr:hover:border-primary igr:hover:bg-brand-soft/40 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:disabled:cursor-not-allowed"
                    >
                        <span className="igr:flex igr:size-11 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-primary igr:transition-transform igr:group-hover:scale-105" aria-hidden>
                            {busy === 'blank' ? <Loader2 className="igr:size-5 igr:animate-spin" /> : <Plus className="igr:size-5" />}
                        </span>
                        <span className="igr:font-semibold igr:text-foreground">{blank.title}</span>
                        <span className="igr:max-w-[26ch] igr:text-support igr:text-muted-foreground">{blank.help}</span>
                    </button>
                </li>
                {loading
                    ? Array.from({ length: 3 }, (_, i) => (
                          <li key={i}>
                              <Skeleton className="igr:h-64 igr:rounded-xl" />
                          </li>
                      ))
                    : null}
                {!loading && shown === 'mine'
                    ? (visible as TemplateSummary[]).map((tpl) => (
                          <li key={tpl.id}>
                              <PickCard
                                  thumb={<TemplateThumb tpl={tpl} examples={examples} height={tpl.channel === 'email' ? 168 : 136} />}
                                  name={tpl.name}
                                  meta={
                                      tpl.channel === 'whatsapp' ? (
                                          <WaStatusText template={tpl} connected={connected} textOnly={textOnly} />
                                      ) : (
                                          <span className="igr:text-caption igr:text-muted-foreground">{t('campaigns.gallery.updated', { when: formatRelative(tpl.updated_at, workspace.locale) })}</span>
                                      )
                                  }
                                  loading={busy === tpl.id}
                                  disabled={disabled}
                                  onPreview={() => setPreviewTpl(tpl)}
                                  onUse={() => onPick({ from: 'template', template_id: tpl.id }, tpl.id)}
                              />
                          </li>
                      ))
                    : null}
                {!loading && shown === 'designs'
                    ? (visible as GalleryEntry[]).map((entry) => (
                          <li key={entry.key}>
                              <PickCard
                                  thumb={<GalleryThumb entry={entry} height={entry.channel === 'email' ? 168 : 136} />}
                                  name={entry.name}
                                  meta={<span className="igr:line-clamp-2 igr:text-caption igr:text-muted-foreground">{entry.description}</span>}
                                  loading={busy === entry.key}
                                  disabled={disabled}
                                  onPreview={() => setPreviewDesign(entry)}
                                  onUse={() => onPick({ from: 'design', key: entry.key }, entry.key)}
                              />
                          </li>
                      ))
                    : null}
                {!loading && list.length === 0 ? (
                    <li className="igr:flex igr:min-h-56 igr:flex-col igr:items-center igr:justify-center igr:gap-3 igr:rounded-xl igr:bg-muted/60 igr:p-6 igr:text-center igr:sm:col-span-1 igr:lg:col-span-2">
                        <p className="igr:max-w-sm igr:text-support igr:text-muted-foreground">
                            {q.trim() !== ''
                                ? t('campaigns.gallery.noMatches', { q: q.trim() })
                                : shown === 'mine'
                                  ? t('campaigns.gallery.noMine', { channel: t(`campaigns.channel.${channel}`) })
                                  : t('campaigns.gallery.noDesigns')}
                        </p>
                        {q.trim() === '' && shown === 'mine' && withDesigns && allDesigns.length > 0 ? (
                            <Button type="button" size="sm" variant="outline" onClick={() => changeTab('designs')}>
                                {t('campaigns.gallery.seeDesigns')}
                            </Button>
                        ) : null}
                    </li>
                ) : null}
            </ul>
            {blockedByError(library) ? <FieldError message={errorMessage(library.error, t)} /> : null}
            {!loading && shown === 'mine' && automationOnly > 0 ? (
                <p className="igr:text-support igr:text-muted-foreground">{t('campaigns.gallery.automationOnly', { count: automationOnly, n: formatNumber(automationOnly, workspace.locale) })}</p>
            ) : null}

            {!loading && list.length > visible.length ? (
                <div className="igr:flex igr:justify-center">
                    <Button type="button" variant="outline" onClick={() => setLimit((n) => n + LIBRARY_PAGE)}>
                        {t('campaigns.gallery.showMore', { n: formatNumber(list.length - visible.length, workspace.locale) })}
                    </Button>
                </div>
            ) : null}

            <LibraryPreviewDialog
                template={previewTpl}
                canUse={!disabled}
                onClose={() => setPreviewTpl(null)}
                onUse={(tpl) => {
                    setPreviewTpl(null);
                    onPick({ from: 'template', template_id: tpl.id }, tpl.id);
                }}
            />
            <GalleryPreviewDialog
                entry={previewDesign}
                onClose={() => setPreviewDesign(null)}
                footer={(entry) => (
                    <>
                        <Button type="button" variant="ghost" onClick={() => setPreviewDesign(null)}>
                            {t('common.close')}
                        </Button>
                        {!disabled ? (
                            <Button
                                type="button"
                                onClick={() => {
                                    setPreviewDesign(null);
                                    onPick({ from: 'design', key: entry.key }, entry.key);
                                }}
                            >
                                {t('campaigns.gallery.useDesign')}
                            </Button>
                        ) : null}
                    </>
                )}
            />
        </div>
    );
}

/** Una tarjeta de la galería: la miniatura (se abre en grande), el nombre, una línea de estado, «Usar» y «Ver». */
function PickCard({
    thumb,
    name,
    meta,
    loading,
    disabled,
    onPreview,
    onUse,
}: {
    thumb: React.ReactNode;
    name: string;
    meta: React.ReactNode;
    loading: boolean;
    disabled: boolean;
    onPreview: () => void;
    onUse: () => void;
}) {
    const { t } = useTranslation();
    return (
        <Card className="igr:flex igr:h-full igr:flex-col igr:overflow-hidden">
            <button
                type="button"
                onClick={onPreview}
                aria-label={t('campaigns.gallery.previewNamed', { name })}
                className="igr:group igr:relative igr:block igr:w-full igr:overflow-hidden igr:border-b igr:text-left igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:focus-visible:ring-inset"
            >
                {thumb}
                <span className="igr:absolute igr:inset-0 igr:grid igr:place-items-center igr:bg-black/0 igr:opacity-0 igr:transition igr:group-hover:bg-black/25 igr:group-hover:opacity-100 igr:group-focus-visible:opacity-100" aria-hidden>
                    <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:rounded-full igr:bg-popover igr:px-3 igr:py-1.5 igr:text-support igr:font-medium igr:text-popover-foreground igr:shadow-md">
                        <Eye className="igr:size-4" />
                        {t('campaigns.gallery.preview')}
                    </span>
                </span>
            </button>
            <div className="igr:flex igr:flex-1 igr:flex-col igr:gap-1 igr:p-3">
                <h4 className="igr:truncate igr:font-medium igr:text-foreground" title={name}>
                    {name}
                </h4>
                <div className="igr:min-h-5">{meta}</div>
                <div className="igr:mt-auto igr:flex igr:items-center igr:gap-2 igr:pt-2">
                    <Button type="button" size="sm" variant="soft" onClick={onUse} loading={loading} disabled={disabled} aria-label={t('campaigns.gallery.useNamed', { name })}>
                        {t('campaigns.gallery.use')}
                    </Button>
                    <Button type="button" size="sm" variant="ghost" onClick={onPreview}>
                        <Eye />
                        {t('campaigns.gallery.preview')}
                    </Button>
                </div>
            </div>
        </Card>
    );
}

/** Una de «Tus plantillas» en grande, como le llega a la persona, con «Usar esta plantilla». */
function LibraryPreviewDialog({ template, canUse, onClose, onUse }: { template: TemplateSummary | null; canUse: boolean; onClose: () => void; onUse: (tpl: TemplateSummary) => void }) {
    const { t } = useTranslation();
    return (
        <Dialog open={template !== null} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className={template?.channel === 'email' ? 'igr:max-w-3xl' : 'igr:max-w-lg'}>
                <DialogHeader>
                    <DialogTitle>{template?.name}</DialogTitle>
                    <DialogDescription>{t('campaigns.gallery.previewHelp')}</DialogDescription>
                </DialogHeader>
                {template ? <TemplatePreview templateId={template.id} channel={template.channel} /> : null}
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.close')}
                    </Button>
                    {template && canUse ? (
                        <Button type="button" onClick={() => onUse(template)}>
                            {t('campaigns.gallery.useTemplate')}
                        </Button>
                    ) : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

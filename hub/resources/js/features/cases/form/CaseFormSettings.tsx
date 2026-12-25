import { ExternalLink, Landmark, QrCode } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { SaveBar } from '@/components/SaveBar';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardHeading } from '@/components/ui/card';
import { CopyButton, CopyField } from '@/components/ui/copy-field';
import { Field } from '@/components/ui/field';
import { InlineFold } from '@/components/ui/fold';
import { Input, Textarea } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { TOUCH_LINE } from '@/components/ui/touch';
import { errorMessage } from '@/features/contacts/errors';
import { sellsOnline } from '@/features/inbox/lib';
import { pluginUrl } from '@/features/sites/SiteHealth';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useCaseForm, useCaseFormActions } from './api';
import { CaseFormPreview } from './CaseFormPreview';
import { CaseNewsCard } from './CaseNewsCard';
import type { CaseFormInfo, CaseFormValues } from './types';

/**
 * La página pública donde un cliente deja su petición, queja o reclamo (0.91.0, docs/diseno/casos-pqr-ayuda.md §5): prenderla, su enlace, qué
 * dice, dónde más sale y cómo se entera el cliente de lo que pasa, con la vista previa de lo que está sin guardar. Los tipos, los plazos y quién
 * los atiende son los ajustes de los casos: `kindsAction` lleva allá.
 */
export function CaseFormSettings({ kindsAction }: { kindsAction?: ReactNode }) {
    const { workspace } = useWorkspace();
    const info = useCaseForm(workspace.id);
    if (info.isPending) {
        return (
            <div className="igr:grid igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_23rem]">
                <div className="igr:space-y-4">
                    <Skeleton className="igr:h-52 igr:rounded-xl" />
                    <Skeleton className="igr:h-64 igr:rounded-xl" />
                </div>
                <Skeleton className="igr:h-[600px] igr:rounded-xl igr:max-xl:hidden" />
            </div>
        );
    }
    if (blockedByError(info)) {
        return <ErrorState error={info.error} onRetry={() => void info.refetch()} />;
    }
    return (
        <>
            <StaleLine query={info} />
            <Editor info={info.data} kindsAction={kindsAction} />
        </>
    );
}

/** Vacío es lo de siempre: así «borrar el título» no cuenta como otro título. */
const clean = (v: CaseFormValues): CaseFormValues => ({ ...v, title: (v.title ?? '').trim() || null, intro: (v.intro ?? '').trim() || null });

function Editor({ info, kindsAction }: { info: CaseFormInfo; kindsAction?: ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { save } = useCaseFormActions(workspace.id);
    const [draft, setDraft] = useState<CaseFormValues | null>(null);
    const saved = info.settings;
    const form = draft ?? saved;
    const values = clean(form);
    const dirty = JSON.stringify(values) !== JSON.stringify(saved);
    const set = <K extends keyof CaseFormValues>(key: K, value: CaseFormValues[K]) => setDraft({ ...form, [key]: value });

    const store = () =>
        save.mutate(values, {
            onSuccess: (res) => {
                setDraft(null);
                toast.success(t(res.settings.on && !saved.on ? 'casesForm.savedOn' : 'casesForm.saved'));
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    useUnsaved(dirty, store);

    return (
        <div>
            <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_23rem]">
                <div className="igr:min-w-0 igr:space-y-4">
                    <Group title={t('casesForm.page.title')}>
                        <Switch checked={form.on} onCheckedChange={(on) => set('on', on)} label={t('casesForm.page.on')} description={t('casesForm.page.onHelp')} />
                        <PageLink info={info} />
                    </Group>

                    <Group title={t('casesForm.texts.title')}>
                        <Field label={t('casesForm.texts.name')} optional hint={t('casesForm.texts.nameHint', { name: info.default_title })}>
                            {(field) => <Input {...field} value={form.title ?? ''} maxLength={info.limits.title} placeholder={info.default_title} onChange={(e) => set('title', e.target.value)} />}
                        </Field>
                        <Field label={t('casesForm.texts.intro')} optional>
                            {(field) => (
                                <Textarea {...field} rows={3} value={form.intro ?? ''} maxLength={info.limits.intro} placeholder={t('casesForm.texts.introPlaceholder')} onChange={(e) => set('intro', e.target.value)} />
                            )}
                        </Field>
                        <div className="igr:space-y-1.5">
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                                <h3 className="igr:text-support igr:font-medium">{t('casesForm.texts.kinds')}</h3>
                                {kindsAction}
                            </div>
                            {info.kinds.length > 0 ? (
                                <>
                                    <ul className="igr:flex igr:flex-wrap igr:gap-1.5">
                                        {info.kinds.map((k) => (
                                            <li key={k.value}>
                                                <Badge variant="secondary">{k.label}</Badge>
                                            </li>
                                        ))}
                                    </ul>
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('casesForm.texts.kindsHelp')}</p>
                                </>
                            ) : (
                                <Callout tone="warning">{t('casesForm.texts.noKinds')}</Callout>
                            )}
                        </div>
                    </Group>

                    <CaseNewsCard news={info.news} />

                    <Group title={t('casesForm.places.title')}>
                        <div>
                            <Switch checked={form.chat} onCheckedChange={(on) => set('chat', on)} label={t('casesForm.places.chat')} description={t('casesForm.places.chatHelp')} />
                            <ChatNote chat={info.chat} asked={form.chat} />
                        </div>
                        <Switch checked={form.index} onCheckedChange={(on) => set('index', on)} label={t('casesForm.places.google')} description={t('casesForm.places.googleHelp')} />
                        <InWeb site={info.site} url={info.url} on={saved.on} />
                    </Group>
                </div>
                <CaseFormPreview values={values} address={info.url} />
            </div>
            {/* Al ancho del formulario: la vista previa de al lado queda libre. */}
            <SaveBar dirty={dirty} className="igr:xl:mr-97" saving={save.isPending} onSave={store} onDiscard={() => setDraft(null)} />
        </div>
    );
}

function Group({ title, children }: { title: string; children: ReactNode }) {
    return (
        <Card>
            <CardHeading title={title} className="igr:pb-0 igr:sm:pb-0" />
            <div className="igr:space-y-4 igr:p-4 igr:pt-3 igr:sm:p-5 igr:sm:pt-3">{children}</div>
        </Card>
    );
}

/** El enlace para copiar y abrir, su QR, dónde ponerlo y, en Colombia, el otro enlace que va en el sitio de la tienda. */
function PageLink({ info }: { info: CaseFormInfo }) {
    const { t } = useTranslation();
    return (
        <>
            <div className="igr:space-y-1.5">
                <div className="igr:flex igr:items-center igr:gap-1.5">
                    <Input readOnly value={info.url} aria-label={t('casesForm.page.link')} onFocus={(e) => e.target.select()} className="igr:min-w-0 igr:flex-1 igr:font-mono igr:text-caption" />
                    <CopyButton value={info.url} size="icon" label={t('casesForm.page.copy')} className="igr:shrink-0" />
                    {info.settings.on ? (
                        <Button variant="outline" size="icon" className="igr:shrink-0" asChild>
                            <a href={info.url} target="_blank" rel="noreferrer" aria-label={t('casesForm.page.open')} title={t('casesForm.page.open')}>
                                <ExternalLink />
                            </a>
                        </Button>
                    ) : null}
                </div>
                <p className="igr:text-caption igr:text-muted-foreground">{t(info.settings.on ? 'casesForm.page.lost' : 'casesForm.page.off')}</p>
            </div>
            <InlineFold
                label={
                    <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-muted-foreground igr:hover:text-foreground">
                        <QrCode className="igr:size-3.5" aria-hidden />
                        {t('casesForm.page.share')}
                    </span>
                }
            >
                <div className="igr:mt-3 igr:flex igr:flex-wrap igr:items-center igr:gap-4">
                    <img src={info.qr} alt={t('casesForm.page.qr')} className="igr:size-24 igr:rounded-md igr:border igr:bg-white igr:p-1" />
                    <div className="igr:min-w-0 igr:flex-1 igr:basis-56 igr:space-y-1">
                        <p className="igr:font-medium">{t('casesForm.page.where')}</p>
                        <p className="igr:text-muted-foreground">{t('casesForm.page.whereHelp')}</p>
                        <Button variant="link" size="sm" className="igr:px-0" asChild>
                            <a href={info.qr} download="casos-qr.svg">
                                {t('casesForm.page.downloadQr')}
                            </a>
                        </Button>
                    </div>
                </div>
            </InlineFold>
            {info.authority !== null ? (
                <Callout
                    tone="neutral"
                    icon={Landmark}
                    action={
                        <CopyButton value={info.authority.url} size="sm">
                            {t('casesForm.page.copyAuthority')}
                        </CopyButton>
                    }
                >
                    {t('casesForm.page.authority', { name: info.authority.name })}
                </Callout>
            ) : null}
        </>
    );
}

/** Ponerlo en la web (plugin 0.1.32): el bloque, el widget de Elementor o el código, y el botón de los pedidos. En una web sin plugin (0.95.0), un enlace en su menú. */
function InWeb({ site, url, on }: { site: CaseFormInfo['site']; url: string; on: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (site === null) {
        return null;
    }
    if (site.plugin_site === false) {
        return (
            <div className="igr:space-y-2.5 igr:border-t igr:pt-4 igr:text-support igr:text-muted-foreground">
                <h3 className="igr:font-medium igr:text-foreground">{t('casesForm.places.web')}</h3>
                <p>{t('casesForm.places.webLinkHelp')}</p>
                <CopyField label={t('casesForm.places.webLink')} value={url} hint={on ? undefined : t('casesForm.places.webLinkWait')} />
            </div>
        );
    }
    return (
        <div className="igr:space-y-2.5 igr:border-t igr:pt-4 igr:text-support igr:text-muted-foreground">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <h3 className="igr:font-medium igr:text-foreground">{t('casesForm.places.web')}</h3>
                <Button variant="outline" size="sm" asChild>
                    <a href={`${pluginUrl(site)}&tab=onsite`} target="_blank" rel="noopener noreferrer">
                        {t('casesForm.places.webPlugin')}
                        <ExternalLink aria-hidden />
                    </a>
                </Button>
            </div>
            {site.ready ? (
                <>
                    <p>{t('casesForm.places.webBlock')}</p>
                    <CopyField mono label={t('casesForm.places.webCode')} value="[igr_pqr]" hint={t(on ? 'casesForm.places.webCache' : 'casesForm.places.webWait')} />
                    {sellsOnline(workspace) ? <p>{t('casesForm.places.webOrders')}</p> : null}
                </>
            ) : (
                <p>
                    {t('casesForm.places.webUpdate', { version: site.needs })} {site.plugin ? t('casesForm.places.webNow', { current: site.plugin }) : null}
                </p>
            )}
        </div>
    );
}

/** Lo que falta para que el enlace salga en el chat: prenderlo o actualizar el plugin. */
function ChatNote({ chat, asked }: { chat: CaseFormInfo['chat']; asked: boolean }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    if (!asked || (chat.live && chat.old_sites.length === 0)) {
        return null;
    }
    return (
        <p className="igr:mt-1.5 igr:pl-14 igr:text-support igr:text-warning">
            {chat.live ? (
                t('casesForm.places.chatOld', { version: chat.plugin, sites: new Intl.ListFormat(i18n.language, { type: 'conjunction' }).format(chat.old_sites) })
            ) : (
                <>
                    {t('casesForm.places.chatOff')}{' '}
                    <Link to={`/w/${workspace.id}/en-el-sitio`} className={cn('igr:font-medium igr:underline igr:underline-offset-2', TOUCH_LINE)}>
                        {t('casesForm.places.chatSetup')}
                    </Link>
                </>
            )}
        </p>
    );
}

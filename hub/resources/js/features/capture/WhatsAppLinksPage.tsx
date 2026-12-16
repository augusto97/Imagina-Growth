import { Archive, ArrowRight, CreditCard, MessageCircle, MoreHorizontal, Newspaper, Pencil, Plus, QrCode, ScanLine, Store, Target, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyButton } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { PageHeader } from '@/components/ui/page-header';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useCaptureOptions, useWhatsAppLinkMutations, useWhatsAppLinks } from './api';
import { waMessage } from './model';
import { posterFrom, sampleQrSvg } from './poster';
import { PosterPreview } from './QrPoster';
import { QrShare } from './QrShare';
import { Warnings } from './shared';
import type { WhatsAppLink, WhatsAppLinkInput } from './types';

/**
 * Chats de WhatsApp con QR (modulos.md M12 «Chats de WhatsApp con atribución»): un QR para el mostrador o un enlace con
 * el mensaje de alta y su código. Cada escaneo cuenta, el chat llega a la bandeja con su origen, se crea el lead y se le
 * pregunta a la persona si quiere recibir promociones.
 */
export function WhatsAppLinksPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const links = useWhatsAppLinks(workspace.id, 'qr');
    const options = useCaptureOptions(workspace.id);
    const [editing, setEditing] = useState<{ link: WhatsAppLink | null; idea?: QrIdea } | null>(null);
    const [sharing, setSharing] = useState<WhatsAppLink | null>(null);
    const rows = links.data?.data ?? [];
    const noNumber = options.data !== undefined && options.data.whatsapp_number === null && options.data.whatsapp_accounts.length === 0;

    return (
        <>
            <PageHeader
                title={t('capture.wa.title')}
                description={t('capture.wa.description')}
                actions={
                    canManage && rows.length > 0 ? (
                        <Button onClick={() => setEditing({ link: null })}>
                            <Plus aria-hidden />
                            {t('capture.wa.new')}
                        </Button>
                    ) : null
                }
            />
            {noNumber ? (
                <Callout
                    tone="warning"
                    className="igr:mb-6"
                    title={t('capture.wa.noNumberTitle')}
                    action={
                        <Button asChild size="sm" variant="outline">
                            <Link to={`/w/${workspace.id}/conexiones`}>
                                {t('capture.wa.connect')}
                                <ArrowRight aria-hidden />
                            </Link>
                        </Button>
                    }
                >
                    {t('capture.wa.noNumberBody')}
                </Callout>
            ) : null}
            {links.isError ? (
                <ErrorState error={links.error} onRetry={() => void links.refetch()} />
            ) : links.isPending ? (
                <>
                    <StatGrid className="igr:mb-6 igr:lg:grid-cols-3">
                        {[0, 1, 2].map((i) => (
                            <StatCardSkeleton key={i} />
                        ))}
                    </StatGrid>
                    <div className="igr:grid igr:gap-4 igr:md:grid-cols-2">
                        {[0, 1].map((i) => (
                            <Skeleton key={i} className="igr:h-56 igr:rounded-xl" />
                        ))}
                    </div>
                </>
            ) : rows.length === 0 ? (
                <QrEmpty canManage={canManage} onCreate={(idea) => setEditing({ link: null, idea })} />
            ) : (
                <>
                    <Totals links={rows} />
                    <div className="igr:grid igr:gap-4 igr:md:grid-cols-2">
                        {rows.map((link) => (
                            <LinkCard key={link.id} link={link} canManage={canManage} onEdit={() => setEditing({ link })} onShare={() => setSharing(link)} />
                        ))}
                    </div>
                </>
            )}
            {editing !== null ? <LinkSheet link={editing.link} idea={editing.idea} onClose={() => setEditing(null)} onCreated={(link) => setSharing(link)} /> : null}
            {sharing !== null ? (
                <Dialog open onOpenChange={(open) => !open && setSharing(null)}>
                    <DialogContent className="igr:max-w-2xl">
                        <DialogHeader>
                            <DialogTitle>{t('capture.wa.shareTitle', { name: sharing.name })}</DialogTitle>
                            <DialogDescription>{t('capture.wa.shareBody')}</DialogDescription>
                        </DialogHeader>
                        <QrShare
                            url={sharing.url}
                            qr={sharing.qr}
                            name={sharing.name}
                            linkLabel={t('capture.wa.link')}
                            posterTitle={t('capture.wa.posterTitle')}
                            posterHint={t('capture.wa.posterHint')}
                        />
                    </DialogContent>
                </Dialog>
            ) : null}
        </>
    );
}

function Totals({ links }: { links: WhatsAppLink[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const sum = links.reduce((acc, l) => ({ scans: acc.scans + (l.stats?.scans ?? 0), chats: acc.chats + (l.stats?.chats ?? 0), leads: acc.leads + (l.stats?.leads ?? 0) }), {
        scans: 0,
        chats: 0,
        leads: 0,
    });
    const n = (v: number) => formatNumber(v, workspace.locale);
    if (sum.scans + sum.chats + sum.leads === 0) {
        // Nadie ha escaneado todavía: una sola explicación en lugar de tres ceros (0.61.0).
        return (
            <p className="igr:mb-6 igr:flex igr:items-start igr:gap-3 igr:rounded-xl igr:bg-muted/60 igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground">
                <ScanLine className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden />
                {t('capture.wa.totals.none')}
            </p>
        );
    }
    return (
        <StatGrid className="igr:mb-6 igr:lg:grid-cols-3">
            <StatCard
                label={t('capture.wa.totals.scans')}
                value={n(sum.scans)}
                hint={t('capture.wa.totals.window')}
                help={t('capture.wa.totals.scansHelp')}
                icon={ScanLine}
                tone="sky"
            />
            <StatCard
                label={t('capture.wa.totals.chats')}
                value={n(sum.chats)}
                hint={t('capture.wa.totals.window')}
                help={t('capture.wa.totals.chatsHelp')}
                icon={MessageCircle}
                tone="emerald"
            />
            <StatCard label={t('capture.wa.totals.leads')} value={n(sum.leads)} hint={t('capture.wa.totals.window')} icon={Target} tone="rose" />
        </StatGrid>
    );
}

function LinkCard({ link, canManage, onEdit, onShare }: { link: WhatsAppLink; canManage: boolean; onEdit: () => void; onShare: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { archive } = useWhatsAppLinkMutations(workspace.id);
    const [confirm, setConfirm] = useState(false);
    const n = (v: number | undefined) => formatNumber(v ?? 0, workspace.locale);
    return (
        <Card className="igr:flex igr:min-w-0 igr:flex-col">
            <div className="igr:flex igr:items-start igr:gap-3 igr:p-5 igr:pb-3">
                <button
                    type="button"
                    onClick={onShare}
                    className="igr:shrink-0 igr:rounded-lg igr:border igr:bg-white igr:p-1.5 igr:shadow-xs igr:transition-shadow igr:hover:shadow-md igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                    aria-label={t('capture.wa.showQrNamed', { name: link.name })}
                >
                    <img src={link.qr.svg} alt="" width={64} height={64} className="igr:size-16" loading="lazy" />
                </button>
                <div className="igr:min-w-0 igr:flex-1">
                    <h2 className="igr:truncate igr:text-[15px] igr:font-semibold igr:tracking-tight">{link.name}</h2>
                    <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">
                        {link.number ? t('capture.wa.opens', { number: link.number }) : t('capture.wa.noNumberShort')}
                    </p>
                </div>
                <Badge variant="outline" className="igr:font-mono" title={t('capture.wa.codeHelp')}>
                    {link.code}
                </Badge>
                {canManage ? (
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button variant="ghost" size="icon" className="igr:-mt-1 igr:-mr-2" aria-label={t('capture.wa.more', { name: link.name })}>
                                <MoreHorizontal aria-hidden />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuItem onSelect={onEdit}>
                                <Pencil aria-hidden />
                                {t('capture.wa.edit')}
                            </DropdownMenuItem>
                            <DropdownMenuItem className="igr:text-destructive" onSelect={() => setConfirm(true)}>
                                <Archive aria-hidden />
                                {t('capture.wa.archive')}
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                ) : null}
            </div>
            <div className="igr:px-5">
                <ChatBubble text={waMessage(link.message, link.code)} />
            </div>
            <dl className="igr:mt-4 igr:grid igr:grid-cols-3 igr:gap-2 igr:px-5 igr:pb-4">
                {(
                    [
                        ['scans', link.stats?.scans],
                        ['chats', link.stats?.chats],
                        ['leads', link.stats?.leads],
                    ] as const
                ).map(([key, value]) => (
                    <div key={key} className="igr:min-w-0 igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2">
                        <dt className="igr:truncate igr:text-caption igr:text-muted-foreground">{t(`capture.wa.card.${key}`)}</dt>
                        <dd className="igr:text-[15px] igr:font-semibold igr:tabular-nums">{n(value)}</dd>
                    </div>
                ))}
            </dl>
            {link.warnings.length > 0 ? <Warnings warnings={link.warnings} title={t('capture.wa.warningsTitle')} className="igr:mx-5 igr:mb-4" /> : null}
            <div className="igr:mt-auto igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:border-t igr:px-5 igr:py-3">
                <Button size="sm" onClick={onShare}>
                    <QrCode aria-hidden />
                    {t('capture.wa.showQr')}
                </Button>
                <CopyButton value={link.url} size="sm" variant="ghost">
                    {t('capture.wa.copyLink')}
                </CopyButton>
            </div>
            <ConfirmDialog
                open={confirm}
                onOpenChange={setConfirm}
                title={t('capture.wa.archiveTitle', { name: link.name })}
                description={t('capture.wa.archiveBody')}
                confirmLabel={t('capture.wa.archive')}
                tone="danger"
                loading={archive.isPending}
                onConfirm={() =>
                    archive.mutate(link.id, {
                        onSuccess: () => {
                            setConfirm(false);
                            toast.info(t('capture.wa.archived'));
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </Card>
    );
}

/** El mensaje como lo verá la persona en su WhatsApp al escanear (con el código de atribución al final). */
export function ChatBubble({ text }: { text: string }) {
    return (
        <div className="igr:rounded-lg igr:bg-muted/60 igr:p-3">
            <p className="igr:ml-auto igr:w-fit igr:max-w-[90%] igr:rounded-lg igr:rounded-tr-sm igr:bg-success/15 igr:px-3 igr:py-2 igr:text-[13px] igr:break-words igr:text-foreground">
                {text}
            </p>
        </div>
    );
}

function LinkSheet({ link, idea, onClose, onCreated }: { link: WhatsAppLink | null; idea?: QrIdea; onClose: () => void; onCreated: (link: WhatsAppLink) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const options = useCaptureOptions(workspace.id);
    const { create, update } = useWhatsAppLinkMutations(workspace.id);
    const leadsModule = workspace.modules?.includes('services') ?? true;
    const [form, setForm] = useState<WhatsAppLinkInput>(() => ({
        name: link?.name ?? (idea ? t(`capture.wa.ideas.${idea}.name`) : ''),
        message: link?.message ?? (idea ? t(`capture.wa.ideas.${idea}.message`) : t('capture.wa.form.messageDefault')),
        channel_account_id: link?.channel_account_id ?? null,
        settings: { create_lead: link?.settings.create_lead ?? true, ask_consent: link?.settings.ask_consent ?? true, service: link?.settings.service ?? null },
    }));
    const accounts = options.data?.whatsapp_accounts ?? [];
    const mutation = link ? update : create;
    const settings = form.settings ?? {};
    const submit = () => {
        const data: WhatsAppLinkInput = { ...form, name: form.name.trim(), message: form.message.trim(), settings: { ...settings, service: settings.service?.trim() || null } };
        if (link) {
            update.mutate(
                { id: link.id, data },
                {
                    onSuccess: () => {
                        toast.success(t('capture.wa.saved'));
                        onClose();
                    },
                },
            );
        } else {
            create.mutate(data, {
                onSuccess: (created) => {
                    toast.success(t('capture.wa.created'));
                    onClose();
                    onCreated(created);
                },
            });
        }
    };
    return (
        <Sheet open onOpenChange={(open) => !open && onClose()}>
            <SheetContent>
                <form
                    className="igr:flex igr:min-h-0 igr:flex-1 igr:flex-col"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    <SheetHeader>
                        <SheetTitle>{link ? t('capture.wa.form.editTitle') : t('capture.wa.form.newTitle')}</SheetTitle>
                        <SheetDescription>{t('capture.wa.form.description')}</SheetDescription>
                    </SheetHeader>
                    <SheetBody className="igr:space-y-5">
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="wa-name">{t('capture.wa.form.name')}</Label>
                            <Input
                                id="wa-name"
                                required
                                maxLength={160}
                                value={form.name}
                                placeholder={t('capture.wa.form.namePlaceholder')}
                                onChange={(e) => setForm({ ...form, name: e.target.value })}
                            />
                            <p className="igr:text-caption igr:text-muted-foreground">{t('capture.wa.form.nameHelp')}</p>
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="wa-message">{t('capture.wa.form.message')}</Label>
                            <Textarea id="wa-message" required rows={3} maxLength={300} value={form.message} onChange={(e) => setForm({ ...form, message: e.target.value })} />
                            <p className="igr:text-caption igr:text-muted-foreground">{t('capture.wa.form.messageHelp')}</p>
                        </div>
                        <div>
                            <p className="igr:mb-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('capture.wa.form.preview')}</p>
                            <ChatBubble text={waMessage(form.message, link?.code ?? t('capture.wa.form.codeSample'))} />
                        </div>
                        {accounts.length > 1 ? (
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="wa-account">{t('capture.wa.form.account')}</Label>
                                <Select id="wa-account" value={form.channel_account_id ?? ''} onChange={(e) => setForm({ ...form, channel_account_id: e.target.value || null })}>
                                    <option value="">{t('capture.wa.form.defaultAccount')}</option>
                                    {accounts.map((a) => (
                                        <option key={a.id} value={a.id}>
                                            {a.number ? `${a.name} · ${a.number}` : a.name}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                        ) : null}
                        <fieldset className="igr:space-y-3 igr:rounded-lg igr:border igr:p-4">
                            <legend className="igr:px-1 igr:text-[13px] igr:font-semibold">{t('capture.wa.form.whenArrives')}</legend>
                            {leadsModule ? (
                                <Check
                                    label={t('capture.wa.form.createLead')}
                                    help={t('capture.wa.form.createLeadHelp')}
                                    checked={settings.create_lead ?? true}
                                    onChange={(v) => setForm({ ...form, settings: { ...settings, create_lead: v } })}
                                />
                            ) : null}
                            <Check
                                label={t('capture.wa.form.askConsent')}
                                help={t('capture.wa.form.askConsentHelp')}
                                checked={settings.ask_consent ?? true}
                                onChange={(v) => setForm({ ...form, settings: { ...settings, ask_consent: v } })}
                            />
                            {leadsModule && (settings.create_lead ?? true) ? (
                                <div className="igr:space-y-1.5 igr:pl-6">
                                    <Label htmlFor="wa-service">{t('capture.wa.form.service')}</Label>
                                    <Input
                                        id="wa-service"
                                        maxLength={120}
                                        value={settings.service ?? ''}
                                        placeholder={t('capture.wa.form.servicePlaceholder')}
                                        onChange={(e) => setForm({ ...form, settings: { ...settings, service: e.target.value } })}
                                    />
                                </div>
                            ) : null}
                        </fieldset>
                        {mutation.isError ? <FieldError message={errorMessage(mutation.error, t)} /> : null}
                    </SheetBody>
                    <SheetFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={mutation.isPending} disabled={form.name.trim() === '' || form.message.trim() === ''}>
                            {link ? t('capture.wa.form.save') : t('capture.wa.form.create')}
                        </Button>
                    </SheetFooter>
                </form>
            </SheetContent>
        </Sheet>
    );
}

function Check({ label, help, checked, onChange }: { label: string; help: string; checked: boolean; onChange: (value: boolean) => void }) {
    return (
        <label className="igr:flex igr:items-start igr:gap-2.5">
            <input type="checkbox" className="igr:mt-0.5 igr:size-4 igr:accent-primary" checked={checked} onChange={(e) => onChange(e.target.checked)} />
            <span>
                <span className="igr:block igr:text-[13px] igr:font-medium">{label}</span>
                <span className="igr:block igr:text-caption igr:text-muted-foreground">{help}</span>
            </span>
        </label>
    );
}

/** Ideas de dónde poner el QR (0.61.0): cada una llena el nombre y el mensaje del QR nuevo. */
const QR_IDEAS = ['counter', 'window', 'flyer', 'card'] as const;
type QrIdea = (typeof QR_IDEAS)[number];
const IDEA_ICON: Record<QrIdea, LucideIcon> = { counter: Store, window: ScanLine, flyer: Newspaper, card: CreditCard };

/**
 * Sin QR todavía (0.61.0): a un lado qué es y dónde ponerlo, con ideas que llenan el formulario; al otro, el cartel
 * para imprimir y el mensaje que te llega, de ejemplo y marcados así.
 */
function QrEmpty({ canManage, onCreate }: { canManage: boolean; onCreate: (idea?: QrIdea) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const poster = posterFrom(
        {
            title: t('capture.wa.posterTitle'),
            hint: t('capture.wa.posterHint'),
            business: workspace.name,
            url: '',
            showUrl: false,
            paper: 'letter',
            qrSrc: sampleQrSvg(),
            color: workspace.brand_kit?.color ?? null,
        },
        t('capture.wa.posterTitle'),
    );
    return (
        <Card className="igr:grid igr:overflow-hidden igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,0.9fr)]">
            <div className="igr:flex igr:flex-col igr:gap-6 igr:p-6 igr:lg:p-8">
                <div className="igr:space-y-2">
                    <h2 className="igr:text-section igr:font-semibold">{t('capture.wa.empty.title')}</h2>
                    <p className="igr:text-body igr:text-muted-foreground">{t('capture.wa.empty.description')}</p>
                </div>
                {canManage ? (
                    <div className="igr:space-y-2.5">
                        <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('capture.wa.empty.ideas')}</p>
                        <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                            {QR_IDEAS.map((idea) => {
                                const Icon = IDEA_ICON[idea];
                                return (
                                    <button
                                        key={idea}
                                        type="button"
                                        onClick={() => onCreate(idea)}
                                        className="igr:flex igr:items-center igr:gap-3 igr:rounded-xl igr:border igr:bg-card igr:p-3 igr:text-left igr:shadow-xs igr:transition-colors igr:hover:border-primary/40 igr:hover:bg-accent/40 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                                    >
                                        <span className="igr:grid igr:size-9 igr:shrink-0 igr:place-items-center igr:rounded-lg igr:bg-success/12 igr:text-success">
                                            <Icon className="igr:size-4.5" aria-hidden />
                                        </span>
                                        <span className="igr:min-w-0">
                                            <span className="igr:block igr:text-[13px] igr:font-medium">{t(`capture.wa.ideas.${idea}.label`)}</span>
                                            <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">«{t(`capture.wa.ideas.${idea}.message`)}»</span>
                                        </span>
                                    </button>
                                );
                            })}
                        </div>
                        <Button size="lg" className="igr:mt-2" onClick={() => onCreate()}>
                            <QrCode aria-hidden />
                            {t('capture.wa.empty.action')}
                        </Button>
                    </div>
                ) : null}
                <ol className="igr:mt-auto igr:space-y-2.5 igr:border-t igr:pt-5">
                    {[1, 2, 3].map((n) => (
                        <li key={n} className="igr:flex igr:gap-3 igr:text-support">
                            <span className="igr:grid igr:size-6 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-muted igr:text-caption igr:font-semibold">{n}</span>
                            <span className="igr:text-muted-foreground">{t(`capture.wa.empty.step${n}`)}</span>
                        </li>
                    ))}
                </ol>
            </div>
            <div className="igr:relative igr:flex igr:flex-col igr:items-center igr:justify-center igr:gap-5 igr:border-t igr:bg-muted/50 igr:p-6 igr:lg:flex-row igr:lg:border-t-0 igr:lg:border-l igr:lg:p-8">
                <Badge variant="outline" className="igr:absolute igr:top-4 igr:left-4">
                    {t('capture.wa.empty.example')}
                </Badge>
                <PosterPreview poster={poster} qrAlt={t('capture.wa.empty.qrAlt')} label={t('capture.wa.empty.posterLabel')} width={210} />
                <div className="igr:w-full igr:max-w-60 igr:space-y-2">
                    <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('capture.wa.form.preview')}</p>
                    <ChatBubble text={waMessage(t('capture.wa.ideas.counter.message'), t('capture.wa.form.codeSample'))} />
                    <p className="igr:text-caption igr:text-muted-foreground">{t('capture.wa.empty.arrives')}</p>
                </div>
            </div>
        </Card>
    );
}


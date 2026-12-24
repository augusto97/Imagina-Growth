import { CircleOff, ExternalLink } from 'lucide-react';
import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { Input, Textarea } from '@/components/ui/input';
import { MoreMenu } from '@/components/ui/more-menu';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { useSaveHelp } from './api';
import type { HelpPage } from './types';

/** Cómo está la página (0.91.0): publicarla, su enlace, si sale en Google, cómo se llama y por dónde escribe quien no encontró nada. */
export function StatusCard({ page }: { page: HelpPage }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveHelp(workspace.id);
    const [asking, setAsking] = useState(false);
    const [renaming, setRenaming] = useState(false);
    const { settings, counts, can_manage: canManage } = page;
    const ways = page.ways.map((way) => t(`helpPage.status.way.${way.key}`, { name: way.label, defaultValue: way.label }));
    const switching = save.isPending && save.variables.on !== undefined;

    return (
        <Card className="igr:min-w-0 igr:overflow-hidden">
            <CardHeading
                as="h3"
                title={t('helpPage.status.title')}
                help={<Badge variant={settings.on ? 'success' : 'secondary'}>{t(settings.on ? 'helpPage.status.on' : 'helpPage.status.off')}</Badge>}
                description={
                    counts.on === 0 ? t(settings.on ? 'helpPage.status.onEmpty' : 'helpPage.status.offEmpty') : settings.on ? t('helpPage.status.onBody', { count: counts.on }) : t('helpPage.status.offBody', { count: counts.on })
                }
                action={
                    !canManage ? undefined : settings.on ? (
                        <MoreMenu size="sm" label={t('helpPage.status.options')}>
                            <DropdownMenuItem onSelect={() => setAsking(true)}>
                                <CircleOff aria-hidden />
                                {t('helpPage.status.unpublish')}
                            </DropdownMenuItem>
                        </MoreMenu>
                    ) : counts.on > 0 ? (
                        <Button type="button" loading={switching} onClick={() => save.mutate({ on: true }, { onSuccess: () => toast.success(t('helpPage.status.published')) })}>
                            {t('helpPage.status.publish')}
                        </Button>
                    ) : undefined
                }
            />
            <div className="igr:space-y-4 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                {settings.on ? (
                    <div className="igr:flex igr:items-end igr:gap-2">
                        <CopyField className="igr:flex-1" label={t('helpPage.status.link')} value={page.url} />
                        <Button variant="outline" size="icon" asChild>
                            <a href={page.url} target="_blank" rel="noopener noreferrer" aria-label={t('helpPage.status.open')} title={t('helpPage.status.open')}>
                                <ExternalLink aria-hidden />
                            </a>
                        </Button>
                    </div>
                ) : (
                    <p className="igr:text-support igr:text-muted-foreground">
                        {t('helpPage.status.willBe')} <span className="igr:break-all igr:text-foreground">{page.url}</span>
                    </p>
                )}
                <Switch checked={settings.index} disabled={!canManage} onCheckedChange={(index) => save.mutate({ index })} label={t('helpPage.status.index')} description={t('helpPage.status.indexHelp')} />
            </div>
            <div className={CARD_ROWS}>
                <div className={cn(CARD_ROW, 'igr:items-start')}>
                    <div className="igr:min-w-0 igr:flex-1 igr:text-support">
                        <p className="igr:text-caption igr:text-muted-foreground">{t('helpPage.status.heading')}</p>
                        <p className="igr:font-medium igr:break-words">{settings.title ?? page.default_title}</p>
                        <p className="igr:break-words igr:text-muted-foreground">{settings.intro ?? t('helpPage.status.noIntro')}</p>
                    </div>
                    {canManage ? (
                        <Button type="button" size="sm" variant="outline" aria-label={t('helpPage.status.changeLabel')} onClick={() => setRenaming(true)}>
                            {t('helpPage.status.change')}
                        </Button>
                    ) : null}
                </div>
                <div className={CARD_ROW}>
                    <p className="igr:min-w-0 igr:flex-1 igr:text-support igr:text-muted-foreground">
                        {ways.length > 0 ? t('helpPage.status.ways', { list: new Intl.ListFormat(workspace.locale, { type: 'disjunction' }).format(ways) }) : t('helpPage.status.noWays')}
                    </p>
                    {ways.length === 0 && canManage ? (
                        <Button variant="outline" size="sm" asChild>
                            <Link to={`/w/${workspace.id}/conexiones`}>{t('helpPage.status.connect')}</Link>
                        </Button>
                    ) : null}
                </div>
            </div>
            {renaming ? <HeadingDialog page={page} onClose={() => setRenaming(false)} /> : null}
            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                title={t('helpPage.status.unpublishTitle')}
                description={t('helpPage.status.unpublishBody')}
                confirmLabel={t('helpPage.status.unpublish')}
                tone="danger"
                loading={switching}
                onConfirm={() =>
                    save.mutate(
                        { on: false },
                        {
                            onSuccess: () => {
                                setAsking(false);
                                toast.success(t('helpPage.status.unpublished'));
                            },
                        },
                    )
                }
            />
        </Card>
    );
}

function HeadingDialog({ page, onClose }: { page: HelpPage; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveHelp(workspace.id);
    const [title, setTitle] = useState(page.settings.title ?? '');
    const [intro, setIntro] = useState(page.settings.intro ?? '');
    const errors = isApiError(save.error, 'validation') ? save.error.fieldErrors : {};
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        save.mutate(
            { title: title.trim() || null, intro: intro.trim() || null },
            {
                onSuccess: () => {
                    toast.success(t('helpPage.heading.saved'));
                    onClose();
                },
            },
        );
    };
    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-lg">
                <form onSubmit={submit} className="igr:space-y-4">
                    <DialogHeader>
                        <DialogTitle>{t('helpPage.heading.title')}</DialogTitle>
                        <DialogDescription>{t('helpPage.heading.help')}</DialogDescription>
                    </DialogHeader>
                    <Field label={t('helpPage.heading.name')} error={errors.title}>
                        {(field) => <Input {...field} maxLength={80} placeholder={page.default_title} value={title} onChange={(e) => setTitle(e.target.value)} />}
                    </Field>
                    <Field label={t('helpPage.heading.intro')} optional hint={t('helpPage.heading.introHelp')} error={errors.intro}>
                        {(field) => <Textarea {...field} rows={3} maxLength={240} placeholder={t('helpPage.heading.introPlaceholder')} value={intro} onChange={(e) => setIntro(e.target.value)} />}
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={save.isPending}>
                            {t('common.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

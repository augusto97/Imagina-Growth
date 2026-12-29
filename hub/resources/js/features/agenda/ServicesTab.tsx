import { CalendarPlus, Clock, ExternalLink, MapPin, MessageCircle, MoreHorizontal, Pencil, Phone, Plus, Trash2, TriangleAlert, UserSearch, Video } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyButton } from '@/components/ui/copy-field';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { EmptyState } from '@/components/ui/misc';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { plusTax } from '@/lib/plusTax';
import { useAgendaMutations } from './api';
import { colorFor, durationLabel, money } from './model';
import { onPublicPage, ruleBadges } from './rules';
import { ServiceEditor } from './ServiceEditor';
import { ServiceTryOut } from './ServiceTryOut';
import type { BookingOverview, Location, Service } from './types';

const LOCATION_ICON: Record<Location, typeof MapPin> = { onsite: MapPin, online: Video, phone: Phone, whatsapp: MessageCircle };

/**
 * Los servicios que se pueden reservar, como los tipos de evento de Cal.com: una fila por servicio con su color, la
 * duración, el precio, el lugar y quién atiende; prenderlo o apagarlo ahí mismo, copiar su enlace y abrir el editor. Desde
 * la 0.79.0, sus reglas en etiquetas, lo que hay que arreglar y «Probar con una persona».
 */
export function ServicesTab({ data }: { data: BookingOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { deleteService, saveService } = useAgendaMutations(workspace.id);
    const [editing, setEditing] = useState<Service | 'new' | null>(null);
    const [removing, setRemoving] = useState<Service | null>(null);
    const [trying, setTrying] = useState(false);
    const staffName = (id: string) => data.staff.find((s) => s.id === id)?.name ?? '—';
    const manage = data.can_manage;
    const canTry = workspace.abilities.includes('useLeads') && data.services.some((s) => s.active);

    return (
        <div className="igr:space-y-3">
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:max-sm:flex-wrap">
                <p className="igr:min-w-0 igr:truncate igr:text-support igr:text-muted-foreground">{t('agenda.services.help')}</p>
                <div className="igr:flex igr:shrink-0 igr:items-center igr:gap-2">
                    {canTry ? (
                        <Button size="sm" variant="outline" onClick={() => setTrying(true)}>
                            <UserSearch />
                            {t('agenda.rules.try.open')}
                        </Button>
                    ) : null}
                    {manage && data.services.length > 0 ? (
                        <Button size="sm" onClick={() => setEditing('new')}>
                            <Plus />
                            {t('agenda.services.new')}
                        </Button>
                    ) : null}
                </div>
            </div>
            {data.services.length === 0 ? (
                <EmptyState
                    bordered={false}
                    icon={CalendarPlus}
                    title={t('agenda.services.empty')}
                    description={t('agenda.services.emptyHelp')}
                    action={
                        manage ? (
                            <Button size="sm" onClick={() => setEditing('new')}>
                                <Plus />
                                {t('agenda.services.new')}
                            </Button>
                        ) : undefined
                    }
                />
            ) : (
                <ul className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card">
                    {data.services.map((s) => {
                        const Icon = LOCATION_ICON[s.location];
                        const link = onPublicPage(s) ? `${data.page_url}/${s.slug}` : null;
                        const badges = ruleBadges(s, workspace, t);
                        const who = s.staff_ids.length === 0 ? t('agenda.services.anyone') : s.staff_ids.map(staffName).join(', ');
                        return (
                            <li key={s.id} className="igr:group igr:relative igr:flex igr:items-center igr:gap-3 igr:px-4 igr:py-3 igr:transition-colors igr:hover:bg-accent/40">
                                <span aria-hidden className="igr:h-9 igr:w-1 igr:shrink-0 igr:rounded-full" style={{ background: colorFor(s.id, s.color), opacity: s.active ? 1 : 0.4 }} />
                                <div className="igr:min-w-0 igr:flex-1">
                                    <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-2">
                                        {manage ? (
                                            <button
                                                type="button"
                                                onClick={() => setEditing(s)}
                                                className="igr:truncate igr:text-left igr:text-body igr:font-medium igr:after:absolute igr:after:inset-0 igr:focus-visible:underline igr:focus-visible:outline-none"
                                            >
                                                {s.name}
                                            </button>
                                        ) : (
                                            <span className="igr:truncate igr:text-body igr:font-medium">{s.name}</span>
                                        )}
                                        {!s.active ? (
                                            <Badge variant="outline" className="igr:shrink-0">
                                                {t('agenda.services.inactive')}
                                            </Badge>
                                        ) : null}
                                    </div>
                                    <p className="igr:mt-0.5 igr:flex igr:min-w-0 igr:items-center igr:gap-x-3 igr:gap-y-0.5 igr:text-caption igr:text-muted-foreground igr:max-sm:flex-wrap">
                                        <span className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1 igr:tabular-nums">
                                            <Clock className="igr:size-3.5" aria-hidden />
                                            {durationLabel(s.duration_min)}
                                        </span>
                                        {s.price !== null ? <span className="igr:shrink-0 igr:tabular-nums">{plusTax(money(s.price, workspace.currency), s.plus_tax, s.price)}</span> : null}
                                        <span className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1">
                                            <Icon className="igr:size-3.5" aria-hidden />
                                            {t(`agenda.editor.locations.${s.location}`)}
                                        </span>
                                        <span className="igr:min-w-0 igr:truncate igr:max-sm:hidden">{who}</span>
                                        {s.questions.length > 0 ? (
                                            <span className="igr:shrink-0 igr:max-md:hidden">{t('agenda.services.questions', { count: s.questions.length })}</span>
                                        ) : null}
                                    </p>
                                    {badges.length > 0 ? (
                                        <p className="igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-1">
                                            {badges.map((b) => (
                                                <Badge key={b} variant="secondary" className="igr:max-w-full">
                                                    <span className="igr:truncate">{b}</span>
                                                </Badge>
                                            ))}
                                        </p>
                                    ) : null}
                                    {s.issue ? (
                                        <p className="igr:mt-1.5 igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-warning">
                                            <TriangleAlert className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                                            {t(`agenda.rules.issue.${s.issue}`)}
                                        </p>
                                    ) : null}
                                    {s.payment_mode === 'before' && s.deposit?.above_price ? (
                                        <p className="igr:mt-1.5 igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-warning">
                                            <TriangleAlert className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                                            {t('agenda.rules.issue.above_price')}
                                        </p>
                                    ) : null}
                                </div>
                                <div className="igr:relative igr:z-10 igr:flex igr:shrink-0 igr:items-center igr:gap-1">
                                    {manage ? (
                                        <Switch
                                            size="sm"
                                            checked={s.active}
                                            aria-label={t('agenda.services.toggle', { name: s.name })}
                                            disabled={saveService.isPending}
                                            onCheckedChange={(active) =>
                                                saveService.mutate(
                                                    { id: s.id, data: { active } },
                                                    {
                                                        onSuccess: () => toast.success(t(active ? 'agenda.services.activated' : 'agenda.services.deactivated')),
                                                        onError: (e) => toast.error(errorMessage(e, t)),
                                                    },
                                                )
                                            }
                                            className="igr:mr-1"
                                        />
                                    ) : null}
                                    {link !== null ? <CopyButton value={link} label={t('agenda.services.copyLink')} variant="ghost" size="icon" className="igr:size-8 igr:max-sm:hidden" /> : null}
                                    {manage ? (
                                        <DropdownMenu>
                                            <DropdownMenuTrigger asChild>
                                                <Button variant="ghost" size="icon" className="igr:size-8" aria-label={t('agenda.services.more', { name: s.name })}>
                                                    <MoreHorizontal />
                                                </Button>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align="end">
                                                <DropdownMenuItem onSelect={() => setEditing(s)}>
                                                    <Pencil />
                                                    {t('agenda.edit')}
                                                </DropdownMenuItem>
                                                {link !== null ? (
                                                    <DropdownMenuItem asChild>
                                                        <a href={link} target="_blank" rel="noreferrer">
                                                            <ExternalLink />
                                                            {t('agenda.services.open')}
                                                        </a>
                                                    </DropdownMenuItem>
                                                ) : null}
                                                <DropdownMenuSeparator />
                                                <DropdownMenuItem onSelect={() => setRemoving(s)} className="igr:text-destructive">
                                                    <Trash2 />
                                                    {t('agenda.services.delete')}
                                                </DropdownMenuItem>
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    ) : null}
                                </div>
                            </li>
                        );
                    })}
                </ul>
            )}
            {editing !== null ? <ServiceEditor data={data} service={editing === 'new' ? null : editing} onClose={() => setEditing(null)} /> : null}
            {trying ? <ServiceTryOut onClose={() => setTrying(false)} /> : null}
            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(open) => (!open ? setRemoving(null) : undefined)}
                title={t('agenda.services.deleteTitle', { name: removing?.name ?? '' })}
                description={t('agenda.services.deleteHelp')}
                confirmLabel={t('agenda.services.deleteConfirm')}
                tone="danger"
                loading={deleteService.isPending}
                onConfirm={() =>
                    removing &&
                    deleteService.mutate(removing.id, {
                        onSuccess: () => {
                            toast.success(t('agenda.services.deleted'));
                            setRemoving(null);
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </div>
    );
}

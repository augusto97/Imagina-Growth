import { Download, type LucideIcon, Tag, UserRoundSearch, UsersRound, Workflow, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { MoreMenu } from '@/components/ui/more-menu';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';

/** Lo que se hace con las personas elegidas; null, lo que el rol no puede. */
export interface BulkActions {
    group: (() => void) | null;
    tags: (() => void) | null;
    /** `why`: por qué no se puede con esta selección (todas las que cumplen los filtros, o demasiadas). */
    enroll: { run: () => void; why: string | null } | null;
    relationship: { run: () => void; why: string | null } | null;
    exportUrl: string | null;
}

interface Extra {
    key: string;
    icon: LucideIcon;
    label: string;
    run?: () => void;
    href?: string;
    why?: string | null;
}

/**
 * La barra de abajo con alguien elegido: «Agregar a un grupo» resalta y lo demás va al lado. En el celular (0.84.0), una sola fila con
 * lo demás en «Más acciones»: con cinco botones uno debajo de otro tapaba media lista.
 */
export function BulkBar({ count, onSelectAll, total, actions, onClear }: { count: number; onSelectAll: (() => void) | null; total: number; actions: BulkActions; onClear: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const phone = useMedia(PHONE_QUERY);
    const number = (n: number) => formatNumber(n, workspace.locale);
    const extras: Extra[] = [
        ...(actions.tags ? [{ key: 'tags', icon: Tag, label: t('contacts.bulkTags.open'), run: actions.tags }] : []),
        ...(actions.enroll ? [{ key: 'enroll', icon: Workflow, label: t('contacts.enroll.open'), ...actions.enroll }] : []),
        ...(actions.relationship ? [{ key: 'relationship', icon: UserRoundSearch, label: t('contacts.relationship.bulk.selected'), ...actions.relationship }] : []),
        ...(actions.exportUrl !== null ? [{ key: 'export', icon: Download, label: t('contacts.bulk.export'), href: actions.exportUrl }] : []),
    ];
    const exporting = () => toast.success(t('contacts.bulk.exporting'));
    return (
        <div
            role="region"
            aria-label={t('contacts.bulk.label')}
            className="igr:sticky igr:bottom-3 igr:z-10 igr:mt-3 igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:rounded-xl igr:border igr:bg-popover igr:px-3 igr:py-2 igr:shadow-lg"
        >
            <span className="igr:text-body igr:font-medium igr:tabular-nums">{t('contacts.bulk.selected', { count, formatted: number(count) })}</span>
            {onSelectAll ? (
                <Button variant="link" size="sm" className="igr:max-sm:order-last igr:max-sm:w-full igr:max-sm:justify-start igr:max-sm:px-0" onClick={onSelectAll}>
                    {t('contacts.bulk.selectAll', { count: total, formatted: number(total) })}
                </Button>
            ) : null}
            <div className="igr:ml-auto igr:flex igr:items-center igr:gap-1.5">
                {phone
                    ? null
                    : extras.map(({ key, icon: Icon, label, run, href, why }) =>
                          href !== undefined ? (
                              <Button key={key} variant="ghost" size="sm" asChild>
                                  <a href={href} download onClick={exporting}>
                                      <Icon />
                                      {label}
                                  </a>
                              </Button>
                          ) : (
                              <Button key={key} variant="ghost" size="sm" disabled={Boolean(why)} title={why ?? undefined} onClick={run} aria-haspopup="dialog">
                                  <Icon />
                                  {label}
                              </Button>
                          ),
                      )}
                {actions.group ? (
                    <Button size="sm" onClick={actions.group} aria-haspopup="dialog">
                        <UsersRound />
                        {t('contacts.bulk.addToGroup')}
                    </Button>
                ) : null}
                {phone && extras.length > 0 ? (
                    <MoreMenu label={t('contacts.list.more')} size="sm">
                        {extras.map(({ key, icon: Icon, label, run, href, why }) =>
                            href !== undefined ? (
                                <DropdownMenuItem key={key} asChild>
                                    <a href={href} download onClick={exporting}>
                                        <Icon />
                                        {label}
                                    </a>
                                </DropdownMenuItem>
                            ) : (
                                <DropdownMenuItem key={key} disabled={Boolean(why)} title={why ?? undefined} onSelect={run}>
                                    <Icon />
                                    {label}
                                </DropdownMenuItem>
                            ),
                        )}
                    </MoreMenu>
                ) : null}
                <Button variant="ghost" size="icon" className="igr:size-8" onClick={onClear} aria-label={t('contacts.bulk.clear')}>
                    <X />
                </Button>
            </div>
        </div>
    );
}

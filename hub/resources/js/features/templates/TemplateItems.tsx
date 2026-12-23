import { Archive, ArchiveRestore, Copy, Eye, Mail, MessageCircle, MessageSquareText, MoreHorizontal } from 'lucide-react';
import { Fragment, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS } from '@/components/ui/card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatRelative } from '@/lib/format';
import type { TemplateSummary } from './api';
import { readableExcerpt } from './content';
import { TemplateThumb } from './Thumbs';
import { StateText, WaStatusAction, WaStatusText } from './WaStatus';

export const CHANNEL_ICON = { email: Mail, sms: MessageSquareText, whatsapp: MessageCircle } as const;

export interface ItemActions {
    onOpen: () => void;
    onDuplicate: () => void;
    onArchive: () => void;
    onRestore: () => void;
}

interface ItemsProps {
    rows: TemplateSummary[];
    connected: boolean;
    textOnly: boolean;
    canEdit: boolean;
    examples: Record<string, string>;
    actionsFor: (tpl: TemplateSummary) => ItemActions;
}

type ItemProps = Omit<ItemsProps, 'rows' | 'actionsFor'> & ItemActions & { tpl: TemplateSummary };

/** La tarjeta de una plantilla, tuya o de la galería. */
export const ITEM_CARD = 'igr:relative igr:flex igr:flex-col igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:shadow-xs';
/** La tarjeta (o la fila) entera se toca, y lo que va encima (el menú, un botón) sigue siendo suyo. */
const STRETCHED = 'igr:after:absolute igr:after:inset-0 igr:focus-visible:outline-none';
const ABOVE = 'igr:relative igr:z-10';
const FOCUS_BOX = 'igr:has-[a:focus-visible]:ring-2 igr:has-[a:focus-visible]:ring-ring';

/** La cuadrícula: el mensaje como lo ve el cliente, el nombre completo y en qué está. */
export function TemplateGrid({ rows, actionsFor, ...rest }: ItemsProps) {
    return (
        <ul className="igr:grid igr:gap-4 igr:sm:grid-cols-2 igr:lg:grid-cols-3 igr:2xl:grid-cols-4">
            {rows.map((tpl) => (
                <TemplateCard key={tpl.id} tpl={tpl} {...rest} {...actionsFor(tpl)} />
            ))}
        </ul>
    );
}

export function TemplateRows({ rows, actionsFor, ...rest }: ItemsProps) {
    return (
        <Card className="igr:overflow-hidden">
            <ul className={cn(CARD_ROWS, 'igr:border-t-0')}>
                {rows.map((tpl) => (
                    <TemplateRow key={tpl.id} tpl={tpl} {...rest} {...actionsFor(tpl)} />
                ))}
            </ul>
        </Card>
    );
}

function TemplateCard({ tpl, connected, textOnly, canEdit, examples, ...actions }: ItemProps) {
    return (
        <li className={cn(ITEM_CARD, 'igr:transition-shadow igr:hover:shadow-md', FOCUS_BOX)}>
            <TemplateThumb tpl={tpl} examples={examples} height={116} className="igr:border-b" />
            <div className="igr:flex igr:flex-1 igr:flex-col igr:py-3 igr:pr-2 igr:pl-4">
                <div className="igr:flex igr:items-start igr:gap-2">
                    <TemplateLink tpl={tpl} className="igr:line-clamp-2" />
                    <TemplateMenu tpl={tpl} canEdit={canEdit} {...actions} />
                </div>
                <TemplateFacts tpl={tpl} connected={connected} textOnly={textOnly} className="igr:mt-auto igr:pt-1.5" />
                <Fix tpl={tpl} connected={connected} textOnly={textOnly} />
            </div>
        </li>
    );
}

function TemplateRow({ tpl, connected, textOnly, canEdit, examples, ...actions }: ItemProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const Icon = CHANNEL_ICON[tpl.channel];
    const excerpt = excerptOf(tpl, workspace.name, examples);
    return (
        <li
            className={cn(
                'igr:relative igr:flex igr:items-start igr:gap-3 igr:py-3 igr:pr-2 igr:pl-4 igr:transition-colors igr:hover:bg-accent/60 igr:sm:pl-5 igr:md:items-center',
                FOCUS_BOX,
                'igr:has-[a:focus-visible]:ring-inset',
            )}
        >
            <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground igr:md:mt-0" aria-label={t(`templates.channels.${tpl.channel}`)} />
            <div className="igr:min-w-0 igr:flex-1 igr:md:grid igr:md:grid-cols-[minmax(0,1fr)_minmax(0,240px)_96px] igr:md:items-center igr:md:gap-4">
                <div className="igr:min-w-0">
                    <TemplateLink tpl={tpl} />
                    {excerpt ? <p className="igr:truncate igr:text-support igr:text-muted-foreground">{excerpt}</p> : null}
                </div>
                <div className="igr:min-w-0">
                    <TemplateFacts tpl={tpl} connected={connected} textOnly={textOnly} className="igr:max-md:mt-1" />
                    <Fix tpl={tpl} connected={connected} textOnly={textOnly} />
                </div>
                <span className="igr:text-caption igr:whitespace-nowrap igr:text-muted-foreground igr:max-md:hidden">{formatRelative(tpl.updated_at, workspace.locale)}</span>
            </div>
            <TemplateMenu tpl={tpl} canEdit={canEdit} {...actions} />
        </li>
    );
}

function TemplateLink({ tpl, className }: { tpl: TemplateSummary; className?: string }) {
    const { workspace } = useWorkspace();
    return (
        <div className="igr:min-w-0 igr:flex-1">
            <Link to={`/w/${workspace.id}/plantillas/${tpl.id}`} className={cn('igr:font-medium igr:text-pretty igr:text-foreground', className, STRETCHED)}>
                {tpl.name}
            </Link>
        </div>
    );
}

/** En una línea: en qué está, si es de utilidad y dónde se usa. Lo que no dice nada («sin usar») no sale. */
function TemplateFacts({ tpl, connected, textOnly, className }: { tpl: TemplateSummary; connected: boolean; textOnly: boolean; className?: string }) {
    const { t } = useTranslation();
    const usage = [
        (tpl.usage?.flows ?? 0) > 0 ? t('templates.wa.usage.flows', { count: tpl.usage?.flows }) : null,
        (tpl.usage?.campaigns ?? 0) > 0 ? t('templates.wa.usage.campaigns', { count: tpl.usage?.campaigns }) : null,
    ].filter((p): p is string => p !== null);
    const facts: ReactNode[] = [
        tpl.channel === 'whatsapp' && tpl.status !== 'archived' ? <WaStatusText key="wa" template={tpl} connected={connected} textOnly={textOnly} /> : <PlainStatus key="plain" tpl={tpl} />,
        tpl.category !== 'marketing' ? <span key="category">{t(`templates.categories.${tpl.category}`)}</span> : null,
        usage.length > 0 ? <span key="usage">{t('templates.wa.usage.in', { list: usage.join(' · ') })}</span> : null,
    ].filter(Boolean);
    return (
        <div className={cn('igr:text-support igr:text-muted-foreground', className)}>
            {facts.map((fact, i) => (
                // El punto va al final de cada dato: si la línea se parte, la siguiente no empieza con él.
                <Fragment key={i}>
                    {fact}
                    {i < facts.length - 1 ? ' · ' : null}
                </Fragment>
            ))}
        </div>
    );
}

/** El estado de una plantilla de correo o SMS en palabras. */
function PlainStatus({ tpl }: { tpl: TemplateSummary }) {
    const { t } = useTranslation();
    if (tpl.status === 'ready') return <StateText state="text_only" />;
    return <span>{t(`templates.statusText.${tpl.status}`)}</span>;
}

/** Lo que falta para poder enviarla, si se resuelve desde aquí. */
function Fix({ tpl, connected, textOnly }: { tpl: TemplateSummary; connected: boolean; textOnly: boolean }) {
    if (tpl.channel !== 'whatsapp' || tpl.status === 'archived') return null;
    return (
        <div className={cn(ABOVE, 'igr:mt-2 igr:w-fit igr:empty:hidden')}>
            <WaStatusAction template={tpl} connected={connected} textOnly={textOnly} />
        </div>
    );
}

/** Lo que se ve de la plantilla en una línea: el texto con los datos de ejemplo (sin Liquid cortado) o el nombre de Meta. */
function excerptOf(tpl: TemplateSummary, business: string, examples: Record<string, string>): string | null {
    // WhatsApp: la primera línea del mensaje (0.28.0), no el nombre técnico de Meta; los {{1}} de una de Meta, como «…».
    if (tpl.excerpt) return readableExcerpt(tpl.excerpt, { business, examples });
    return tpl.channel === 'whatsapp' && tpl.wa_template_name ? tpl.wa_template_name : null;
}

function TemplateMenu({ tpl, canEdit, onOpen, onDuplicate, onArchive, onRestore }: ItemActions & { tpl: TemplateSummary; canEdit: boolean }) {
    const { t } = useTranslation();
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="ghost" size="icon" className={cn(ABOVE, 'igr:-my-1.5 igr:shrink-0')} aria-label={t('templates.columns.actionsFor', { name: tpl.name })}>
                    <MoreHorizontal />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuItem onSelect={onOpen}>
                    <Eye />
                    {t('templates.actions.open')}
                </DropdownMenuItem>
                {canEdit ? (
                    <>
                        <DropdownMenuItem onSelect={onDuplicate}>
                            <Copy />
                            {t('templates.actions.duplicate')}
                        </DropdownMenuItem>
                        {tpl.status === 'archived' ? (
                            <DropdownMenuItem onSelect={onRestore}>
                                <ArchiveRestore />
                                {t('templates.actions.restore')}
                            </DropdownMenuItem>
                        ) : (
                            <DropdownMenuItem onSelect={onArchive}>
                                <Archive />
                                {t('templates.actions.archive')}
                            </DropdownMenuItem>
                        )}
                    </>
                ) : null}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

import { ArrowLeft, Mail, MessageCircle, MessageSquareText, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Select } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { AutoBreadcrumbs } from '@/components/ui/page-header';
import { TOUCH_LINE } from '@/components/ui/touch';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { cn } from '@/lib/cn';
import { CATEGORIES, type TemplateCategory, type TemplateChannel } from '../api';
import { returnKey } from '../returnTo';

const CHANNEL_ICON = { email: Mail, sms: MessageSquareText, whatsapp: MessageCircle } as const;

export interface EditorAction {
    key: 'save' | 'finish' | 'preview' | 'test';
    label: string;
    icon?: LucideIcon;
    loading?: boolean;
    disabled?: boolean;
    title?: string;
}

/** De dónde se viene: el paso de una automatización o una campaña (`?volver=`); si no, la miga. */
export function EditorBack({ back }: { back: string | null }) {
    const { t } = useTranslation();
    if (back === null) return <AutoBreadcrumbs />;
    return (
        <Link to={back} className={cn('igr:mb-3 igr:inline-flex igr:items-center igr:gap-1 igr:rounded-sm igr:text-support igr:text-muted-foreground igr:transition-colors igr:hover:text-foreground', TOUCH_LINE)}>
            <ArrowLeft className="igr:size-3.5" aria-hidden />
            {t(`templates.editor.backTo.${returnKey(back)}`)}
        </Link>
    );
}

/**
 * La cabecera del editor (0.84.0): el nombre completo, en las líneas que ocupe; debajo, por dónde sale, la categoría y en qué va;
 * y las acciones a la derecha o, si no caben, en su propia fila. Solo salen las que hacen algo. En el celular queda a la vista la
 * principal, del ancho de la pantalla, y las demás en «Más acciones»: antes se montaban en el nombre y la última se cortaba.
 */
export function EditorHeader({
    channel,
    name,
    onName,
    nameError,
    category,
    onCategory,
    canEdit,
    status,
    dirty,
    actions,
    primary,
    onAction,
}: {
    channel: TemplateChannel;
    name: string;
    onName: (name: string) => void;
    nameError?: string | undefined;
    category: TemplateCategory;
    onCategory: (category: TemplateCategory) => void;
    canEdit: boolean;
    status?: ReactNode;
    dirty: boolean;
    actions: EditorAction[];
    primary: EditorAction | null;
    onAction: (key: EditorAction['key']) => void;
}) {
    const { t } = useTranslation();
    const phone = useMedia(PHONE_QUERY);
    const Icon = CHANNEL_ICON[channel];
    // En el celular, la principal y el resto detrás de «Más acciones»; si no hay principal, la primera queda a la vista.
    const shown = phone ? (primary ? [] : actions.slice(0, 1)) : actions;
    const hidden = phone ? actions.slice(shown.length) : [];

    return (
        <div className="igr:flex igr:flex-col igr:gap-3 igr:lg:flex-row igr:lg:items-start igr:lg:justify-between igr:lg:gap-6">
            <div className="igr:min-w-0 igr:flex-1">
                {/* El texto de atrás da el alto: así el campo crece con el nombre en todos los navegadores. */}
                <div className="igr:-mx-2 igr:grid igr:max-w-3xl igr:text-section igr:font-semibold igr:tracking-tight igr:sm:text-title">
                    <span className="igr:invisible igr:col-start-1 igr:row-start-1 igr:min-w-0 igr:border igr:border-transparent igr:px-2 igr:py-0.5 igr:break-words igr:whitespace-pre-wrap" aria-hidden>
                        {name === '' ? t('templates.editor.namePlaceholder') : name}{' '}
                    </span>
                    <textarea
                        id="tpl-name"
                        rows={1}
                        value={name}
                        maxLength={160}
                        disabled={!canEdit}
                        aria-label={t('templates.fields.name')}
                        aria-invalid={nameError ? true : undefined}
                        placeholder={t('templates.editor.namePlaceholder')}
                        onChange={(e) => onName(e.target.value.replace(/\s*\n\s*/g, ' '))}
                        onKeyDown={(e) => {
                            if (e.key !== 'Enter') return;
                            e.preventDefault();
                            e.currentTarget.blur();
                        }}
                        className="igr:col-start-1 igr:row-start-1 igr:w-full igr:min-w-0 igr:resize-none igr:overflow-hidden igr:rounded-md igr:border igr:border-transparent igr:bg-transparent igr:px-2 igr:py-0.5 igr:text-foreground igr:transition-colors igr:placeholder:text-muted-foreground igr:hover:border-border igr:focus-visible:border-input igr:focus-visible:bg-card igr:focus-visible:ring-2 igr:focus-visible:ring-ring/40 igr:focus-visible:outline-none igr:disabled:hover:border-transparent igr:aria-invalid:border-destructive"
                    />
                </div>
                <FieldError message={nameError} htmlFor="tpl-name" className="igr:mt-1" />
                <div className="igr:mt-1 igr:flex igr:flex-wrap igr:items-center igr:gap-x-2.5 igr:gap-y-1.5 igr:text-support igr:text-muted-foreground">
                    <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                        <Icon className="igr:size-3.5" aria-hidden />
                        {t(`templates.channels.${channel}`)}
                    </span>
                    <Select aria-label={t('templates.fields.category')} value={category} onChange={(e) => onCategory(e.target.value as TemplateCategory)} disabled={!canEdit} className="igr:h-8 igr:w-auto">
                        {CATEGORIES.map((c) => (
                            <option key={c} value={c}>
                                {t(`templates.categories.${c}`)}
                            </option>
                        ))}
                    </Select>
                    {status}
                    {dirty ? (
                        <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-warning">
                            <span className="igr:size-1.5 igr:rounded-full igr:bg-warning-icon" aria-hidden />
                            {t('templates.editor.unsaved')}
                        </span>
                    ) : null}
                </div>
            </div>
            {actions.length > 0 || primary ? (
                <div role="group" aria-label={t('templates.editor.actions')} className="igr:flex igr:items-center igr:gap-2">
                    {shown.map((a) => (
                        <ActionButton key={a.key} action={a} variant="outline" onAction={onAction} className={phone ? 'igr:flex-1' : undefined} />
                    ))}
                    {primary ? <ActionButton action={primary} variant="default" onAction={onAction} className={phone ? 'igr:flex-1' : undefined} /> : null}
                    {hidden.length > 0 ? (
                        <MoreMenu label={t('templates.more')}>
                            {hidden.map((a) => (
                                <DropdownMenuItem key={a.key} disabled={a.disabled === true || a.loading === true} onSelect={() => onAction(a.key)}>
                                    {a.icon ? <a.icon /> : null}
                                    {a.label}
                                </DropdownMenuItem>
                            ))}
                        </MoreMenu>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}

function ActionButton({ action, variant, onAction, className }: { action: EditorAction; variant: 'default' | 'outline'; onAction: (key: EditorAction['key']) => void; className?: string | undefined }) {
    const Icon = action.icon;
    return (
        <Button type="button" variant={variant} onClick={() => onAction(action.key)} loading={action.loading === true} disabled={action.disabled === true} title={action.title} className={className}>
            {Icon ? <Icon /> : null}
            {action.label}
        </Button>
    );
}

import { Braces } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { businessKind, type BusinessKind } from '@/features/flows/business';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useVariableCatalog, type VariableGroup } from '../api';
import { AUTOMATION_DATA, type MessageScope, useMessageScope } from '../scope';

/** Grupos que solo tienen datos en una tienda o en un negocio de servicios (nunca «carrito» ni «pedido» sin tienda). Cotizar es de todos (0.92.0). */
const STORE_GROUPS = ['carrito', 'cupon', 'pedido', 'envio', 'producto', 'recomendaciones', 'catalogo'];
const SERVICE_GROUPS = ['cita', 'lead', 'evento'];

/**
 * Los grupos que aplican al negocio, los de servicios primero en un negocio de servicios. En una campaña (0.84.0) no van el
 * carrito, el pedido ni la cita: ahí no existen y a todas las personas les saldrían vacíos.
 */
export function groupsFor(groups: VariableGroup[], kind: BusinessKind, scope: MessageScope = 'library'): VariableGroup[] {
    const visible = groups
        .filter((g) => scope !== 'campaign' || !AUTOMATION_DATA.includes(g.key))
        .filter((g) => (kind === 'services' ? !STORE_GROUPS.includes(g.key) : kind === 'store' ? !SERVICE_GROUPS.includes(g.key) : true));
    if (kind !== 'services') return visible;
    const rank = (g: VariableGroup) => (g.key === 'contacto' ? 0 : SERVICE_GROUPS.includes(g.key) ? 1 : 2);
    return [...visible].sort((a, b) => rank(a) - rank(b));
}

/** «{{ enlaces.agendar | default: … }}» → «enlaces_agendar», para la ayuda de cada variable. */
export function exprKey(expr: string): string {
    const m = /\{\{\s*([a-z_]+)\.([a-z_]+)/.exec(expr);
    return m ? `${m[1]}_${m[2]}` : '';
}

/** Solo los datos que son una dirección: lo que puede abrir un botón. */
export function linkGroups(groups: VariableGroup[]): VariableGroup[] {
    return groups.map((g) => ({ ...g, items: g.items.filter((i) => /^https?:\/\//.test(i.example)) })).filter((g) => g.items.length > 0);
}

/**
 * Selector de los datos de cada persona (contacto, tu negocio, cita, carrito…) para insertar donde está el cursor. `label`
 * es su nombre, el mismo a la vista y para el lector de pantalla; `links` deja solo los que son una dirección.
 */
export function VariablePicker({ onPick, disabled, size = 'sm', label, links = false }: { onPick: (expr: string) => void; disabled?: boolean; size?: 'sm' | 'icon'; label?: string; links?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const catalog = useVariableCatalog(workspace.id);
    const visible = groupsFor(catalog.data ?? [], businessKind(workspace), useMessageScope());
    const groups = links ? linkGroups(visible) : visible;
    const name = label ?? t('templates.variables.insert');

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                {size === 'icon' ? (
                    <Button type="button" variant="outline" size="icon" disabled={disabled} aria-label={name} title={name}>
                        <Braces />
                    </Button>
                ) : (
                    <Button type="button" variant="outline" size="sm" disabled={disabled}>
                        <Braces />
                        {name}
                    </Button>
                )}
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="igr:max-h-[420px] igr:w-[340px] igr:max-w-[calc(100vw-1rem)] igr:overflow-y-auto">
                {catalog.isPending ? (
                    <DropdownMenuLabel className="igr:text-muted-foreground">{t('common.loading')}</DropdownMenuLabel>
                ) : (
                    groups.map((group, i) => (
                        <div key={group.key}>
                            {i > 0 && <DropdownMenuSeparator />}
                            <DropdownMenuLabel className="igr:pb-0.5">{t(`templates.variables.groups.${group.key}.label`, { defaultValue: group.label })}</DropdownMenuLabel>
                            {t(`templates.variables.groups.${group.key}.help`, { defaultValue: '' }) !== '' ? (
                                <p className="igr:px-2 igr:pb-1 igr:text-caption igr:text-muted-foreground">{t(`templates.variables.groups.${group.key}.help`)}</p>
                            ) : null}
                            {group.items.map((item) => {
                                const hint = t(`templates.variables.hints.${exprKey(item.expr)}`, { defaultValue: '' });
                                return (
                                    <DropdownMenuItem key={item.expr} onSelect={() => onPick(item.expr)} className="igr:flex-col igr:items-start igr:gap-0.5">
                                        <span className="igr:flex igr:w-full igr:items-baseline igr:justify-between igr:gap-2">
                                            <span>{item.label}</span>
                                            <span className="igr:max-w-[45%] igr:truncate igr:text-caption igr:text-muted-foreground">{t('templates.variables.example', { value: item.example })}</span>
                                        </span>
                                        {hint !== '' ? <span className="igr:text-caption igr:text-muted-foreground">{hint}</span> : null}
                                    </DropdownMenuItem>
                                );
                            })}
                        </div>
                    ))
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

import { ArrowRight, Lock, Pin, PinOff } from 'lucide-react';
import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { IconTile } from '@/components/ui/icon-tile';
import { lockLabelKey } from '@/components/layout/SectionNav';
import { groupedItems, itemInUse, itemLock, itemPath, itemPinned, itemPurpose, itemVisible, NAV_GROUPS, toolItems, type NavContext, type NavGroup, type NavItem } from '@/components/layout/nav';
import { useNavPin } from '@/components/layout/navPins';
import { statusGroup } from './presentation';
import { LazyToolShowcase } from './showcase/lazy';
import type { StrategySummary } from './types';

/** Las estrategias que usan cada herramienta (por su `tools`), en el orden del catálogo. */
export function strategiesByTool(
    strategies: readonly (Pick<StrategySummary, 'key' | 'name' | 'tools'> & Partial<Pick<StrategySummary, 'relevant' | 'status'>>)[],
): Map<string, { key: string; name: string }[]> {
    const out = new Map<string, { key: string; name: string }[]>();
    for (const s of strategies) {
        // Solo cuentan las que le sirven a este negocio (o las que ya tiene prendidas): «La usan 29» no cuenta las de tienda
        // en un negocio de servicios (E21).
        if (s.relevant === false && !(s.status && statusGroup(s.status) === 'on')) continue;
        for (const tool of s.tools ?? []) {
            out.set(tool, [...(out.get(tool) ?? []), { key: s.key, name: s.name }]);
        }
    }
    return out;
}

/** ¿Por qué sale (o no) en el menú? En uso (tiene algo o la usa una estrategia), fijada por la persona o sin usar. */
export function toolState(item: Pick<NavItem, 'key' | 'group'>, ctx: Pick<NavContext, 'inUse' | 'pins'>): 'in_use' | 'pinned' | 'unused' {
    if (Array.isArray(ctx.inUse) && ctx.inUse.includes(item.key)) {
        return 'in_use';
    }
    if (itemPinned(item, ctx)) {
        return 'pinned';
    }
    return itemInUse(item, ctx) ? 'in_use' : 'unused';
}

/**
 * Qué estrategias la usan, corto (E21: antes «La usan: A, B, C y 27 más»): una o dos se nombran; con más, cuántas y
 * dos de ejemplo («La usan 28 estrategias, como A y B.»). Los nombres llevan a su detalle.
 */
export function UsedBy({ used, base }: { used: readonly { key: string; name: string }[]; base: string }) {
    const { t } = useTranslation();
    const [first, second] = used;
    if (!first) {
        return null;
    }
    const link = (s: { key: string; name: string }) => (
        <Link to={`${base}/estrategias/${s.key}`} className="igr:font-medium igr:text-foreground igr:underline-offset-2 igr:hover:underline">
            {s.name}
        </Link>
    );
    const lead = used.length > 2 ? t('strategies.tools.usedMany', { count: used.length }) : t('strategies.tools.usedBy', { count: used.length });
    return (
        <>
            {lead} {link(first)}
            {second ? (
                <>
                    {' '}
                    {t('strategies.tools.and')} {link(second)}
                </>
            ) : null}
            .
        </>
    );
}

function ToolCard({ item, ctx, base, used, ws }: { item: NavItem; ctx: NavContext; base: string; used: { key: string; name: string }[]; ws: string }) {
    const { t } = useTranslation();
    const state = toolState(item, ctx);
    const lock = itemLock(item, ctx);
    const pins = ctx.pins ?? [];
    const pin = useNavPin(ws, pins);
    const pinned = itemPinned(item, ctx);
    const name = t(`nav.${item.key}`);
    return (
        <li className="igr:group igr:flex igr:flex-col igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs">
            {/* Lo que es, a la vista (decorativo: el nombre y el para qué sirve lo dicen en texto; el enlace repite «Abrir»). */}
            <Link to={itemPath(base, item)} tabIndex={-1} aria-hidden className="igr:-mx-4 igr:-mt-4 igr:mb-4 igr:block igr:overflow-hidden igr:border-b">
                <LazyToolShowcase
                    item={item}
                    store={itemVisible({ audience: 'store' }, ctx)}
                    className="igr:origin-bottom igr:transition-transform igr:duration-200 igr:ease-out igr:group-hover:scale-[1.025] igr:motion-reduce:transition-none igr:motion-reduce:group-hover:scale-100"
                />
            </Link>
            <div className="igr:flex igr:items-start igr:gap-3">
                <IconTile icon={item.icon} tone={item.tone ?? 'indigo'} size="sm" />
                <div className="igr:min-w-0 igr:flex-1">
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        <h4 className="igr:text-body igr:font-semibold igr:text-foreground">{name}</h4>
                        {state === 'in_use' ? <Badge variant="success">{t('strategies.tools.inUse')}</Badge> : null}
                        {state === 'pinned' ? <Badge variant="brand">{t('strategies.tools.pinned')}</Badge> : null}
                        {lock ? (
                            <Badge variant="outline">
                                <Lock className="igr:size-3" aria-hidden />
                                {t(lockLabelKey(lock))}
                            </Badge>
                        ) : null}
                    </div>
                    <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{itemPurpose(t, item.key, ctx)}</p>
                </div>
            </div>
            {/* Que ninguna la use no se dice (0.84.0): salía igual en casi todas y no pedía nada. */}
            {used.length > 0 ? (
                <p className="igr:mt-3 igr:text-caption igr:text-muted-foreground">
                    <UsedBy used={used} base={base} />
                </p>
            ) : null}
            <div className="igr:mt-auto igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:pt-4">
                <Button asChild size="sm" variant="outline">
                    <Link to={itemPath(base, item)}>
                        {t('strategies.tools.open')}
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
                <Button
                    size="sm"
                    variant="ghost"
                    onClick={() => pin.mutate(item.key)}
                    disabled={pin.isPending}
                    aria-pressed={pinned}
                    aria-label={t(pinned ? 'ui.sectionNav.unpin' : 'ui.sectionNav.pin', { name })}
                >
                    {pinned ? <PinOff aria-hidden /> : <Pin aria-hidden />}
                    {t(pinned ? 'strategies.tools.unpin' : 'strategies.tools.pin')}
                </Button>
            </div>
        </li>
    );
}

/**
 * La pestaña «Herramientas» del catálogo (0.15.0, docs/diseno/enfoque-v3.md §2.1): todas las herramientas de Estrategias,
 * en uso o no, por grupo, con su para qué sirve, la estrategia que la usa, si sale en el menú y «Fijar en el menú». Así
 * nada queda escondido para quien lo busca. Solo las que aplican al rol y al tipo de negocio (`itemVisible`).
 */
export function ToolsCatalog({
    ctx,
    base,
    ws,
    strategies,
    group,
    onGroup,
}: {
    ctx: NavContext;
    base: string;
    ws: string;
    strategies: readonly StrategySummary[];
    group: NavGroup | null;
    onGroup: (group: NavGroup | null) => void;
}) {
    const { t } = useTranslation();
    const tools = useMemo(() => toolItems().filter((i) => itemVisible(i, ctx)), [ctx]);
    const used = useMemo(() => strategiesByTool(strategies), [strategies]);
    const groups = groupedItems(tools).filter((g) => group === null || g.group === group);
    const counts = Object.fromEntries(NAV_GROUPS.map((g) => [g, tools.filter((i) => i.group === g).length])) as Record<NavGroup, number>;
    const inMenu = tools.filter((i) => itemInUse(i, ctx)).length;

    return (
        <section aria-labelledby="str-tools">
            <div className="igr:mb-4">
                <h2 id="str-tools" className="igr:text-section igr:font-semibold igr:text-foreground">
                    {t('strategies.tools.title')}
                </h2>
                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">
                    {t('strategies.tools.description', {
                        count: inMenu,
                        total: tools.length,
                    })}
                </p>
            </div>
            <ChipGroup label={t('strategies.tools.groups')} scroll>
                <Chip pressed={group === null} onClick={() => onGroup(null)} count={tools.length}>
                    {t('strategies.tools.all')}
                </Chip>
                {NAV_GROUPS.filter((g) => counts[g] > 0).map((g) => (
                    <Chip key={g} pressed={group === g} onClick={() => onGroup(g)} count={counts[g]}>
                        {t(`nav.groups.${g}`)}
                    </Chip>
                ))}
            </ChipGroup>
            <div className="igr:mt-6 igr:space-y-8">
                {groups.map(({ group: g, items }) => (
                    <section key={g ?? 'main'} aria-labelledby={`str-tools-${g ?? 'main'}`}>
                        <h3 id={`str-tools-${g ?? 'main'}`} className="igr:mb-3 igr:text-body igr:font-semibold igr:text-foreground">
                            {g ? t(`nav.groups.${g}`) : null}
                        </h3>
                        <ul className="igr:grid igr:gap-4 igr:md:grid-cols-2 igr:xl:grid-cols-3">
                            {items.map((item) => (
                                <ToolCard key={item.key} item={item} ctx={ctx} base={base} used={used.get(item.key) ?? []} ws={ws} />
                            ))}
                        </ul>
                    </section>
                ))}
            </div>
        </section>
    );
}

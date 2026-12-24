import { ChevronRight, Search } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { IconTile } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { SheetBody, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { useActionGallery } from './api';
import { GROUPS } from './groups';
import { galleryIcon } from './icons';
import { filterCards, galleryCards, type GalleryCard } from './model';

type Shown = 'all' | (typeof GROUPS)[number];

/**
 * «Nueva acción» (0.90.0, docs/diseno/conexiones-abiertas.md §3): en vez de un formulario en blanco, lo que se puede hacer, con sus palabras, un
 * buscador y sus grupos. «Otra app» y «Tu propio sistema» están siempre, también cuando no aparece lo que se busca.
 */
export function NewAction({ onPick }: { onPick: (key: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const gallery = useActionGallery(workspace.id);
    const [query, setQuery] = useState('');
    const [group, setGroup] = useState<Shown>('all');
    const text = (key: string) => ({ name: t(`actionGallery.cards.${key}.name`), does: t(`actionGallery.cards.${key}.does`), words: t(`actionGallery.cards.${key}.words`) });
    const cards = galleryCards(gallery.data ?? [], text, workspace.connections?.sheets === true);
    const found = filterCards(cards, query, group).filter((c) => c.group !== 'more');
    const more = cards.filter((c) => c.group === 'more');
    const sections = GROUPS.map((g) => ({ group: g, cards: found.filter((c) => c.group === g) })).filter((s) => s.cards.length > 0);
    return (
        <>
            <SheetHeader>
                <SheetTitle>{t('actionGallery.list.title')}</SheetTitle>
                <SheetDescription>{t('actionGallery.list.help')}</SheetDescription>
            </SheetHeader>
            <SheetBody className="igr:space-y-5">
                <div className="igr:space-y-3">
                    <div className="igr:relative">
                        <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                        <Input type="search" className="igr:pl-9" value={query} aria-label={t('actionGallery.list.search')} placeholder={t('actionGallery.list.searchPlaceholder')} onChange={(e) => setQuery(e.target.value)} />
                    </div>
                    <ChipGroup label={t('actionGallery.list.groups')} scroll>
                        {(['all', ...GROUPS] as const).map((g) => (
                            <Chip key={g} pressed={group === g} onClick={() => setGroup(g)}>
                                {t(`actionGallery.groups.${g}`)}
                            </Chip>
                        ))}
                    </ChipGroup>
                </div>
                <p className="igr:sr-only" aria-live="polite">
                    {query.trim() === '' && group === 'all' ? '' : t('actionGallery.list.count', { count: found.length })}
                </p>
                {sections.map((s) => (
                    <Section key={s.group} title={t(`actionGallery.groups.${s.group}`)} cards={s.cards} onPick={onPick} />
                ))}
                {gallery.isPending ? (
                    <div className="igr:space-y-2" aria-hidden>
                        <Skeleton className="igr:h-16 igr:rounded-xl" />
                        <Skeleton className="igr:h-16 igr:rounded-xl" />
                        <Skeleton className="igr:h-16 igr:rounded-xl" />
                    </div>
                ) : null}
                {blockedByError(gallery) ? <ErrorState error={gallery.error} onRetry={() => void gallery.refetch()} /> : null}
                {found.length === 0 && !gallery.isPending && !blockedByError(gallery) ? (
                    <p className="igr:rounded-xl igr:bg-muted/50 igr:px-4 igr:py-5 igr:text-center igr:text-support igr:text-muted-foreground">
                        {query.trim() === '' ? t('actionGallery.list.none') : t('actionGallery.list.noneFor', { text: query.trim() })}
                    </p>
                ) : null}
                <Section title={t('actionGallery.groups.more')} cards={more} onPick={onPick} />
            </SheetBody>
        </>
    );
}

function Section({ title, cards, onPick }: { title: string; cards: readonly GalleryCard[]; onPick: (key: string) => void }) {
    const id = useId();
    return (
        <section aria-labelledby={id} className="igr:space-y-2">
            <h3 id={id} className="igr:text-support igr:font-semibold igr:text-foreground">
                {title}
            </h3>
            <ul className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:shadow-xs">
                {cards.map((c) => (
                    <Row key={c.key} card={c} onPick={() => onPick(c.key)} />
                ))}
            </ul>
        </section>
    );
}

function Row({ card, onPick }: { card: GalleryCard; onPick: () => void }) {
    const id = useId();
    const { icon, tone } = galleryIcon(card.app?.icon ?? card.key);
    return (
        <li>
            <button
                type="button"
                onClick={onPick}
                aria-labelledby={`${id}-name`}
                aria-describedby={`${id}-does`}
                className="igr:group igr:flex igr:w-full igr:items-center igr:gap-3 igr:px-4 igr:py-3 igr:text-left igr:transition-colors igr:hover:bg-muted/50 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:focus-visible:ring-inset"
            >
                <IconTile icon={icon} tone={tone} className="igr:max-sm:self-start" />
                <span className="igr:min-w-0 igr:flex-1">
                    <span id={`${id}-name`} className="igr:block igr:font-medium igr:text-foreground">
                        {card.name}
                    </span>
                    <span id={`${id}-does`} className="igr:mt-0.5 igr:block igr:text-support igr:text-muted-foreground">
                        {card.does}
                    </span>
                </span>
                <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground igr:transition-transform igr:group-hover:translate-x-0.5" aria-hidden />
            </button>
        </li>
    );
}

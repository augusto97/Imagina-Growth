import { Car, Clock, Flag, Hand, Heart, Lightbulb, type LucideIcon, PawPrint, Search, ShoppingBag, Smile, Trophy, Utensils } from 'lucide-react';
import { type KeyboardEvent, memo, type MouseEvent, useDeferredValue, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Input } from '@/components/ui/input';
import { useMedia } from '@/hooks/useMedia';
import { useRadioGroup } from '@/hooks/useRadioGroup';
import { cn } from '@/lib/cn';
import { CATALOG, type Emoji, EMOJI_GROUPS, type EmojiGroup, missingVersions, named, recentEmojis, rememberEmoji, SALES_EMOJIS, savedTone, saveTone, searchEmojis, TONES, withTone } from './emojiCatalog';

type SectionKey = 'recent' | 'sales' | EmojiGroup;

const ICONS: Record<SectionKey, LucideIcon> = {
    recent: Clock,
    sales: ShoppingBag,
    smileys: Smile,
    people: Hand,
    nature: PawPrint,
    food: Utensils,
    travel: Car,
    activities: Trophy,
    objects: Lightbulb,
    symbols: Heart,
    flags: Flag,
};

const TONE_NAMES = ['none', 'light', 'mediumLight', 'medium', 'mediumDark', 'dark'] as const;

const COLUMNS = 8;
/** El alto de una fila y el del título, para que el navegador no pinte lo que no se ve sin que salte la barra. */
const ROW = 36;
const HEADING = 28;

/**
 * El catálogo completo de emojis del chat (0.80.0): los usados hace poco, los de vender y todos los de Unicode por
 * categorías, con buscador en español y tono de piel. Se baja la primera vez que se abre (`EmojiPicker` en `Composer`) y
 * sigue abierto al elegir, para poner varios.
 */
export function EmojiPanel({ onPick }: { onPick: (emoji: string) => void }) {
    const { t } = useTranslation();
    const touch = useMedia('(pointer: coarse)');
    const [query, setQuery] = useState('');
    const deferred = useDeferredValue(query);
    const [tone, setTone] = useState(savedTone);
    const [tones, setTones] = useState(false);
    // Los tonos y su botón se turnan el mismo lugar: el foco va del uno al otro en vez de perderse (0.84.0).
    const toneSpot = useRef<HTMLDivElement>(null);
    const focusTone = () => window.requestAnimationFrame(() => toneSpot.current?.querySelector<HTMLElement>('[aria-checked="true"], [data-tone-button]')?.focus());
    // Elegir cierra los tonos: la flecha solo mueve el foco.
    const toneGroup = useRadioGroup({
        value: tone,
        options: TONES.map((_, i) => i),
        follow: false,
        onChange: (i) => {
            setTone(i);
            saveTone(i);
            setTones(false);
            focusTone();
        },
    });
    const [hint, setHint] = useState<{ char: string; name: string } | null>(null);
    const scroller = useRef<HTMLDivElement>(null);
    const searchRef = useRef<HTMLInputElement>(null);

    const sections = useMemo(() => {
        const missing = missingVersions();
        const shown = (e: Emoji) => !missing.has(e.version);
        const list: { key: SectionKey; emojis: Emoji[] }[] = [
            // Los de hace poco no se mueven mientras está abierto: el siguiente clic caería en otro.
            { key: 'recent', emojis: named(recentEmojis()) },
            { key: 'sales', emojis: named(SALES_EMOJIS) },
            ...EMOJI_GROUPS.map((key) => ({ key, emojis: CATALOG[key].filter(shown) })),
        ];
        return { list: list.filter((s) => s.emojis.length > 0), shown };
    }, []);
    const [active, setActive] = useState<SectionKey>(() => sections.list[0]?.key ?? 'sales');
    const found = useMemo(() => (deferred.trim() === '' ? null : searchEmojis(deferred, sections.shown)), [deferred, sections]);

    useEffect(() => {
        // Con el dedo no: abriría el teclado encima de los emojis.
        if (touch) return;
        const frame = window.requestAnimationFrame(() => searchRef.current?.focus());
        return () => window.cancelAnimationFrame(frame);
    }, [touch]);

    const pick = (char: string) => {
        rememberEmoji(char);
        onPick(char);
    };
    const at = (e: { target: EventTarget }) => (e.target instanceof Element ? e.target.closest<HTMLButtonElement>('button[data-emoji]') : null);
    const onClick = (e: MouseEvent) => {
        const char = at(e)?.dataset.emoji;
        if (char !== undefined) pick(char);
    };
    const show = (e: { target: EventTarget }) => {
        const button = at(e);
        if (button?.dataset.emoji !== undefined) setHint({ char: button.dataset.emoji, name: button.getAttribute('aria-label') ?? '' });
    };
    const buttons = () => Array.from(scroller.current?.querySelectorAll<HTMLButtonElement>('button[data-emoji]') ?? []);
    const onKeyDown = (e: KeyboardEvent) => {
        const step = { ArrowRight: 1, ArrowLeft: -1, ArrowDown: COLUMNS, ArrowUp: -COLUMNS }[e.key];
        if (step === undefined) return;
        const all = buttons();
        const index = all.indexOf(e.target as HTMLButtonElement);
        e.preventDefault();
        if (index + step < 0) searchRef.current?.focus();
        else all[Math.min(index + step, all.length - 1)]?.focus();
    };
    const go = (key: SectionKey) => {
        setQuery('');
        setActive(key);
        window.requestAnimationFrame(() => {
            const box = scroller.current;
            const section = box?.querySelector<HTMLElement>(`[data-section="${key}"]`);
            if (box && section) box.scrollTop = section.offsetTop - box.offsetTop;
        });
    };
    const onScroll = () => {
        const box = scroller.current;
        if (!box || found !== null) return;
        const top = box.scrollTop + box.offsetTop + HEADING;
        const current = Array.from(box.querySelectorAll<HTMLElement>('[data-section]')).filter((s) => s.offsetTop <= top).at(-1)?.dataset.section;
        if (current !== undefined) setActive(current as SectionKey);
    };

    return (
        <div className="igr:relative igr:flex igr:flex-col">
            <div className="igr:relative igr:mb-1.5">
                <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                <Input
                    ref={searchRef}
                    value={query}
                    onChange={(e) => {
                        setQuery(e.target.value);
                        if (scroller.current) scroller.current.scrollTop = 0;
                    }}
                    onKeyDown={(e) => {
                        if (e.key === 'ArrowDown') {
                            e.preventDefault();
                            buttons()[0]?.focus();
                        }
                        const first = found?.[0];
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            if (first !== undefined) pick(withTone(first, tone));
                        }
                    }}
                    className="igr:h-8 igr:pl-8"
                    placeholder={t('inbox.emoji.search')}
                    aria-label={t('inbox.emoji.search')}
                />
            </div>
            <div role="toolbar" aria-label={t('inbox.emoji.categories')} className="igr:mb-1 igr:flex igr:justify-between igr:border-b igr:pb-1">
                {sections.list.map(({ key }) => {
                    const Icon = ICONS[key];
                    const on = found === null && active === key;
                    return (
                        <button
                            key={key}
                            type="button"
                            onClick={() => go(key)}
                            title={t(`inbox.emoji.groups.${key}`)}
                            aria-label={t(`inbox.emoji.groups.${key}`)}
                            aria-pressed={on}
                            className={cn(
                                'igr:flex igr:size-7 igr:items-center igr:justify-center igr:rounded-md igr:outline-none igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                on ? 'igr:bg-brand-soft igr:text-brand-soft-foreground' : 'igr:text-muted-foreground',
                            )}
                        >
                            <Icon className="igr:size-4" aria-hidden />
                        </button>
                    );
                })}
            </div>
            <div
                ref={scroller}
                onClick={onClick}
                onKeyDown={onKeyDown}
                onPointerOver={show}
                onFocus={show}
                onScroll={onScroll}
                className="igr:h-64 igr:max-h-[45dvh] igr:overflow-y-auto igr:overscroll-contain"
            >
                {found === null ? (
                    sections.list.map((s) => <Section key={s.key} name={s.key} title={t(`inbox.emoji.groups.${s.key}`)} emojis={s.emojis} tone={tone} />)
                ) : found.length > 0 ? (
                    <Grid emojis={found} tone={tone} />
                ) : (
                    <p className="igr:px-2 igr:py-8 igr:text-center igr:text-support igr:text-muted-foreground">{t('inbox.emoji.none')}</p>
                )}
            </div>
            <div ref={toneSpot} className="igr:mt-1 igr:flex igr:h-9 igr:items-center igr:justify-between igr:gap-2 igr:border-t igr:pt-1">
                {tones ? (
                    <div {...toneGroup.group} aria-label={t('inbox.emoji.tone')} className="igr:flex igr:gap-0.5">
                        {TONES.map((modifier, i) => (
                            <button
                                key={modifier}
                                {...toneGroup.option(i)}
                                aria-label={t(`inbox.emoji.tones.${TONE_NAMES[i] ?? 'none'}`)}
                                title={t(`inbox.emoji.tones.${TONE_NAMES[i] ?? 'none'}`)}
                                className={cn('igr:flex igr:size-8 igr:items-center igr:justify-center igr:rounded-md igr:text-lg igr:outline-none igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring', tone === i && 'igr:bg-accent')}
                            >
                                {`✋${modifier}`}
                            </button>
                        ))}
                    </div>
                ) : (
                    <>
                        <p className="igr:flex igr:min-w-0 igr:items-center igr:gap-2 igr:px-1 igr:text-caption igr:text-muted-foreground" aria-hidden>
                            {hint ? (
                                <>
                                    <span className="igr:text-lg">{hint.char}</span>
                                    <span className="igr:truncate">{hint.name}</span>
                                </>
                            ) : null}
                        </p>
                        <button
                            type="button"
                            data-tone-button
                            onClick={() => {
                                setTones(true);
                                focusTone();
                            }}
                            title={t('inbox.emoji.tone')}
                            aria-label={t('inbox.emoji.tone')}
                            className="igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-md igr:text-lg igr:outline-none igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                        >
                            {`✋${TONES[tone] ?? ''}`}
                        </button>
                    </>
                )}
            </div>
        </div>
    );
}

const Section = memo(function Section({ name, title, emojis, tone }: { name: SectionKey; title: string; emojis: Emoji[]; tone: number }) {
    return (
        <section data-section={name} aria-label={title} style={{ contentVisibility: 'auto', containIntrinsicSize: `auto ${HEADING + Math.ceil(emojis.length / COLUMNS) * ROW}px` }}>
            <p className="igr:flex igr:h-7 igr:items-center igr:px-1 igr:text-caption igr:font-medium igr:text-muted-foreground">{title}</p>
            <Grid emojis={emojis} tone={tone} />
        </section>
    );
});

function Grid({ emojis, tone }: { emojis: Emoji[]; tone: number }) {
    return (
        <div className="igr:grid igr:grid-cols-8">
            {emojis.map((e) => (
                <button
                    key={e.char}
                    type="button"
                    tabIndex={-1}
                    data-emoji={withTone(e, tone)}
                    aria-label={e.name}
                    title={e.name}
                    className="igr:flex igr:h-9 igr:items-center igr:justify-center igr:rounded-md igr:text-xl igr:leading-none igr:outline-none igr:hover:bg-accent igr:focus-visible:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                >
                    {withTone(e, tone)}
                </button>
            ))}
        </div>
    );
}

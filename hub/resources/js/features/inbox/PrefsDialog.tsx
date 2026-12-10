import { Bell, BellRing, Check, Mail, RotateCcw, Volume2 } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { SegmentedControl } from '@/components/ui/segmented';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { cn } from '@/lib/cn';
import { useNoticeCenter } from '@/features/notices/model';
import { BUBBLES, type ChatPrefs, clampFontSize, FONT_SIZE, LINE_HEIGHTS, MESSAGE_SPACINGS, messageTextStyle, SPACING_CLASS, WALLPAPERS } from './lib';
import { useChatPrefs } from './prefs';
import { playChime, unlockSound } from './sound';
import { usePush } from './usePush';

export type PrefsTab = 'alerts' | 'look';

/** Clases del fondo del chat y de las burbujas del equipo según la preferencia (app.css, «Bandeja 0.9.0»). */
export const WALLPAPER_CLASS: Record<ChatPrefs['wallpaper'], string> = {
    plain: 'igr-chat-bg-plain',
    dots: 'igr-chat-bg-dots',
    grid: 'igr-chat-bg-grid',
    lines: 'igr-chat-bg-lines',
    warm: 'igr-chat-bg-warm',
};
export const BUBBLE_CLASS: Record<ChatPrefs['bubble'], string> = {
    brand: 'igr-bubble-brand',
    green: 'igr-bubble-green',
    blue: 'igr-bubble-blue',
    neutral: 'igr-bubble-neutral',
};

/**
 * «Avisos y apariencia» de la bandeja (0.9.0), por navegador: cómo te enteras de un mensaje (sonido, aviso del sistema,
 * número en la pestaña, push con la app cerrada y, en «Mis avisos», correo o WhatsApp) y cómo se ve el chat (fondo,
 * color de las burbujas, tamaño de la letra, interlineado y espacio entre mensajes —0.25.1— y Enter para enviar).
 */
export function PrefsDialog({ open, onOpenChange, initialTab = 'alerts' }: { open: boolean; onOpenChange: (open: boolean) => void; initialTab?: PrefsTab }) {
    const { t } = useTranslation();
    const [tab, setTab] = useState<PrefsTab>(initialTab);
    const [seenOpen, setSeenOpen] = useState(open);
    // Al abrirse otra vez, empieza en la pestaña que pidió quien lo abrió.
    if (open !== seenOpen) {
        setSeenOpen(open);
        if (open) setTab(initialTab);
    }
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-h-[90dvh] igr:overflow-y-auto igr:sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('inbox.prefs.title')}</DialogTitle>
                    <DialogDescription>{t('inbox.prefs.description')}</DialogDescription>
                </DialogHeader>
                <Tabs value={tab} onValueChange={(v) => setTab(v === 'look' ? 'look' : 'alerts')}>
                    <TabsList>
                        <TabsTrigger value="alerts">{t('inbox.prefs.tabs.alerts')}</TabsTrigger>
                        <TabsTrigger value="look">{t('inbox.prefs.tabs.look')}</TabsTrigger>
                    </TabsList>
                    <TabsContent value="alerts" className="igr:pt-4">
                        <AlertsPrefs onOpenNotices={() => onOpenChange(false)} />
                    </TabsContent>
                    <TabsContent value="look" className="igr:pt-4">
                        <LookPrefs />
                    </TabsContent>
                </Tabs>
            </DialogContent>
        </Dialog>
    );
}

function AlertsPrefs({ onOpenNotices }: { onOpenNotices: () => void }) {
    const { t } = useTranslation();
    const prefs = useChatPrefs();
    const push = usePush();
    const openPreferences = useNoticeCenter((s) => s.openPreferences);
    const supported = typeof Notification !== 'undefined';
    const [permission, setPermission] = useState<NotificationPermission | 'unsupported'>(supported ? Notification.permission : 'unsupported');
    const ask = async () => {
        if (!supported) return;
        const result = await Notification.requestPermission();
        setPermission(result);
        if (result === 'granted') prefs.set({ desktop: true });
    };

    return (
        <div className="igr:space-y-4">
            <Row
                icon={Volume2}
                title={t('inbox.prefs.sound')}
                help={t('inbox.prefs.soundHelp')}
                control={<Switch checked={prefs.sound} onCheckedChange={(sound) => prefs.set({ sound })} aria-label={t('inbox.prefs.sound')} />}
            >
                <Button
                    size="sm"
                    variant="ghost"
                    className="igr:h-7 igr:px-2"
                    onClick={() => {
                        unlockSound();
                        playChime('message');
                    }}
                >
                    {t('inbox.prefs.soundTest')}
                </Button>
                <Button
                    size="sm"
                    variant="ghost"
                    className="igr:h-7 igr:px-2"
                    onClick={() => {
                        unlockSound();
                        playChime('handoff');
                    }}
                >
                    {t('inbox.prefs.soundTestHandoff')}
                </Button>
            </Row>
            <Row
                icon={Bell}
                title={t('inbox.prefs.desktop')}
                help={permission === 'denied' ? t('inbox.prefs.desktopDenied') : permission === 'unsupported' ? t('inbox.prefs.desktopUnsupported') : t('inbox.prefs.desktopHelp')}
                control={
                    permission === 'granted' ? (
                        <Switch checked={prefs.desktop} onCheckedChange={(desktop) => prefs.set({ desktop })} aria-label={t('inbox.prefs.desktop')} />
                    ) : permission === 'default' ? (
                        <Button size="sm" variant="outline" onClick={() => void ask()}>
                            {t('inbox.prefs.desktopAllow')}
                        </Button>
                    ) : null
                }
            />
            <Row
                icon={BellRing}
                title={t('inbox.prefs.push')}
                help={push.available ? t('inbox.prefs.pushHelp') : t('inbox.settings.pushUnavailable')}
                control={
                    push.active ? (
                        <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-xs igr:font-medium igr:text-success">
                            <Check className="igr:size-3.5" aria-hidden />
                            {t('inbox.prefs.pushActive')}
                        </span>
                    ) : (
                        <Button size="sm" variant="outline" disabled={!push.available} loading={push.pending} onClick={() => void push.enable()}>
                            {t('inbox.settings.pushEnable')}
                        </Button>
                    )
                }
            />
            <Row
                icon={Bell}
                title={t('inbox.prefs.titleCount')}
                help={t('inbox.prefs.titleCountHelp')}
                control={<Switch checked={prefs.titleCount} onCheckedChange={(titleCount) => prefs.set({ titleCount })} aria-label={t('inbox.prefs.titleCount')} />}
            />
            <div className="igr:flex igr:items-start igr:gap-3 igr:rounded-xl igr:border igr:bg-muted/40 igr:p-3">
                <Mail className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:text-support igr:font-medium">{t('inbox.prefs.moreChannels')}</p>
                    <p className="igr:text-xs igr:text-muted-foreground">{t('inbox.prefs.moreChannelsHelp')}</p>
                </div>
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => {
                        onOpenNotices();
                        openPreferences();
                    }}
                >
                    {t('inbox.prefs.openMyNotices')}
                </Button>
            </div>
        </div>
    );
}

function LookPrefs() {
    const { t } = useTranslation();
    const prefs = useChatPrefs();
    return (
        <div className="igr:space-y-5">
            <ChatPreview />
            <fieldset className="igr:space-y-2">
                <legend className="igr:text-support igr:font-medium">{t('inbox.prefs.wallpaper')}</legend>
                <div className="igr:flex igr:flex-wrap igr:gap-2" role="radiogroup" aria-label={t('inbox.prefs.wallpaper')}>
                    {WALLPAPERS.map((w) => (
                        <Swatch key={w} selected={prefs.wallpaper === w} onSelect={() => prefs.set({ wallpaper: w })} label={t(`inbox.prefs.wallpapers.${w}`)} className={WALLPAPER_CLASS[w]} />
                    ))}
                </div>
            </fieldset>
            <fieldset className="igr:space-y-2">
                <legend className="igr:text-support igr:font-medium">{t('inbox.prefs.bubble')}</legend>
                <div className="igr:flex igr:flex-wrap igr:gap-2" role="radiogroup" aria-label={t('inbox.prefs.bubble')}>
                    {BUBBLES.map((b) => (
                        <Swatch key={b} selected={prefs.bubble === b} onSelect={() => prefs.set({ bubble: b })} label={t(`inbox.prefs.bubbles.${b}`)} className={BUBBLE_CLASS[b]} />
                    ))}
                </div>
            </fieldset>
            <FontSizeControl value={prefs.fontSize} onChange={(fontSize) => prefs.set({ fontSize })} />
            <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                <div className="igr:min-w-0 igr:space-y-2">
                    <p className="igr:text-support igr:font-medium">{t('inbox.prefs.lineHeight')}</p>
                    <SegmentedControl
                        label={t('inbox.prefs.lineHeight')}
                        value={prefs.lineHeight}
                        onChange={(lineHeight) => prefs.set({ lineHeight })}
                        options={LINE_HEIGHTS.map((v) => ({ value: v, label: t(`inbox.prefs.lineHeights.${v}`) }))}
                    />
                </div>
                <div className="igr:min-w-0 igr:space-y-2">
                    <p className="igr:text-support igr:font-medium">{t('inbox.prefs.spacing')}</p>
                    <SegmentedControl
                        label={t('inbox.prefs.spacing')}
                        value={prefs.spacing}
                        onChange={(spacing) => prefs.set({ spacing })}
                        options={MESSAGE_SPACINGS.map((v) => ({ value: v, label: t(`inbox.prefs.spacings.${v}`) }))}
                    />
                </div>
            </div>
            <Switch
                checked={prefs.enterSends}
                onCheckedChange={(enterSends) => prefs.set({ enterSends })}
                label={t('inbox.prefs.enterSends')}
                description={prefs.enterSends ? t('inbox.prefs.enterSendsOn') : t('inbox.prefs.enterSendsOff')}
            />
            <Button size="sm" variant="ghost" onClick={() => prefs.reset()}>
                <RotateCcw aria-hidden />
                {t('inbox.prefs.reset')}
            </Button>
        </div>
    );
}

/**
 * El tamaño de la letra de los mensajes (0.25.1): de 12 a 18 px, de a uno, con una barra y los botones «A» a los lados
 * (en el celular es más fácil tocar que arrastrar).
 */
function FontSizeControl({ value, onChange }: { value: number; onChange: (value: number) => void }) {
    const { t } = useTranslation();
    const set = (next: number) => onChange(clampFontSize(next, value));
    return (
        <div className="igr:space-y-2">
            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                <label htmlFor="inbox-font-size" className="igr:text-support igr:font-medium">
                    {t('inbox.prefs.fontSize')}
                </label>
                <span className="igr:text-xs igr:text-muted-foreground igr:tabular-nums">{t('inbox.prefs.fontSizeValue', { size: value })}</span>
            </div>
            <div className="igr:flex igr:items-center igr:gap-3">
                <Button size="icon" variant="outline" className="igr:size-8 igr:shrink-0" onClick={() => set(value - 1)} disabled={value <= FONT_SIZE.min} aria-label={t('inbox.prefs.smaller')}>
                    <span className="igr:text-xs igr:font-semibold" aria-hidden>
                        A
                    </span>
                </Button>
                <input
                    id="inbox-font-size"
                    type="range"
                    min={FONT_SIZE.min}
                    max={FONT_SIZE.max}
                    step={1}
                    value={value}
                    onChange={(e) => set(Number(e.target.value))}
                    aria-valuetext={t('inbox.prefs.fontSizeValue', { size: value })}
                    className="igr:h-1.5 igr:min-w-0 igr:flex-1 igr:cursor-pointer igr:accent-primary"
                />
                <Button size="icon" variant="outline" className="igr:size-8 igr:shrink-0" onClick={() => set(value + 1)} disabled={value >= FONT_SIZE.max} aria-label={t('inbox.prefs.bigger')}>
                    <span className="igr:text-base igr:font-semibold" aria-hidden>
                        A
                    </span>
                </Button>
            </div>
        </div>
    );
}

/** Así se ve el chat con lo elegido: dos mensajes del cliente seguidos y la respuesta de tu equipo. */
function ChatPreview() {
    const { t } = useTranslation();
    const prefs = useChatPrefs();
    const text = messageTextStyle(prefs);
    const spacing = SPACING_CLASS[prefs.spacing];
    return (
        <div className={cn('igr:flex igr:flex-col igr:rounded-xl igr:border igr:p-3', spacing.list, WALLPAPER_CLASS[prefs.wallpaper])} aria-hidden>
            <div className="igr:flex">
                <p style={text} className={cn('igr:max-w-[80%] igr:rounded-2xl igr:rounded-bl-md igr:border igr:bg-card igr:shadow-xs', spacing.bubble)}>
                    {t('inbox.prefs.previewIn')}
                </p>
            </div>
            <div className="igr:flex">
                <p style={text} className={cn('igr:max-w-[80%] igr:rounded-2xl igr:rounded-bl-md igr:border igr:bg-card igr:shadow-xs', spacing.bubble)}>
                    {t('inbox.prefs.previewIn2')}
                </p>
            </div>
            <div className={cn('igr:flex igr:justify-end', spacing.author)}>
                <p style={text} className={cn('igr:max-w-[80%] igr:rounded-2xl igr:rounded-br-md igr:shadow-xs', spacing.bubble, BUBBLE_CLASS[prefs.bubble])}>
                    {t('inbox.prefs.previewOut')}
                </p>
            </div>
        </div>
    );
}

function Swatch({ selected, onSelect, label, className }: { selected: boolean; onSelect: () => void; label: string; className: string }) {
    return (
        <button
            type="button"
            role="radio"
            aria-checked={selected}
            onClick={onSelect}
            className={cn(
                'igr:flex igr:flex-col igr:items-center igr:gap-1 igr:rounded-lg igr:p-1 igr:text-[11px] igr:text-muted-foreground igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                selected && 'igr:text-foreground',
            )}
        >
            <span className={cn('igr:flex igr:size-11 igr:items-center igr:justify-center igr:rounded-lg igr:border igr:shadow-xs', className, selected && 'igr:ring-2 igr:ring-primary igr:ring-offset-2 igr:ring-offset-background')}>
                {selected ? <Check className="igr:size-4 igr:opacity-70" aria-hidden /> : null}
            </span>
            {label}
        </button>
    );
}

function Row({
    icon: Icon,
    title,
    help,
    control,
    children,
}: {
    icon: typeof Bell;
    title: string;
    help: string;
    control?: ReactNode;
    children?: ReactNode;
}) {
    return (
        <div className="igr:flex igr:items-start igr:gap-3">
            <span className="igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-muted igr:text-muted-foreground">
                <Icon className="igr:size-4" aria-hidden />
            </span>
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:text-support igr:font-medium">{title}</p>
                <p className="igr:text-xs igr:text-muted-foreground">{help}</p>
                {children ? <div className="igr:mt-1 igr:flex igr:flex-wrap igr:gap-1">{children}</div> : null}
            </div>
            {control ? <div className="igr:shrink-0">{control}</div> : null}
        </div>
    );
}

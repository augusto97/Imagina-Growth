import { Bot, Check, ChevronDown } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Card } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { SegmentedControl } from '@/components/ui/segmented';
import { Switch } from '@/components/ui/switch';
import { TOUCH_LINE } from '@/components/ui/touch';
import { ChannelIcon } from '@/features/inbox/ChannelIcon';
import type { InboxChannel } from '@/features/inbox/types';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { cn } from '@/lib/cn';
import { attentionSummary } from './logic';
import type { AgentSettings, AgentSettingsResponse } from './types';

/*
 * Lo de arriba del agente (0.84.0): quién es, qué está haciendo, por dónde responde, cómo trabaja y si está prendido. Es la misma
 * pieza en todas las secciones y cada cosa se dice una vez.
 */

/** «Responde solo» o «Te sugiere respuestas». Apagado (`off`) no es una forma de trabajar: para eso está el interruptor. */
export type AgentMode = 'auto' | 'assist';
const MODES: readonly AgentMode[] = ['auto', 'assist'];

/** Lo que puede cambiar quien administra la bandeja: prenderlo y cómo trabaja. */
export interface IdentityControls {
    onToggle: (on: boolean) => void;
    onMode: (mode: AgentMode) => void;
}

/**
 * La identidad del agente. En el celular cabe en una línea: su nombre, cómo trabaja (se cambia tocándolo) y el interruptor. Sin
 * `controls` (quien no administra la bandeja) solo dice cómo está. `children`: lo que lleva debajo en «Resumen». `choosing`: cómo
 * trabaja se está eligiendo ahí (la primera vez, `ModeChoice`) y no se repite arriba.
 */
export function AgentIdentity({ s, data, controls, choosing = false, children }: { s: AgentSettings; data: AgentSettingsResponse; controls?: IdentityControls; choosing?: boolean; children?: ReactNode }) {
    const { t } = useTranslation();
    const phone = useMedia(PHONE_QUERY);
    const on = s.enabled && s.default_mode !== 'off';
    // Prendido pero sin IA no responde (0.26.1): no se muestra como «Responde al instante».
    const live = on && data.ai_available;
    const mode: AgentMode = s.default_mode === 'assist' ? 'assist' : 'auto';
    const channels = (data.channels ?? []) as InboxChannel[];
    const state = !on ? t('agent.identity.off') : !live ? t('agent.identity.noAi') : mode === 'assist' ? t('agent.attention.summary.assist') : attentionSummary(t, data.live?.attention ?? s.attention);
    return (
        <Card role="region" aria-label={t('agent.identity.label')} className="igr:overflow-hidden">
            <div className="igr:flex igr:items-center igr:gap-3 igr:px-4 igr:py-3">
                <AgentFace avatar={s.avatar} tone={live ? 'live' : on ? 'stuck' : 'off'} />
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:flex igr:items-center igr:gap-2">
                        <span className="igr:min-w-0 igr:truncate igr:text-body igr:font-semibold">{s.persona_name?.trim() || t('agent.page.eyebrow')}</span>
                        {on && channels.length > 0 ? (
                            <span className="igr:flex igr:shrink-0 igr:items-center igr:gap-1 igr:max-sm:hidden">
                                <span className="igr:sr-only">{t('agent.identity.channels')}</span>
                                {channels.map((c) => (
                                    <ChannelIcon key={c} channel={c} />
                                ))}
                            </span>
                        ) : null}
                    </p>
                    {controls && on && phone && !choosing ? (
                        <ModeMenu mode={mode} onChange={controls.onMode} />
                    ) : (
                        <p className="igr:text-support igr:text-muted-foreground">
                            {state}
                            {controls ? null : ` ${t('agent.identity.askAdmin')}`}
                        </p>
                    )}
                </div>
                {controls && on && !phone && !choosing ? (
                    <SegmentedControl label={t('agent.page.modeTitle')} value={mode} onChange={controls.onMode} options={MODES.map((m) => ({ value: m, label: t(`agent.page.mode.${m}`) }))} />
                ) : null}
                {controls ? <Switch checked={on} onCheckedChange={controls.onToggle} aria-label={t('agent.page.enable')} /> : null}
            </div>
            {children}
        </Card>
    );
}

/** Su cara (el emoji que eligió el negocio, o el robot) con un punto que dice cómo está; el estado va también escrito al lado. */
function AgentFace({ avatar, tone }: { avatar: string | null; tone: 'live' | 'stuck' | 'off' }) {
    return (
        <span className="igr:relative igr:shrink-0" aria-hidden>
            <span className={cn('igr:flex igr:size-10 igr:items-center igr:justify-center igr:rounded-lg igr:text-xl', tone === 'off' ? 'igr:bg-muted igr:text-muted-foreground' : 'igr:bg-ai-soft igr:text-ai-icon')}>
                {avatar?.trim() || <Bot className="igr:size-5" />}
            </span>
            <span
                className={cn(
                    'igr:absolute igr:-right-0.5 igr:-bottom-0.5 igr:size-3 igr:rounded-full igr:ring-2 igr:ring-card',
                    tone === 'live' ? 'igr:bg-success-icon' : tone === 'stuck' ? 'igr:bg-warning-icon' : 'igr:bg-input-strong',
                )}
            />
        </span>
    );
}

/** En el celular, cómo trabaja va debajo del nombre y se cambia tocándolo: cada opción dice qué significa. */
function ModeMenu({ mode, onChange }: { mode: AgentMode; onChange: (mode: AgentMode) => void }) {
    const { t } = useTranslation();
    const label = t(`agent.page.mode.${mode}`);
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button
                    type="button"
                    aria-label={t('agent.identity.mode', { mode: label })}
                    className={cn('igr:flex igr:max-w-full igr:items-center igr:gap-1 igr:rounded-sm igr:text-support igr:text-muted-foreground igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring', TOUCH_LINE)}
                >
                    <span className="igr:truncate">{label}</span>
                    <ChevronDown className="igr:size-3.5 igr:shrink-0" aria-hidden />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="igr:w-72">
                {MODES.map((m) => (
                    <DropdownMenuItem key={m} role="menuitemradio" aria-checked={m === mode} onSelect={() => onChange(m)} className="igr:items-start igr:py-2">
                        <span className="igr:min-w-0 igr:flex-1">
                            <span className="igr:block igr:font-medium">{t(`agent.page.mode.${m}`)}</span>
                            <span className="igr:block igr:text-caption igr:text-muted-foreground">{t(`agent.page.modeHelp.${m}`)}</span>
                        </span>
                        {m === mode ? <Check className="igr:mt-0.5" aria-hidden /> : null}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** La primera vez se elige cómo trabaja antes de prenderlo, con lo que significa cada opción a la vista. */
export function ModeChoice({ mode, onMode }: { mode: AgentMode; onMode: (mode: AgentMode) => void }) {
    const { t } = useTranslation();
    return (
        <fieldset className="igr:mt-4">
            <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('agent.page.modeTitle')}</legend>
            <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                {MODES.map((m) => (
                    <ChoiceCard key={m} name="agent-mode" size="sm" value={m} checked={mode === m} onChange={() => onMode(m)} title={t(`agent.page.mode.${m}`)} description={t(`agent.page.modeHelp.${m}`)} />
                ))}
            </div>
        </fieldset>
    );
}

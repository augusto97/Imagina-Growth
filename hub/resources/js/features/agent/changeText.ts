import type { TFunction } from 'i18next';
import { formatNumber } from '@/lib/format';
import { type AgentLookup, agentChangeText } from './agents';
import { waitLabel } from './followUp';
import { saleChoice } from './logic';
import { chargesChangeText } from './charges';
import { mailChangeLine } from './mail';
import { organizeChangeText } from './organize';
import { changeText } from './procedures';
import { REVIEW_TOPICS } from './types';

/*
 * «Ver cambios» en las palabras de la pantalla (0.77.0): cada opción con el nombre que tiene en «Cómo atiende» y su valor
 * como se lee ahí, no con la clave con la que se guarda. Lo usan «Ver cambios» y el historial.
 */

type Rec = Record<string, unknown>;

const isRec = (v: unknown): v is Rec => typeof v === 'object' && v !== null && !Array.isArray(v);

/** Las líneas de un grupo: `[qué opción, cómo queda]`; null, no se dice (va dentro de otra). */
type Line = [label: string, value: string] | null;

const LINES: Record<string, (t: TFunction, key: string, v: unknown, all: Rec) => Line> = {
    mail: mailChangeLine,
    personality: (t, key, v) => {
        const p = 'agent.studio.personality';
        if (key === 'style') return [t(`${p}.styleTitle`), t(`${p}.styles.${String(v)}`)];
        if (key === 'address') return [t(`${p}.address`), t(`${p}.addresses.${String(v)}`)];
        if (key === 'emojis') return [t(`${p}.emojis`), t(`${p}.emojiLevels.${String(v)}`)];
        if (key === 'length') return [t(`${p}.length`), t(`${p}.lengths.${String(v)}`)];
        return [t(`${p}.greeting`), text(t, v)];
    },
    attention: (t, key, v) => {
        const a = 'agent.attention';
        if (key === 'when') return [t(`${a}.title`), t(`${a}.when.${String(v)}`)];
        if (key === 'wait_minutes') return [t(`${a}.waitLabel`), t(`${a}.minutes`, { count: Number(v) })];
        if (key === 'instant_out_of_hours') return [t(`${a}.instantOutOfHours`), yesNo(t, v)];
        if (key === 'who') return [t(`${a}.whoTitle`), t(`${a}.who.${String(v)}`)];
        return [t('agent.publish.values.resume'), v === null ? t(`${a}.resumeOnClose`) : t(`${a}.resumeAfter`, { count: Number(v) })];
    },
    handoff_rules: (t, key, v, all) => {
        const n = 'agent.notify';
        // Son dos claves y una sola decisión: se dice una vez, con «Te avisa», «Te pasa el chat» o «Sigue sola».
        if (key === 'on_sale') return [t(`${n}.sale`), t(`${n}.choices.${saleChoice({ on_sale: v === true, notify_sale: all.notify_sale !== false })}`)];
        if (key === 'notify_sale') return null;
        if (key === 'on_booking') return [t(`${n}.booking`), t(v === true ? `${n}.bookingHandoff` : `${n}.bookingAlone`)];
        if (key === 'unreadable_media') return [t(`${n}.media`), t(`${n}.mediaChoices.${v === 'handoff' ? 'handoff' : 'ask'}`)];
        // Cuando no sabe algo (0.87.0): si pasa el chat, no hay respuesta que esperar.
        if (key === 'unknown_answer') return [t(`${n}.unknown`), t(`${n}.unknownChoices.${v === 'handoff' ? 'handoff' : 'ask_team'}`)];
        if (key === 'team_wait_minutes') return all.unknown_answer === 'handoff' ? null : [t(`${n}.unknownWait`), t(`${n}.unknownWaits.${String(v)}`)];
        if (key === 'intents') return [t('agent.settings.complaints'), yesNo(t, Array.isArray(v) && v.includes('complaint'))];
        return [t('agent.settings.keywords'), text(t, v)];
    },
    skills: (t, key, v) => [key === 'actions' ? t('agent.studio.parts.atiende.acciones') : t(`agent.studio.skills.items.${key}.title`), onOff(t, v)],
    follow_up: (t, key, v) => {
        const f = 'agent.studio.followUp';
        if (key === 'enabled') return [t(`${f}.enable`), onOff(t, v)];
        if (key === 'steps') {
            const steps = Array.isArray(v) ? v.map((h) => waitLabel(Number(h))) : [];
            return [t(`${f}.stepsTitle`), steps.map((w) => t(w.key, { count: w.count })).join(', ')];
        }
        return [t(`${f}.options.${key}.label`), onOff(t, v)];
    },
    discount_rules: (t, key, v) => {
        if (key === 'enabled') return [t('agent.settings.discountEnabled'), yesNo(t, v)];
        if (key === 'coupon_code') return [t('agent.settings.couponCode'), text(t, v)];
        if (key === 'min_subtotal') return [t('agent.settings.minSubtotal'), v === null || v === '' ? t('agent.publish.empty') : formatNumber(Number(v))];
        return [t('agent.settings.discountText'), text(t, v)];
    },
    review: (t, key, v) => {
        const r = 'agent.reviewer';
        if (key === 'enabled') return [t(`${r}.enabled`), onOff(t, v)];
        if (key === 'topics') {
            const on = isRec(v) ? REVIEW_TOPICS.filter((topic) => v[topic] === true).map((topic) => t(`${r}.topics.${topic}.title`)) : [];
            return [t(`${r}.topicsTitle`), text(t, on)];
        }
        if (key === 'custom') return [t(`${r}.customTitle`), text(t, Array.isArray(v) ? v.filter(isRec).map((c) => changeText(c.title)) : [])];
        if (key === 'timeout_minutes') return [t(`${r}.timeout`), t(`${r}.minutes`, { count: Number(v) })];
        if (key === 'on_timeout') return [t(`${r}.onTimeout`), t(v === 'send' ? `${r}.onTimeoutSend` : `${r}.onTimeoutHandoff`)];
        if (key === 'hold_message') return [t(`${r}.hold`), yesNo(t, v)];
        return [t(`${r}.holdText`), typeof v === 'string' && v !== '' ? v : t(`${r}.holdDefault`)];
    },
};

const yesNo = (t: TFunction, v: unknown): string => t(v === true ? 'agent.publish.values.yes' : 'agent.publish.values.no');
const onOff = (t: TFunction, v: unknown): string => t(v === true ? 'agent.studio.on' : 'agent.studio.off');
const text = (t: TFunction, v: unknown): string => changeText(v) || t('agent.publish.empty');

/** Una parte de «Cómo atiende» (lo de antes o lo de después), una opción por línea. */
export function settingChangeText(t: TFunction, field: string, value: unknown, fields?: string[]): string {
    if (field === 'organize') return organizeChangeText(t, value);
    if (field === 'charges') return chargesChangeText(t, value);
    const line = LINES[field];
    if (!line || !isRec(value)) return changeText(value, fields);
    return Object.entries(value)
        .filter(([k]) => !fields || fields.length === 0 || fields.includes(k))
        .map(([k, v]) => line(t, k, v, value))
        .filter((l): l is [string, string] => l !== null)
        .map(([label, v]) => `${label}: ${v}`)
        .join('\n');
}

/** Un lado de un cambio («Antes» o «Después»), del tipo que sea. */
export function changeSideText(t: TFunction, change: { kind: string; key: string; fields?: string[] }, value: unknown, lookup: AgentLookup): string {
    return change.kind === 'setting' ? settingChangeText(t, change.key, value, change.fields) : agentChangeText(t, change.kind, value, change.fields, lookup);
}

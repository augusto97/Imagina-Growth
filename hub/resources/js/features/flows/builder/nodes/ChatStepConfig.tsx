import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Callout } from '@/components/ui/callout';
import { Select, Textarea } from '@/components/ui/input';
import { SIDE_LINK } from '@/components/ui/side-section';
import { LabelsStep } from '@/features/inbox/bulk/LabelsStep';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { FlowOptions, GraphNode } from '../../types';
import { DurationInput, Field, PersonSelect } from '../fields';

/*
 * Lo que una automatización le hace al chat (0.93.0, docs/diseno/reglas-y-ritmo.md §2): pasarlo a un equipo o a otra persona, cerrarlo, dejarlo
 * en espera, etiquetarlo, dejar una nota o prender y pausar la IA. Son los mismos gestos de la bandeja, con sus mismas palabras. Las reglas son
 * del servidor (`ChatStepRules`, `ChatStepHandler`): si no se puede, el paso se salta y dice por qué.
 */

type Config = Record<string, unknown>;

/** Lo más que cabe en una nota (`ChatStepHandler::NOTE_MAX`). */
const NOTE_MAX = 1000;

const str = (v: unknown, fallback = '') => (typeof v === 'string' ? v : fallback);
const list = (v: unknown): string[] => (Array.isArray(v) ? v.map((x) => String(x)) : []);

export function ChatStepConfig({ node, options, readOnly, onChange }: { node: GraphNode; options: FlowOptions; readOnly: boolean; onChange: (config: Config) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const c = node.config;
    const id = (name: string) => `node-${node.id}-${name}`;
    const chat = options.chat;

    switch (node.type) {
        case 'chat_close': {
            const outcomes = chat?.outcomes ?? [];
            const value = str(c.outcome);
            const gone = value !== '' && !outcomes.some((o) => o.key === value);
            return (
                <Field
                    label={t('flowsWaiting.chat.outcome')}
                    htmlFor={id('outcome')}
                    help={
                        <>
                            {t('flowsWaiting.chat.outcomeHelp')}{' '}
                            <Link to={`/w/${workspace.id}/bandeja?tab=ajustes#al-cerrar`} className={SIDE_LINK}>
                                {t('flowsWaiting.chat.outcomeGo')}
                            </Link>
                        </>
                    }
                >
                    <Select id={id('outcome')} value={value} disabled={readOnly} aria-invalid={gone || undefined} onChange={(e) => onChange({ outcome: e.target.value || null })}>
                        <option value="">{t(chat?.outcome_mode === 'required' ? 'flowsWaiting.chat.outcomePick' : 'flowsWaiting.chat.outcomeNone')}</option>
                        {gone ? <option value={value}>{t('flowsWaiting.chat.outcomeGone')}</option> : null}
                        {outcomes.map((o) => (
                            <option key={o.key} value={o.key}>
                                {o.name}
                            </option>
                        ))}
                    </Select>
                </Field>
            );
        }
        case 'chat_pending':
            return (
                <>
                    <Field label={t('flowsWaiting.chat.pendingMode')} htmlFor={id('mode')}>
                        <Select
                            id={id('mode')}
                            value={c.mode === 'tomorrow' ? 'tomorrow' : 'for'}
                            disabled={readOnly}
                            onChange={(e) => onChange(e.target.value === 'tomorrow' ? { mode: 'tomorrow' } : { mode: 'for', duration: { value: 2, unit: 'hours' } })}
                        >
                            <option value="tomorrow">{t('flowsWaiting.chat.pendingTomorrow')}</option>
                            <option value="for">{t('flowsWaiting.chat.pendingFor')}</option>
                        </Select>
                    </Field>
                    {c.mode === 'tomorrow' ? null : (
                        <Field label={t('flowsWaiting.chat.pendingTime')} htmlFor={id('duration')} help={t('flowsWaiting.chat.pendingMax')}>
                            <DurationInput id={id('duration')} value={c.duration} disabled={readOnly} units={['minutes', 'hours']} onChange={(duration) => onChange({ mode: 'for', duration })} />
                        </Field>
                    )}
                </>
            );
        case 'chat_label':
            return (['add', 'remove'] as const).map((key) => {
                const title = t(key === 'add' ? 'flowsWaiting.chat.labelAdd' : 'flowsWaiting.chat.labelRemove');
                const labels = list(c[key]);
                return (
                    <div key={key} className="igr:space-y-1">
                        <p className="igr:text-support igr:font-medium">{title}</p>
                        {readOnly ? (
                            <p className="igr:text-support igr:text-muted-foreground">{labels.length > 0 ? labels.join(', ') : '—'}</p>
                        ) : (
                            <LabelsStep id={id(key)} title={title} value={labels} openNow={false} onChange={(next) => onChange({ ...c, [key]: next })} />
                        )}
                    </div>
                );
            });
        case 'chat_note':
            return (
                <Field label={t('flowsWaiting.chat.note')} htmlFor={id('text')} help={t('flowsWaiting.chat.noteHelp', { variable: '{{ contacto.nombre }}' })}>
                    <Textarea id={id('text')} className="igr:min-h-24" maxLength={NOTE_MAX} value={str(c.text)} disabled={readOnly} onChange={(e) => onChange({ text: e.target.value })} />
                </Field>
            );
        case 'chat_ai':
            return (
                <>
                    <Field label={t('flowsWaiting.chat.aiMode')} htmlFor={id('mode')}>
                        <Select id={id('mode')} value={c.mode === 'off' ? 'off' : 'auto'} disabled={readOnly} onChange={(e) => onChange({ mode: e.target.value })}>
                            <option value="auto">{t('flowsWaiting.chat.aiOn')}</option>
                            <option value="off">{t('flowsWaiting.chat.aiOff')}</option>
                        </Select>
                    </Field>
                    {chat && !chat.ai && c.mode !== 'off' ? (
                        <Callout tone="warning">
                            {t('flowsWaiting.chat.aiNone')}{' '}
                            <Link to={`/w/${workspace.id}/bandeja/agente`} className={SIDE_LINK}>
                                {t('flowsWaiting.chat.aiGo')}
                            </Link>
                        </Callout>
                    ) : null}
                </>
            );
        default:
            return null;
    }
}

/** A quién pasa el chat y su lead: por turnos, a una persona, a un equipo o a alguien distinto de quien lo tiene (0.93.0). */
export function AssignConfig({ nodeId, config, options, readOnly, onChange }: { nodeId: string; config: Config; options: FlowOptions; readOnly: boolean; onChange: (patch: Config) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = (name: string) => `node-${nodeId}-${name}`;
    const mode = str(config.mode, 'auto');
    const teams = options.chat?.teams ?? [];
    const team = str(config.team_id);
    const goneTeam = team !== '' && !teams.some((m) => m.id === team);
    const help = mode === 'team' ? 'flowsWaiting.chat.teamHelp' : mode === 'other' ? 'flowsWaiting.chat.otherHelp' : 'flows.config.assignHelp';
    return (
        <>
            <Field label={t('flows.config.assignMode')} htmlFor={id('mode')} help={t(help)}>
                <Select
                    id={id('mode')}
                    value={mode}
                    disabled={readOnly}
                    onChange={(e) => onChange({ mode: e.target.value, user_id: e.target.value === 'user' ? (config.user_id ?? null) : null, team_id: e.target.value === 'team' ? (config.team_id ?? null) : null })}
                >
                    <option value="auto">{t('flows.config.assignAuto')}</option>
                    <option value="team">{t('flows.config.assignTeam')}</option>
                    <option value="user">{t('flows.config.assignUser')}</option>
                    <option value="other">{t('flows.config.assignOther')}</option>
                </Select>
            </Field>
            {mode === 'user' ? <PersonSelect id={id('user')} value={str(config.user_id)} team={options.team ?? []} disabled={readOnly} onChange={(user_id) => onChange({ user_id })} /> : null}
            {mode === 'team' && teams.length === 0 && !goneTeam ? (
                <Callout tone="warning">
                    {t('flowsWaiting.chat.teamNone')}{' '}
                    <Link to={`/w/${workspace.id}/bandeja?tab=ajustes`} className={SIDE_LINK}>
                        {t('flowsWaiting.chat.teamGo')}
                    </Link>
                </Callout>
            ) : mode === 'team' ? (
                <Field label={t('flowsWaiting.chat.team')} htmlFor={id('team')}>
                    <Select id={id('team')} value={team} disabled={readOnly} aria-invalid={goneTeam || undefined} onChange={(e) => onChange({ team_id: e.target.value || null })}>
                        <option value="">—</option>
                        {goneTeam ? <option value={team}>{t('flows.summary.goneTeam')}</option> : null}
                        {teams.map((m) => (
                            <option key={m.id} value={m.id}>
                                {m.name}
                            </option>
                        ))}
                    </Select>
                </Field>
            ) : null}
            <p className="igr:text-caption igr:text-muted-foreground">{t('flowsWaiting.chat.moves')}</p>
        </>
    );
}

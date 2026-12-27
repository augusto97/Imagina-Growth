import { Mail as MailIcon, Plus, Trash2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Field } from '@/components/ui/field';
import { Input, Select, Textarea } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { TOUCH_LINE } from '@/components/ui/touch';
import { connectionPath } from '@/features/inbox/lib';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { MAIL_EMOJIS, MAIL_LENGTHS, MAIL_LIMITS, MAIL_MODES, mailIsOn, newMailExample, normalizeMail, withAddress } from './mail';
import { StudioCard } from './Studio';
import { TryMail } from './TryMail';
import type { AgentMailbox, AgentSettings, MailExample, MailMode, MailRules } from './types';

const LINK = cn('igr:font-medium igr:text-primary igr:hover:underline', TOUCH_LINE);

/**
 * «Cómo atiende» → «Correo» (0.96.0, docs/diseno/correo-que-entra.md §4.3): qué hace la IA con los correos que llegan, que nace en nada, cómo los
 * escribe y una prueba con lo que hay en la pantalla. Para todos los agentes y, con más de una dirección, distinto en cada una.
 */
export function MailPart({ s, set, errors = {}, mailboxes, aiAvailable }: { s: AgentSettings; set: (patch: Partial<AgentSettings>) => void; errors?: Record<string, string>; mailboxes: AgentMailbox[]; aiAvailable: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const m = normalizeMail(s.mail);
    const update = (patch: Partial<MailRules>) => set({ mail: { ...m, ...patch } });
    const on = mailIsOn(m);

    return (
        <div className="igr:max-w-3xl igr:space-y-5">
            <StudioCard
                title={
                    <span className="igr:flex igr:items-center igr:gap-2">
                        <MailIcon className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                        {t('inboxEmail.agent.modeTitle')}
                    </span>
                }
                description={t('inboxEmail.agent.modeHelp')}
            >
                {mailboxes.length === 0 ? (
                    <Callout tone={on ? 'warning' : 'neutral'}>
                        {t('inboxEmail.agent.noMailbox')}{' '}
                        <Link to={connectionPath(workspace.id, 'email')} className={LINK}>
                            {t('inboxEmail.agent.connect')}
                        </Link>
                    </Callout>
                ) : null}
                {on && !s.enabled ? <Callout tone="warning">{t('inboxEmail.agent.agentOff')}</Callout> : null}
                <div className="igr:grid igr:gap-2 igr:lg:grid-cols-3" role="radiogroup" aria-label={t('inboxEmail.agent.modeTitle')}>
                    {MAIL_MODES.map((mode) => (
                        <ChoiceCard
                            key={mode}
                            size="sm"
                            name="agent-mail-mode"
                            value={mode}
                            checked={m.mode === mode}
                            onChange={() => update({ mode, addresses: Object.fromEntries(Object.entries(m.addresses).filter(([, own]) => own !== mode)) })}
                            title={t(`inboxEmail.agent.modes.${mode}.title`)}
                            badge={mode === 'assist' ? <Badge variant="brand">{t('inboxEmail.agent.recommended')}</Badge> : null}
                            description={t(`inboxEmail.agent.modes.${mode}.help`)}
                        />
                    ))}
                </div>
                {mailboxes.length > 1 ? <Addresses rules={m} mailboxes={mailboxes} onChange={(id, mode) => set({ mail: withAddress(m, id, mode) })} /> : null}
                {on ? <p className="igr:text-support igr:text-muted-foreground">{t('inboxEmail.agent.safe')}</p> : null}
            </StudioCard>

            {on ? (
                <>
                    <StudioCard title={t('inboxEmail.agent.voiceTitle')} description={t('inboxEmail.agent.voiceHelp')}>
                        <div className="igr:space-y-3">
                            <Pick label={t('inboxEmail.agent.length')}>
                                <SegmentedControl
                                    size="sm"
                                    label={t('inboxEmail.agent.length')}
                                    value={m.length}
                                    onChange={(length) => update({ length })}
                                    options={MAIL_LENGTHS.map((v) => ({ value: v, label: t(`inboxEmail.agent.lengths.${v}`) }))}
                                />
                            </Pick>
                            <Pick label={t('inboxEmail.agent.emojis')}>
                                <SegmentedControl
                                    size="sm"
                                    label={t('inboxEmail.agent.emojis')}
                                    value={m.emojis}
                                    onChange={(emojis) => update({ emojis })}
                                    options={MAIL_EMOJIS.map((v) => ({ value: v, label: t(`inboxEmail.agent.emojiLevels.${v}`) }))}
                                />
                            </Pick>
                        </div>
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            {(['greeting', 'closing'] as const).map((k) => (
                                <Field key={k} label={t(`inboxEmail.agent.${k}`)} optional error={errors[`mail.${k}`]}>
                                    {(field) => <Input {...field} maxLength={MAIL_LIMITS.line} value={m[k] ?? ''} placeholder={t(`inboxEmail.agent.${k}Example`)} onChange={(e) => update({ [k]: e.target.value })} />}
                                </Field>
                            ))}
                        </div>
                        <Field label={t('inboxEmail.agent.tone')} optional hint={t('inboxEmail.agent.toneHelp')} error={errors['mail.tone']}>
                            {(field) => <Textarea {...field} rows={2} maxLength={MAIL_LIMITS.tone} value={m.tone ?? ''} placeholder={t('inboxEmail.agent.toneExample')} onChange={(e) => update({ tone: e.target.value })} />}
                        </Field>
                        <p className="igr:text-support igr:text-muted-foreground">
                            {t('inboxEmail.agent.signature')}{' '}
                            <Link to="/cuenta" className={LINK}>
                                {t('inboxEmail.agent.signatureGo')}
                            </Link>
                        </p>
                    </StudioCard>
                    <Examples examples={m.examples} errors={errors} onChange={(examples) => update({ examples })} />
                    <TryMail rules={m} aiAvailable={aiAvailable} />
                </>
            ) : null}
        </div>
    );
}

function Pick({ label, children }: { label: string; children: React.ReactNode }) {
    return (
        <div className="igr:flex igr:flex-col igr:gap-1.5 igr:sm:flex-row igr:sm:items-center igr:sm:gap-4">
            <p className="igr:w-20 igr:shrink-0 igr:text-support igr:font-medium">{label}</p>
            {children}
        </div>
    );
}

/** Con dos direcciones o más: «ventas@» puede tener borradores y «facturas@», nada. */
function Addresses({ rules, mailboxes, onChange }: { rules: MailRules; mailboxes: AgentMailbox[]; onChange: (id: string, mode: MailMode | null) => void }) {
    const { t } = useTranslation();
    return (
        <fieldset className="igr:min-w-0 igr:border-t igr:pt-4">
            <legend className="igr:float-left igr:mb-2 igr:w-full igr:text-support igr:font-medium">{t('inboxEmail.agent.addresses')}</legend>
            <ul className="igr:clear-both igr:space-y-2">
                {mailboxes.map((box) => (
                    <li key={box.id} className="igr:grid igr:gap-x-4 igr:gap-y-1.5 igr:sm:grid-cols-[minmax(0,1fr)_16rem] igr:sm:items-center">
                        <label htmlFor={`agent-mail-${box.id}`} className="igr:min-w-0 igr:text-support igr:break-words">
                            {box.address}
                        </label>
                        <Select
                            id={`agent-mail-${box.id}`}
                            value={rules.addresses[box.id] ?? ''}
                            onChange={(e) => onChange(box.id, MAIL_MODES.find((mode) => mode === e.target.value) ?? null)}
                        >
                            <option value="">{t('inboxEmail.agent.same')}</option>
                            {MAIL_MODES.filter((mode) => mode !== rules.mode).map((mode) => (
                                <option key={mode} value={mode}>
                                    {t(`inboxEmail.agent.modes.${mode}.title`)}
                                </option>
                            ))}
                        </Select>
                    </li>
                ))}
            </ul>
        </fieldset>
    );
}

function Examples({ examples, errors, onChange }: { examples: MailExample[]; errors: Record<string, string>; onChange: (examples: MailExample[]) => void }) {
    const { t } = useTranslation();
    const change = (id: string, patch: Partial<MailExample>) => onChange(examples.map((e) => (e.id === id ? { ...e, ...patch } : e)));
    return (
        <StudioCard title={t('inboxEmail.agent.examples')} description={t('inboxEmail.agent.examplesHelp')}>
            {examples.map((example, n) => (
                <div key={example.id} className="igr:grid igr:gap-3 igr:rounded-lg igr:border igr:p-3 igr:sm:grid-cols-[minmax(0,1fr)_auto]" data-testid="mail-example">
                    <div className="igr:min-w-0 igr:space-y-3">
                        <Field label={t('inboxEmail.agent.exampleMail')} error={errors[`mail.examples.${String(n)}.mail`]}>
                            {(field) => <Textarea {...field} rows={2} maxLength={MAIL_LIMITS.exampleMail} value={example.mail} onChange={(e) => change(example.id, { mail: e.target.value })} />}
                        </Field>
                        <Field label={t('inboxEmail.agent.exampleReply')} error={errors[`mail.examples.${String(n)}.reply`]}>
                            {(field) => <Textarea {...field} rows={4} maxLength={MAIL_LIMITS.exampleReply} value={example.reply} onChange={(e) => change(example.id, { reply: e.target.value })} />}
                        </Field>
                        {(example.mail.trim() === '') !== (example.reply.trim() === '') ? <p className="igr:text-support igr:text-warning">{t('inboxEmail.agent.exampleHalf')}</p> : null}
                    </div>
                    <Button type="button" size="icon" variant="ghost" className="igr:justify-self-end" aria-label={t('inboxEmail.agent.exampleRemove', { n: n + 1 })} onClick={() => onChange(examples.filter((e) => e.id !== example.id))}>
                        <Trash2 aria-hidden />
                    </Button>
                </div>
            ))}
            <Button type="button" size="sm" variant="outline" disabled={examples.length >= MAIL_LIMITS.examples} onClick={() => onChange([...examples, newMailExample()])}>
                <Plus aria-hidden />
                {t('inboxEmail.agent.exampleAdd')}
            </Button>
        </StudioCard>
    );
}

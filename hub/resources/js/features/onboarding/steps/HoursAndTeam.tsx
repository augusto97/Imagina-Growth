import { Clock, UserPlus, Users } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useMembers } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { describeHours } from '@/features/settings/hours';
import { HoursEditor } from '@/features/settings/HoursEditor';
import type { HoursForm } from '@/features/settings/useHoursForm';
import { InviteDialog } from '@/features/team/InviteDialog';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';

/*
 * «Tu horario y tu equipo» en el asistente de la primera vez (A11, 0.34.0): el único horario del negocio (un horario por
 * día y «cerrado en festivos», el mismo de Ajustes → Tu negocio) y la invitación al equipo que va a atender los chats
 * (rol «agente» por defecto). Con el horario, la IA sabe cuándo pasa un chat y las respuestas automáticas dicen cuándo
 * vuelven. Cada parte se ve solo con su permiso; sin ninguno, no aparece. El formulario del horario es del paso (0.84.0):
 * «Continuar» también lo guarda.
 */

export function HoursAndTeam({ hours }: { hours: HoursForm }) {
    const canHours = useCan('manageWorkspace');
    const canInvite = useCan('manageMembers');
    if (!canHours && !canInvite) return null;
    return (
        /* Una debajo de la otra: a media columna, cada día del horario ocupaba tres líneas (0.84.0). */
        <div className="igr:space-y-4">
            {canHours ? <HoursPart form={hours} /> : null}
            {canInvite ? <TeamPart /> : null}
        </div>
    );
}

function Section({ id, icon: Icon, title, body, children }: { id: string; icon: typeof Clock; title: string; body: string; children: ReactNode }) {
    return (
        <section aria-labelledby={id} className="igr:rounded-2xl igr:border igr:bg-card igr:p-5">
            <div className="igr:flex igr:items-start igr:gap-3">
                <span className="igr:flex igr:size-10 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-xl igr:bg-primary/10 igr:text-primary" aria-hidden>
                    <Icon className="igr:size-5" />
                </span>
                <div className="igr:min-w-0 igr:flex-1">
                    <h2 id={id} className="igr:text-body igr:font-semibold igr:text-foreground">
                        {title}
                    </h2>
                    <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{body}</p>
                </div>
            </div>
            <div className="igr:mt-4">{children}</div>
        </section>
    );
}

function HoursPart({ form }: { form: HoursForm }) {
    const { t } = useTranslation();
    useUnsaved(form.edited, form.blocked ? undefined : form.save);
    return (
        <Section id="setup-hours-title" icon={Clock} title={t('onboarding.wizard.hoursTeam.hours.title')} body={t('onboarding.wizard.hoursTeam.hours.body')}>
            <div className="igr:space-y-4">
                {form.saved.defined ? (
                    <p className="igr:text-support igr:text-foreground" role="status">
                        {t('onboarding.wizard.hoursTeam.hours.saved', { schedule: describeHours(form.saved.hours, t, { holidays: true }) })}
                    </p>
                ) : null}
                <HoursEditor value={form.value} onChange={form.setDraft} errors={form.errors} idPrefix="setup-hours" />
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                    <Button type="button" variant="outline" onClick={() => void form.save()} loading={form.saving} disabled={!form.dirty || form.blocked}>
                        {t(form.saved.defined ? 'onboarding.wizard.hoursTeam.hours.change' : 'onboarding.wizard.hoursTeam.hours.save')}
                    </Button>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('business.hours.uses', { timezone: form.timezone })}</p>
                </div>
            </div>
        </Section>
    );
}

function TeamPart() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const members = useMembers(workspace.id);
    const [open, setOpen] = useState(false);
    const people = members.data?.members.length ?? 0;
    const pending = members.data?.invitations.length ?? 0;
    return (
        <Section id="setup-team-title" icon={Users} title={t('onboarding.wizard.hoursTeam.team.title')} body={t('onboarding.wizard.hoursTeam.team.body')}>
            <div className="igr:space-y-3">
                {members.data ? (
                    <p className="igr:text-support igr:text-foreground" role="status">
                        {t('onboarding.wizard.hoursTeam.team.count', { count: people })}
                        {pending > 0 ? ` · ${t('onboarding.wizard.hoursTeam.team.pending', { count: pending })}` : ''}
                    </p>
                ) : null}
                <Button type="button" variant="outline" onClick={() => setOpen(true)}>
                    <UserPlus aria-hidden />
                    {t('onboarding.wizard.hoursTeam.team.invite')}
                </Button>
            </div>
            <InviteDialog open={open} onOpenChange={setOpen} defaultRole="agent" />
        </Section>
    );
}

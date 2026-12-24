import { useQueries } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { detailQuery, useStartRollout } from './api';
import { type Chosen, type GroupInUse, inUse, publishableNow, tally } from './model';
import type { Rollout, RolloutClient, TemplateHead } from './types';
import { tallyText } from './words';

/** De cuántos se busca a cuántas personas pasarían; con más, se dice que lo usan y se mira uno por uno. */
const COUNTED = 8;

/**
 * Lo último antes de llevarla (0.94.0): qué se hace en cuántos, si llega como borrador o sale de una vez donde nadie cambió nada, y qué se mueve
 * si es un grupo que ya se usa.
 */
export function CarryDialog({ template, clients, picks, onClose, onDone }: { template: TemplateHead; clients: RolloutClient[]; picks: Chosen[]; onClose: () => void; onDone: (rollout: Rollout) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const start = useStartRollout(workspace.id, template.id);
    const [publish, setPublish] = useState(false);
    const { clients: count, by } = tally(picks);
    const same = publishableNow(picks);
    const groups = publish ? inUse(clients, picks) : [];
    const go = () =>
        start.mutate(
            { publish, clients: picks },
            {
                onSuccess: ({ rollout }) => onDone(rollout),
                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
            },
        );
    return (
        <Dialog open onOpenChange={(open) => (open ? undefined : onClose())}>
            <DialogContent className="igr:max-w-lg" dirty={false}>
                <DialogHeader>
                    <DialogTitle>{t('agencyRollout.carry.title', { name: template.name, count })}</DialogTitle>
                    <DialogDescription>{tallyText(t, by)}.</DialogDescription>
                </DialogHeader>
                <fieldset className="igr:mt-1 igr:space-y-2.5">
                    <legend className="igr:sr-only">{t('agencyRollout.carry.how')}</legend>
                    <ChoiceCard name="how" value="draft" size="sm" checked={!publish} onChange={() => setPublish(false)} title={t('agencyRollout.carry.draft')} description={t('agencyRollout.carry.draftHelp')} />
                    <ChoiceCard
                        name="how"
                        value="publish"
                        size="sm"
                        checked={publish}
                        disabled={same === 0}
                        onChange={() => setPublish(true)}
                        title={t('agencyRollout.carry.publish')}
                        description={same === 0 ? t('agencyRollout.carry.publishNone') : same === count ? t('agencyRollout.carry.publishAll', { count: same }) : t('agencyRollout.carry.publishHelp', { count: same })}
                    />
                </fieldset>
                {groups.length > 0 ? <GroupsInUse template={template} groups={groups} /> : null}
                <p className="igr:mt-4 igr:text-support igr:text-muted-foreground">{t('agencyRollout.carry.safe')}</p>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button loading={start.isPending} onClick={go}>
                        {t(publish ? 'agencyRollout.carry.goPublish' : 'agencyRollout.carry.go', { count })}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Publicar un grupo que ya se usa cambia a quién le llega lo que lo usa: se ve en cuáles y cuántas personas tendría. */
function GroupsInUse({ template, groups }: { template: TemplateHead; groups: GroupInUse[] }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const counted = groups.slice(0, COUNTED);
    const people = useQueries({ queries: counted.map((g) => detailQuery(workspace.id, template.id, g.id, g.unit)) });
    const n = (value: number) => formatNumber(value, i18n.language);
    return (
        <Callout tone="warning" className="igr:mt-4" title={t('agencyRollout.carry.usesTitle', { count: groups.length })}>
            <ul className="igr:space-y-1">
                {counted.map((g, i) => {
                    const p = people[i]?.data?.people;
                    return (
                        <li key={`${g.id}|${g.unit}`}>
                            <span className="igr:font-medium igr:text-foreground">{g.name}</span>: {g.uses}
                            {p && p.merge !== null ? ` · ${t('agencyRollout.sheet.people', { count: p.merge, now: n(p.now), after: n(p.merge) })}` : null}
                        </li>
                    );
                })}
                {groups.length > COUNTED ? <li>{t('agencyRollout.carry.usesMore', { count: groups.length - COUNTED })}</li> : null}
            </ul>
        </Callout>
    );
}

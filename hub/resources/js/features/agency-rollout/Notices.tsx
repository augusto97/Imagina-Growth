import { Link2, Sparkles } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { InlineFold } from '@/components/ui/fold';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useImprovement, useJoinCopies, useSaveImprovement } from './api';
import { ChangeRows } from './ChangeRows';
import { lookalikes } from './model';
import type { RolloutClient, TemplateHead } from './types';

/** El cliente de donde salió tiene algo que la plantilla todavía no: se guarda como una versión nueva y queda lista para llevar. */
export function ImprovementNotice({ template }: { template: TemplateHead }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const found = useImprovement(workspace.id, template.id).data?.improvement;
    const save = useSaveImprovement(workspace.id, template.id);
    if (!found) {
        return null;
    }
    return (
        <Callout
            tone="brand"
            icon={Sparkles}
            title={t(template.kind === 'kit' ? 'agencyRollout.improvement.titleKit' : 'agencyRollout.improvement.title', { client: found.client.name, count: found.rows.length })}
            action={
                <Button
                    size="sm"
                    loading={save.isPending}
                    onClick={() =>
                        save.mutate(
                            {},
                            {
                                onSuccess: ({ template: now }) => toast.success(t('agencyRollout.improvement.saved', { version: now.version })),
                                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
                            },
                        )
                    }
                >
                    {t('agencyRollout.improvement.save')}
                </Button>
            }
        >
            <InlineFold label={t('agencyRollout.improvement.see')}>
                <ChangeRows rows={found.rows} className="igr:mt-3 igr:text-foreground" />
            </InlineFold>
        </Callout>
    );
}

/** Las copias de antes de esta versión que son iguales a la plantilla. Se propone: aquí nada se une solo. */
export function LookalikeNotice({ template, clients }: { template: TemplateHead; clients: RolloutClient[] }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const join = useJoinCopies(workspace.id, template.id);
    const same = lookalikes(clients);
    const [first] = same;
    if (first === undefined) {
        return null;
    }
    const kit = template.kind === 'kit';
    const old = !kit && same.length === 1 && first.version !== null && first.version < template.version;
    const names = [...new Set(same.map((s) => s.name))];
    const count = names.length;
    const shown = names.slice(0, 5);
    const list = new Intl.ListFormat(i18n.language, { type: 'conjunction' }).format(names.length > shown.length ? [...shown, t('agencyRollout.lookalike.more', { count: names.length - shown.length })] : shown);
    return (
        <Callout
            tone="info"
            icon={Link2}
            title={t(kit ? 'agencyRollout.lookalike.titleKit' : old ? 'agencyRollout.lookalike.titleOld' : 'agencyRollout.lookalike.title', { count: same.length, client: first.name, piece: first.pieceName, version: first.version })}
            action={
                <Button
                    size="sm"
                    variant="outline"
                    loading={join.isPending}
                    onClick={() =>
                        join.mutate(
                            same.map((s) => ({ id: s.id, unit: s.unit, piece: s.piece })),
                            {
                                onSuccess: ({ joined, failed }) => {
                                    if (joined > 0) toast.success(t(kit ? 'agencyRollout.lookalike.joinedKit' : 'agencyRollout.lookalike.joined', { count: joined }));
                                    if (failed[0]) toast.error(t('errors.title'), `${failed[0].name}: ${failed[0].error}`);
                                },
                                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
                            },
                        )
                    }
                >
                    {t('agencyRollout.lookalike.joinAll', { count: same.length })}
                </Button>
            }
        >
            {same.length > 1 ? `${list}. ` : null}
            {t('agencyRollout.lookalike.help', { count })}
        </Callout>
    );
}

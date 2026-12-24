import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { CopyField } from '@/components/ui/copy-field';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { fixPath, NETWORKS, TAGS } from './adVisits';
import type { VisitsFix } from './adVisitsApi';

/** Lo que falta para saber de dónde viene cada cita y cuánto costó, cada cosa con dónde se arregla. */
export function WhereFrom({ fixes }: { fixes: VisitsFix[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    if (fixes.length === 0) {
        return null;
    }
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('adVisits.fix.title')} />
            <ul className={CARD_ROWS}>
                {fixes.map((fix) => {
                    const platform = fix.platform ? NETWORKS[fix.platform] : '';
                    const path = canManage ? fixPath(workspace.id, fix) : null;
                    return (
                        <li key={`${fix.key}-${platform}`} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-3 igr:px-5 igr:py-3.5">
                            <p className="igr:min-w-0 igr:flex-1 igr:basis-64 igr:text-support">{t(`adVisits.fix.${fix.key}`, { platform })}</p>
                            {path ? (
                                <Button asChild size="sm" variant="outline">
                                    <Link to={path}>{t(`adVisits.fix.${fix.key}Action`, { platform })}</Link>
                                </Button>
                            ) : null}
                            {fix.key === 'tags' && fix.platform ? (
                                <div className="igr:w-full igr:space-y-1">
                                    <CopyField label={t('adVisits.fix.tagsLabel', { platform })} value={TAGS[fix.platform]} mono />
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('adVisits.fix.tagsWhere', { platform, field: t(`adVisits.fix.field.${fix.platform}`) })}</p>
                                </div>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
        </Card>
    );
}

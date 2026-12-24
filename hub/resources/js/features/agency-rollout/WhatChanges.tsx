import { useTranslation } from 'react-i18next';
import { Card, CardHeading } from '@/components/ui/card';
import { Fold } from '@/components/ui/fold';
import { ChangeRows } from './ChangeRows';
import type { RolloutTableData } from './types';

/** Qué cambia, en palabras y una sola vez para todos (0.94.0). Quienes se quedaron en una versión más vieja, aparte: les cambia más. */
export function WhatChanges({ data }: { data: RolloutTableData }) {
    const { t } = useTranslation();
    const { changes } = data;
    if (changes.length === 0) {
        return null;
    }
    const [first] = changes;
    const one = changes.length === 1 && first;
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                title={t('agencyRollout.changes.title')}
                description={one ? t(one.clients > 0 ? 'agencyRollout.changes.for' : 'agencyRollout.changes.last', { count: one.clients, version: one.from }) : t('agencyRollout.changes.help')}
            />
            {changes.map((c, i) => (
                <div key={c.from} className={i > 0 ? 'igr:border-t igr:pt-4' : undefined}>
                    <div className="igr:px-4 igr:pb-4 igr:sm:px-5">
                        {one ? null : <h3 className="igr:mb-1.5 igr:text-support igr:font-semibold">{t('agencyRollout.changes.from', { version: c.from, count: c.clients })}</h3>}
                        {c.summary.length > 0 ? (
                            <ul className="igr:list-disc igr:space-y-1 igr:pl-4 igr:text-body igr:marker:text-muted-foreground">
                                {c.summary.map((line) => (
                                    <li key={line}>{line}</li>
                                ))}
                            </ul>
                        ) : (
                            <p className="igr:text-support igr:text-muted-foreground">{t('agencyRollout.changes.nothing')}</p>
                        )}
                    </div>
                    {c.rows.length > 0 ? (
                        <Fold className="igr:border-t" label={t('agencyRollout.changes.see')}>
                            <div className="igr:px-4 igr:pt-1 igr:pb-5 igr:sm:px-5">
                                <ChangeRows rows={c.rows} />
                            </div>
                        </Fold>
                    ) : null}
                </div>
            ))}
        </Card>
    );
}

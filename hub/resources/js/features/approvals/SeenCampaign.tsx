import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { cn } from '@/lib/cn';
import { SeenMessage } from './SeenMessage';
import type { SeenCopy } from './types';

/**
 * Una campaña con todo lo que se ve al aprobarla: el mensaje tal como llega, a cuántas personas, cuándo, cuánto cuesta y qué cambió desde la
 * última vez. Es lo mismo que muestra la página del enlace. `wide`: el mensaje a un lado y los datos al otro, si caben.
 */
export function SeenCampaign({ copy, business, wide = false }: { copy: SeenCopy; business: string; wide?: boolean }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-4">
            <SeenChanges changes={copy.changes} />
            <div className={cn('igr:space-y-5', wide && 'igr:md:grid igr:md:grid-cols-2 igr:md:items-start igr:md:gap-6 igr:md:space-y-0')}>
                <div className="igr:min-w-0 igr:space-y-5">
                    {copy.versions.map((v) =>
                        v.message ? (
                            <figure key={v.key} className="igr:min-w-0">
                                <figcaption className="igr:mb-2 igr:text-support igr:text-muted-foreground">
                                    {v.name ? <span className="igr:font-semibold igr:text-foreground">{v.name}. </span> : null}
                                    {t(`approvals.seen.as.${copy.channel}`)}
                                </figcaption>
                                <SeenMessage message={v.message} business={business} />
                            </figure>
                        ) : null,
                    )}
                </div>
                <dl className="igr:min-w-0 igr:divide-y igr:rounded-xl igr:border igr:bg-card">
                    {copy.facts.map((f) => (
                        <div key={f.key} className="igr:px-4 igr:py-3">
                            <dt className="igr:text-caption igr:text-muted-foreground">{f.label}</dt>
                            <dd className="igr:mt-0.5 igr:min-w-0 igr:break-words">
                                <span className="igr:font-semibold">{f.value}</span>
                                {f.notes.map((n) => (
                                    <span key={n} className="igr:mt-0.5 igr:block igr:text-support igr:text-muted-foreground">
                                        {n}
                                    </span>
                                ))}
                            </dd>
                        </div>
                    ))}
                </dl>
            </div>
        </div>
    );
}

/** Lo que cambió desde la última vez que se vio: qué decía antes y qué dice ahora. */
export function SeenChanges({ changes }: { changes: SeenCopy['changes'] }) {
    const { t } = useTranslation();
    const id = useId();
    if (changes.length === 0) return null;
    return (
        <Callout tone="info" title={<span id={id}>{t('approvals.seen.changed')}</span>}>
            <ul aria-labelledby={id} className="igr:mt-1 igr:space-y-1.5">
                {changes.map((c, i) => (
                    <li key={i} className="igr:break-words igr:whitespace-pre-line">
                        <span className="igr:font-medium igr:text-foreground">{c.label}</span>
                        {c.before !== null ? <span className="igr:block">{t('approvals.seen.before', { text: c.before })}</span> : null}
                        {c.after !== null ? <span className="igr:block igr:text-foreground">{c.before !== null ? t('approvals.seen.now', { text: c.after }) : c.after}</span> : null}
                    </li>
                ))}
            </ul>
        </Callout>
    );
}

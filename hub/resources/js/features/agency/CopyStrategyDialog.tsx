import { CircleCheck, CircleX } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { type StrategyCopyResult, useAgencyOverview, useClientStrategies, useCopyStrategy } from './api';
import { copyCounts, copyTargets, piecesLine, toggle } from './kits';

/** «Copiar esta estrategia a…»: cliente de origen → estrategia prendida → clientes de la misma agencia. Todo llega en borrador. */
export default function CopyStrategyDialog({ onClose, initialSource = '' }: { onClose: () => void; initialSource?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const clients = useAgencyOverview(workspace.id).data?.clients ?? [];
    const [source, setSource] = useState(initialSource);
    const [strategy, setStrategy] = useState('');
    const [targets, setTargets] = useState<string[]>([]);
    const [results, setResults] = useState<StrategyCopyResult[] | null>(null);
    const strategies = useClientStrategies(workspace.id, source);
    const copy = useCopyStrategy(workspace.id);
    const options = copyTargets(clients, source);
    const chosen = (strategies.data?.strategies ?? []).find((s) => s.key === strategy);

    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('agency.copyStrategy.title')}</DialogTitle>
                    <DialogDescription>{t('agency.copyStrategy.help')}</DialogDescription>
                </DialogHeader>
                {results ? (
                    <CopyResults results={results} />
                ) : (
                    <div className="igr:space-y-4">
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="copy-strategy-source">{t('agency.copyStrategy.source')}</Label>
                            <Select
                                id="copy-strategy-source"
                                value={source}
                                onChange={(e) => (setSource(e.target.value), setStrategy(''), setTargets([]))}
                            >
                                <option value="">{t('agency.copyStrategy.pickSource')}</option>
                                {clients.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        {source !== '' ? (
                            <fieldset className="igr:space-y-1.5">
                                <legend className="igr:mb-1 igr:text-support igr:font-medium">{t('agency.copyStrategy.strategy')}</legend>
                                {strategies.isPending ? (
                                    <Skeleton className="igr:h-20 igr:w-full" />
                                ) : (strategies.data?.strategies ?? []).length === 0 ? (
                                    <p className="igr:text-support igr:text-muted-foreground">{t('agency.copyStrategy.noStrategies')}</p>
                                ) : (
                                    <div className="igr:max-h-56 igr:space-y-1.5 igr:overflow-y-auto">
                                        {(strategies.data?.strategies ?? []).map((s) => (
                                            <ChoiceCard
                                                key={s.key}
                                                name="copy-strategy"
                                                value={s.key}
                                                size="sm"
                                                checked={strategy === s.key}
                                                onChange={setStrategy}
                                                title={s.name}
                                                description={piecesLine(s)}
                                            />
                                        ))}
                                    </div>
                                )}
                            </fieldset>
                        ) : null}
                        {chosen?.partial ? <Callout tone="neutral">{t('agency.copyStrategy.partial')}</Callout> : null}
                        {chosen ? (
                            <fieldset className="igr:space-y-1.5">
                                <legend className="igr:mb-1 igr:text-support igr:font-medium">{t('agency.copyStrategy.targets')}</legend>
                                {options.length === 0 ? (
                                    <p className="igr:text-support igr:text-muted-foreground">{t('agency.copyStrategy.noTargets')}</p>
                                ) : (
                                    <div className="igr:max-h-48 igr:space-y-1 igr:overflow-y-auto igr:rounded-md igr:border igr:p-2">
                                        {options.map((c) => (
                                            <label key={c.id} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                                <Checkbox checked={targets.includes(c.id)} onChange={() => setTargets(toggle(targets, c.id))} />
                                                {c.name}
                                            </label>
                                        ))}
                                    </div>
                                )}
                            </fieldset>
                        ) : null}
                    </div>
                )}
                <DialogFooter>
                    {results ? (
                        <Button onClick={onClose}>{t('common.close')}</Button>
                    ) : (
                        <>
                            <Button variant="outline" onClick={onClose}>
                                {t('common.cancel')}
                            </Button>
                            <Button
                                disabled={source === '' || strategy === '' || targets.length === 0}
                                loading={copy.isPending}
                                onClick={() =>
                                    copy.mutate(
                                        { source_workspace: source, strategy, workspaces: targets },
                                        {
                                            onSuccess: (r) => {
                                                setResults(r.results);
                                                const { ok } = copyCounts(r.results);
                                                if (ok > 0) {
                                                    toast.success(t('agency.copyStrategy.copied', { count: ok }));
                                                }
                                            },
                                            onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
                                        },
                                    )
                                }
                            >
                                {targets.length === 0 ? t('agency.copyStrategy.pickTargets') : t('agency.copyStrategy.submit', { count: targets.length })}
                            </Button>
                        </>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function CopyResults({ results }: { results: StrategyCopyResult[] }) {
    const { t } = useTranslation();
    const counts = copyCounts(results);
    return (
        <div className="igr:space-y-2">
            <p className="igr:text-support igr:text-muted-foreground">{t('agency.copyStrategy.summary', counts)}</p>
            <ul className="igr:max-h-72 igr:space-y-2 igr:overflow-y-auto igr:text-support">
                {results.map((r) => (
                    <li key={r.workspace_id} className="igr:rounded-md igr:border igr:p-2">
                        <div className="igr:flex igr:items-center igr:gap-1.5 igr:font-medium">
                            {r.ok ? <CircleCheck className="igr:size-4 igr:text-success-icon" aria-hidden /> : <CircleX className="igr:size-4 igr:text-destructive-icon" aria-hidden />}
                            {r.workspace}
                        </div>
                        <div className={r.ok ? 'igr:text-muted-foreground' : 'igr:text-destructive'}>
                            {r.ok
                                ? t('agency.copyStrategy.resultOk', { items: (r.items ?? []).map((i) => i.name).join(' · ') })
                                : t('agency.copyStrategy.resultError', { error: r.error ?? '' })}
                        </div>
                        {(r.warnings ?? []).length > 0 ? (
                            <ul className="igr:mt-1 igr:list-disc igr:pl-4 igr:text-caption igr:text-muted-foreground">
                                {(r.warnings ?? []).map((w) => (
                                    <li key={w}>{w}</li>
                                ))}
                            </ul>
                        ) : null}
                    </li>
                ))}
            </ul>
        </div>
    );
}

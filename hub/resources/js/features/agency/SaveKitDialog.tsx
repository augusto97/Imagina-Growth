import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { type KitBusiness, useAgencyOverview, useClientStrategies, useSaveKit } from './api';
import { KIT_BUSINESS, MAX_KIT_STRATEGIES, kitProblem, piecesLine, suggestBusiness, toggle } from './kits';

/** «Guardar como kit»: el agente de un cliente y las estrategias que se marquen, para empezar clientes nuevos. */
export default function SaveKitDialog({ onClose }: { onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const clients = useAgencyOverview(workspace.id).data?.clients ?? [];
    const save = useSaveKit(workspace.id);
    const [source, setSource] = useState('');
    const [name, setName] = useState('');
    const [description, setDescription] = useState('');
    const [agent, setAgent] = useState(true);
    const [picked, setPicked] = useState<string[]>([]);
    // El tipo de negocio se sugiere con las estrategias elegidas hasta que la persona lo cambie.
    const [business, setBusiness] = useState<KitBusiness | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const strategies = useClientStrategies(workspace.id, source);
    const available = strategies.data?.strategies ?? [];
    const chosen = available.filter((s) => picked.includes(s.key));
    const effectiveBusiness = business ?? suggestBusiness(chosen);
    const problem = kitProblem({ source, name, agent, strategies: picked });

    const submit = () =>
        save.mutate(
            {
                source_workspace: source,
                name: name.trim(),
                description: description.trim() || undefined,
                business: effectiveBusiness,
                agent,
                strategies: picked,
            },
            {
                onSuccess: (r) => {
                    toast.success(t('agency.kits.saved', { name: r.kit.name }));
                    onClose();
                },
                onError: (e) => {
                    if (isApiError(e) && Object.keys(e.fieldErrors).length > 0) {
                        setErrors(e.fieldErrors);
                    } else {
                        toast.error(t('errors.title'), isApiError(e) ? e.message : undefined);
                    }
                },
            },
        );

    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('agency.kits.save')}</DialogTitle>
                    <DialogDescription>{t('agency.kits.saveHelp')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-4">
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="kit-source">{t('agency.kits.source')}</Label>
                        <Select id="kit-source" value={source} onChange={(e) => (setSource(e.target.value), setPicked([]))}>
                            <option value="">{t('agency.kits.pickSource')}</option>
                            {clients.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.name}
                                </option>
                            ))}
                        </Select>
                        {errors.source_workspace ? <p className="igr:text-caption igr:text-destructive">{errors.source_workspace}</p> : null}
                    </div>
                    <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="kit-name">{t('agency.kits.name')}</Label>
                            <Input
                                id="kit-name"
                                value={name}
                                maxLength={160}
                                onChange={(e) => setName(e.target.value)}
                                placeholder={t('agency.kits.namePlaceholder')}
                            />
                            {errors.name ? <p className="igr:text-caption igr:text-destructive">{errors.name}</p> : null}
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="kit-business">{t('agency.kits.businessLabel')}</Label>
                            <Select id="kit-business" value={effectiveBusiness} onChange={(e) => setBusiness(e.target.value as KitBusiness)}>
                                {KIT_BUSINESS.map((b) => (
                                    <option key={b} value={b}>
                                        {t(`agency.kits.business.${b}`)}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <p className="igr:-mt-2 igr:text-caption igr:text-muted-foreground igr:sm:col-span-2">{t('agency.kits.businessHelp')}</p>
                    </div>
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="kit-description">{t('agency.kits.description')}</Label>
                        <Textarea id="kit-description" rows={2} maxLength={1000} value={description} onChange={(e) => setDescription(e.target.value)} />
                    </div>
                    <Switch checked={agent} onCheckedChange={setAgent} label={t('agency.kits.agentToggle')} description={t('agency.kits.agentHelp')} />
                    {source !== '' ? (
                        <fieldset className="igr:space-y-1.5">
                            <legend className="igr:mb-1 igr:flex igr:w-full igr:items-center igr:justify-between igr:text-support igr:font-medium">
                                {t('agency.kits.strategiesLabel')}
                                <span className="igr:text-caption igr:font-normal igr:text-muted-foreground">
                                    {t('agency.kits.picked', { count: picked.length, max: MAX_KIT_STRATEGIES })}
                                </span>
                            </legend>
                            {strategies.isPending ? (
                                <Skeleton className="igr:h-20 igr:w-full" />
                            ) : available.length === 0 ? (
                                <p className="igr:text-support igr:text-muted-foreground">{t('agency.kits.noStrategies')}</p>
                            ) : (
                                <div className="igr:max-h-56 igr:space-y-1 igr:overflow-y-auto igr:rounded-md igr:border igr:p-2">
                                    {available.map((s) => (
                                        <label key={s.key} className="igr:flex igr:items-start igr:gap-2 igr:text-support">
                                            <Checkbox
                                                className="igr:mt-0.5"
                                                checked={picked.includes(s.key)}
                                                disabled={!picked.includes(s.key) && picked.length >= MAX_KIT_STRATEGIES}
                                                onChange={() => setPicked(toggle(picked, s.key))}
                                            />
                                            <span className="igr:min-w-0">
                                                <span className="igr:block">{s.name}</span>
                                                <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{piecesLine(s)}</span>
                                            </span>
                                        </label>
                                    ))}
                                </div>
                            )}
                            {errors.strategies ? <p className="igr:text-caption igr:text-destructive">{errors.strategies}</p> : null}
                        </fieldset>
                    ) : null}
                </div>
                <DialogFooter className="igr:items-center">
                    {problem !== null && problem !== 'source' ? (
                        <p className="igr:mr-auto igr:text-caption igr:text-muted-foreground">{t(`agency.kits.problems.${problem}`, { max: MAX_KIT_STRATEGIES })}</p>
                    ) : null}
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button disabled={problem !== null} loading={save.isPending} onClick={submit}>
                        {t('agency.kits.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

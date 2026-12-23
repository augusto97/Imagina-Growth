import { CircleAlert, Plug } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { type AudiencePurpose, useAudiences, useCreateAudience } from '@/features/measurement/audiences/api';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useToasts } from '@/stores/toast';
import type { SegmentSummary } from './types';

const PURPOSES: AudiencePurpose[] = ['target', 'exclusion', 'lookalike_seed'];

/**
 * «Usar en anuncios» (0.33.0, revisión de módulos K15): el grupo se vuelve una audiencia de Meta, Google o TikTok sin
 * salir de la pantalla del grupo, con la misma API de Medición → Audiencias (`POST measurement/audiences`), su regla de
 * consentimiento y su sincronización cada 12 horas. Sin destinos de anuncios conectados, lleva a Conexiones.
 */
export function UseInAdsDialog({ segment, onClose }: { segment: Pick<SegmentSummary, 'id' | 'name' | 'member_count'>; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const audiences = useAudiences(workspace.id);

    return (
        <Dialog open onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('segments.ads.title', { name: segment.name })}</DialogTitle>
                    <DialogDescription>{t('segments.ads.help')}</DialogDescription>
                </DialogHeader>
                {audiences.isPending ? (
                    <Skeleton className="igr:h-40" />
                ) : blockedByError(audiences) ? (
                    <ErrorState error={audiences.error} onRetry={() => void audiences.refetch()} />
                ) : (
                    <AdsForm segment={segment} data={audiences.data} onClose={onClose} />
                )}
            </DialogContent>
        </Dialog>
    );
}

function AdsForm({
    segment,
    data,
    onClose,
}: {
    segment: Pick<SegmentSummary, 'id' | 'name' | 'member_count'>;
    data: NonNullable<ReturnType<typeof useAudiences>['data']>;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const create = useCreateAudience(workspace.id);
    const usable = data.destinations.filter((d) => d.active && d.missing === null);
    const [destination, setDestination] = useState(usable[0]?.id ?? '');
    const [purpose, setPurpose] = useState<AudiencePurpose>('target');
    const [name, setName] = useState(segment.name);
    const already = data.data.filter((a) => a.segment?.id === segment.id);
    const audiencesPath = `/w/${workspace.id}/medicion?tab=audiencias`;

    if (usable.length === 0) {
        return (
            <div className="igr:space-y-4">
                <p className="igr:flex igr:items-start igr:gap-2 igr:text-body">
                    <CircleAlert aria-hidden className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" />
                    {t('segments.ads.noDestinations')}
                </p>
                {data.destinations.length > 0 ? (
                    <ul className="igr:space-y-1 igr:text-support igr:text-muted-foreground">
                        {data.destinations
                            .filter((d) => d.missing !== null)
                            .map((d) => (
                                <li key={d.id}>
                                    <span className="igr:font-medium">{d.name ?? d.platform}:</span> {d.missing}
                                </li>
                            ))}
                    </ul>
                ) : null}
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button asChild>
                        <Link to={`/w/${workspace.id}/conexiones`}>
                            <Plug />
                            {t('segments.ads.connect')}
                        </Link>
                    </Button>
                </DialogFooter>
            </div>
        );
    }

    const submit = () =>
        create.mutate(
            { destination_id: destination, segment_id: segment.id, purpose, name: name.trim() || undefined },
            {
                onSuccess: () => {
                    useToasts.getState().push({
                        title: t('segments.ads.created'),
                        description: t('segments.ads.createdHelp'),
                        tone: 'success',
                        action: { label: t('segments.ads.see'), onClick: () => void navigate(audiencesPath) },
                    });
                    onClose();
                },
            },
        );

    return (
        <form
            className="igr:space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                if (!create.isPending) submit();
            }}
        >
            {already.length > 0 ? (
                <p className="igr:rounded-lg igr:border igr:p-3 igr:text-support">
                    {t('segments.ads.already', { list: already.map((a) => `${a.destination?.name ?? a.platform ?? ''} (${t(`audiences.purpose.${a.purpose}`)})`).join(', ') })}
                </p>
            ) : null}
            <div className="igr:space-y-1.5">
                <Label htmlFor="ads-destination">{t('segments.ads.destination')}</Label>
                <Select id="ads-destination" value={destination} onChange={(e) => setDestination(e.target.value)}>
                    {usable.map((d) => (
                        <option key={d.id} value={d.id}>
                            {d.name ?? d.platform}
                        </option>
                    ))}
                </Select>
            </div>
            <fieldset className="igr:space-y-1.5">
                <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('segments.ads.purpose')}</legend>
                {PURPOSES.map((p) => (
                    <label key={p} className="igr:flex igr:cursor-pointer igr:items-start igr:gap-2.5 igr:rounded-lg igr:border igr:p-2.5">
                        <input type="radio" name="ads-purpose" className="igr:mt-1" checked={purpose === p} onChange={() => setPurpose(p)} />
                        <span>
                            <span className="igr:block igr:text-body igr:font-medium">{t(`audiences.purpose.${p}`)}</span>
                            <span className="igr:block igr:text-support igr:text-muted-foreground">{t(`segments.ads.purposeHelp.${p}`)}</span>
                        </span>
                    </label>
                ))}
            </fieldset>
            <div className="igr:space-y-1.5">
                <Label htmlFor="ads-name">{t('segments.ads.name')}</Label>
                <Input id="ads-name" value={name} maxLength={160} onChange={(e) => setName(e.target.value)} />
            </div>
            <p className="igr:text-support igr:text-muted-foreground">{t(`audiences.consent.${data.consent_rule}.help`)}</p>
            {segment.member_count < data.min_recommended_size ? (
                <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-support igr:text-amber-700 igr:dark:text-amber-400">
                    <CircleAlert aria-hidden className="igr:mt-0.5 igr:size-4 igr:shrink-0" />
                    {t('segments.ads.small', {
                        count: segment.member_count,
                        formatted: formatNumber(segment.member_count, workspace.locale),
                        min: formatNumber(data.min_recommended_size, workspace.locale),
                    })}
                </p>
            ) : null}
            <FieldError message={create.isError ? errorMessage(create.error, t) : undefined} />
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={create.isPending} disabled={destination === ''}>
                    {t('segments.ads.submit')}
                </Button>
            </DialogFooter>
        </form>
    );
}

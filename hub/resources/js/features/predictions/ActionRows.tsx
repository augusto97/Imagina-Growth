import { useQueryClient } from '@tanstack/react-query';
import { ChevronRight, PenLine, type LucideIcon } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { CARD_ROW, CARD_ROWS } from '@/components/ui/card';
import { type IconTone, IconTile } from '@/components/ui/icon-tile';
import { DiscountDialog } from '@/features/discount/DiscountDialog';
import { useActivateStrategy } from '@/features/strategies/api';
import { strategyStyle } from '@/features/strategies/presentation';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import type { ActionItem, WriteList } from './actions';
import { predictionsKey, type PredictionStrategy, type Preset, strategyAction, useCreatePresetSegment } from './api';
import { presetIcon } from './icons';

/** Lo que se hace con una predicción, una fila por cosa: el nombre como texto, para qué sirve y un botón corto a la derecha. */
export function ActionRows({ items, className }: { items: ActionItem[]; className?: string }) {
    if (items.length === 0) return null;
    return (
        <ul className={cn(CARD_ROWS, className)}>
            {items.map((item) =>
                item.kind === 'write' ? (
                    <WriteRow key={item.list} list={item.list} />
                ) : item.kind === 'strategy' ? (
                    <StrategyRow key={item.strategy.key} strategy={item.strategy} />
                ) : (
                    <GroupRow key={item.preset} preset={item.preset} ready={item.ready} segment={item.segment} />
                ),
            )}
        </ul>
    );
}

function Row({ icon, tone, title, help, children }: { icon: LucideIcon; tone: IconTone; title: string; help: string; children?: ReactNode }) {
    return (
        <li className={CARD_ROW}>
            <IconTile icon={icon} tone={tone} size="sm" className="igr:self-start" />
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:block igr:text-support igr:font-medium">{title}</span>
                <span className="igr:block igr:text-caption igr:text-muted-foreground">{help}</span>
            </span>
            {children}
        </li>
    );
}

/** Hoy mismo y a mano: la lista de «Hoy» de la tienda, con el mensaje sugerido para cada persona. */
function WriteRow({ list }: { list: WriteList }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Row icon={PenLine} tone="emerald" title={t(`predictions.write.${list}Title`)} help={t(`predictions.write.${list}`)}>
            <Button asChild size="sm" variant="soft">
                <Link to={`/w/${workspace.id}/hoy/tienda?lista=${list}`} aria-label={t(`predictions.write.${list}Label`)}>
                    {t('predictions.write.open')}
                </Link>
            </Button>
        </Row>
    );
}

/**
 * La estrategia que pone a trabajar la predicción (R12): prenderla con un clic, prepararla en su pantalla si le falta algo o
 * verla si ya está prendida. Si al prenderla falta algo, lleva a la estrategia, que dice qué. La que da un cupón dice antes de
 * cuánto y deja cambiarlo (0.84.0).
 */
function StrategyRow({ strategy }: { strategy: PredictionStrategy }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const activate = useActivateStrategy(workspace.id);
    const qc = useQueryClient();
    const navigate = useNavigate();
    const { key, name } = strategy;
    const to = `/w/${workspace.id}/estrategias/${key}`;
    const style = strategyStyle({ key, goal: 'sell_again' });
    const action = strategyAction(strategy, canManage);
    const [asking, setAsking] = useState(false);
    const offer = strategy.discount?.editable ? strategy.discount : null;
    const turnOn = (discount: number | null) =>
        activate.mutate(
            { key, input: discount === null ? undefined : { discount } },
            {
                onSettled: () => setAsking(false),
                onSuccess: () => {
                    toast.success(t('predictions.strategy.activated', { name }));
                    void qc.invalidateQueries({ queryKey: predictionsKey(workspace.id) });
                },
                onError: (e) => {
                    toast.error(t('predictions.strategy.failed', { name }), isApiError(e) ? e.message : undefined);
                    void navigate(to);
                },
            },
        );
    return (
        <Row icon={style.icon} tone={style.tone} title={name} help={strategy.promise}>
            {action === 'activate' ? (
                <>
                    <Button size="sm" variant="soft" loading={activate.isPending} onClick={() => (offer ? setAsking(true) : turnOn(null))} aria-label={t('predictions.strategy.activateLabel', { name })}>
                        {t('predictions.strategy.activate')}
                    </Button>
                    {offer ? <DiscountDialog name={name} discount={offer} open={asking} pending={activate.isPending} onClose={() => setAsking(false)} onConfirm={turnOn} /> : null}
                </>
            ) : (
                <Button asChild size="sm" variant={action === 'setup' ? 'outline' : 'ghost'}>
                    <Link to={to} aria-label={t(`predictions.strategy.${action === 'setup' ? 'setupLabel' : strategy.on ? 'onLabel' : 'viewLabel'}`, { name })}>
                        {strategy.on ? <StatusDot tone="success" /> : null}
                        {t(`predictions.strategy.${action === 'setup' ? 'setup' : strategy.on ? 'on' : 'view'}`)}
                        {action === 'setup' ? null : <ChevronRight aria-hidden />}
                    </Link>
                </Button>
            )}
        </Row>
    );
}

/** El grupo para una campaña o un anuncio: crearlo con un clic o abrir el que ya existe. Sin predicciones, solo se dice por qué. */
function GroupRow({ preset, ready, segment }: { preset: Preset; ready: boolean; segment: string | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const create = useCreatePresetSegment(workspace.id);
    const navigate = useNavigate();
    const name = t(`predictions.presets.${preset}.title`);
    const missing = segment === null && !ready;
    const go = () =>
        create.mutate(preset, {
            onSuccess: (s) => {
                if (!s.existing) toast.success(t('predictions.presets.created', { name: s.name }));
                void navigate(`/w/${workspace.id}/segmentos/${s.id}`);
            },
            onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
        });
    return (
        <Row icon={presetIcon(preset)} tone="slate" title={t('predictions.presets.group', { name })} help={t(missing ? 'predictions.presets.notReady' : `predictions.presets.${preset}.help`)}>
            {segment !== null ? (
                <Button asChild size="sm" variant="ghost">
                    <Link to={`/w/${workspace.id}/segmentos/${segment}`} aria-label={t('predictions.presets.openLabel', { name })}>
                        {t('predictions.presets.open')}
                        <ChevronRight aria-hidden />
                    </Link>
                </Button>
            ) : missing ? null : (
                <Button size="sm" variant="outline" loading={create.isPending} onClick={go} aria-label={t('predictions.presets.createLabel', { name })}>
                    {t('predictions.presets.create')}
                </Button>
            )}
        </Row>
    );
}

import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import type { ActionMode, AgentAction } from '../actions';
import { type CaseSetup, CaseSetupDialog } from './CaseSetup';
import { type PermissionAbout, PermissionSelect } from './PermissionSelect';
import { modesFor } from './permissions';
import { useSetPermission } from './permissionsApi';
import { type LimitedMode, type QuoteLimit, QuoteLimitDialog } from './QuoteLimit';

/**
 * El selector del permiso, puesto a trabajar: guarda al elegir, explica «La usa sola» la primera vez (lo dice el hub, que sabe quién ya
 * lo leyó) y, si la acción todavía no se ha probado, lleva a probarla. `what`: una acción (`aga_…`) o algo que ya sabía hacer (`coupon`…).
 */
export function PermissionControl({
    what,
    name,
    labelledBy,
    about,
    mode,
    note,
    limit,
    cases,
    disabled,
    onNeedsTest,
    onChanged,
}: {
    what: string;
    name: string;
    labelledBy: string;
    about: PermissionAbout;
    mode: ActionMode;
    note?: string;
    /** Hasta cuánto puede hacerla sin que el equipo la vea: solo cotizar (0.92.0). */
    limit?: QuoteLimit;
    /** Cuándo abre un caso y a quién le llega: solo abrir casos (0.92.0). */
    cases?: CaseSetup;
    disabled?: boolean;
    /** Se eligió usarla y no hay una prueba correcta de como está ahora. */
    onNeedsTest?: () => void;
    onChanged?: (action: AgentAction) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const set = useSetPermission(workspace.id);
    const [asking, setAsking] = useState(false);
    const [limiting, setLimiting] = useState<LimitedMode | null>(null);
    const [opening, setOpening] = useState<Exclude<ActionMode, 'off'> | null>(null);

    const apply = (to: ActionMode, understood = false, more: { limit?: string; when?: string } = {}) =>
        set.mutate(
            { what, mode: to, understood, ...more },
            {
                onSuccess: ({ action }) => {
                    setAsking(false);
                    setLimiting(null);
                    setOpening(null);
                    toast.success(t('actionPermission.saved', { name, mode: t(`actionPermission.modes.${to}.name`) }));
                    if (action) onChanged?.(action);
                },
                onError: (e) => {
                    const code = isApiError(e) ? e.code : null;
                    setAsking(code === 'alone_needs_ok');
                    if (code === 'alone_needs_ok') return;
                    if (code === 'untested' && onNeedsTest) {
                        toast.info(t('actionPermission.testFirst'));
                        onNeedsTest();
                    } else {
                        toast.error(errorMessage(e, t));
                    }
                },
            },
        );

    const pick = (to: ActionMode) => {
        const missing = limit !== undefined && (to === 'customer' || to === 'alone') && (limit.value === null || (to === 'alone' && !limit.understood));
        // Prender los casos es decir cuándo y a quién le llegan; después, cambiar quién lo autoriza es un toque.
        const asks = cases !== undefined && to !== 'off' && (mode === 'off' || (to === 'alone' && !cases.understood));
        if (missing) setLimiting(to);
        else if (asks) setOpening(to);
        else apply(to);
    };

    return (
        <>
            <PermissionSelect
                id={id}
                labelledBy={labelledBy}
                about={about}
                // Mientras se guarda ya se ve lo elegido.
                value={set.isPending ? set.variables.mode : mode}
                modes={modesFor(about === 'read' ? 'read' : 'write', mode)}
                note={note}
                disabled={disabled}
                loading={set.isPending}
                onPick={pick}
            />
            {limit !== undefined && (mode === 'customer' || mode === 'alone') ? (
                <p className="igr:mt-1 igr:text-caption">
                    {limit.value !== null ? `${t('actionPermission.own.quote.upTo', { amount: formatMoney(limit.value, limit.currency, workspace.locale) })} ` : null}
                    {disabled ? null : (
                        <Button variant="link" className="igr:h-auto igr:p-0 igr:text-caption" onClick={() => setLimiting(mode)}>
                            {t(limit.value !== null ? 'actionPermission.own.quote.change' : 'actionPermission.own.quote.set')}
                        </Button>
                    )}
                </p>
            ) : null}
            {cases !== undefined && mode !== 'off' && !disabled ? (
                <p className="igr:mt-1 igr:text-caption">
                    <Button variant="link" className="igr:h-auto igr:p-0 igr:text-caption" onClick={() => setOpening(mode)}>
                        {t('casesAgent.change')}
                    </Button>
                </p>
            ) : null}
            {cases !== undefined ? <CaseSetupDialog mode={opening} setup={cases} on={mode !== 'off'} loading={set.isPending} onClose={() => setOpening(null)} onSave={(to, when) => apply(to, to === 'alone', { when })} /> : null}
            {limit !== undefined ? <QuoteLimitDialog mode={limiting} limit={limit} loading={set.isPending} onClose={() => setLimiting(null)} onSave={(to, upTo) => apply(to, to === 'alone', { limit: upTo })} /> : null}
            <AloneDialog open={asking} name={name} loading={set.isPending} onClose={() => setAsking(false)} onConfirm={() => apply('alone', true)} />
        </>
    );
}

/** Qué significa que haga algo sin preguntar. Sale la primera vez en cada negocio y nunca más. */
export function AloneDialog({ open, name, loading = false, onClose, onConfirm }: { open: boolean; name: string; loading?: boolean; onClose: () => void; onConfirm: () => void }) {
    const { t } = useTranslation();
    return (
        <ConfirmDialog
            open={open}
            onOpenChange={(o) => (!o ? onClose() : undefined)}
            title={t('actionPermission.alone.title')}
            description={t('actionPermission.alone.body', { name })}
            confirmLabel={t('actionPermission.alone.confirm')}
            loading={loading}
            onConfirm={onConfirm}
        >
            <ul className="igr:list-disc igr:space-y-1.5 igr:pl-5 igr:text-support igr:text-muted-foreground">
                <li>{t('actionPermission.alone.when')}</li>
                <li>{t('actionPermission.alone.undo')}</li>
                <li>{t('actionPermission.alone.change')}</li>
            </ul>
        </ConfirmDialog>
    );
}

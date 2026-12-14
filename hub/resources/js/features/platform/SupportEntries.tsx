import { LifeBuoy, LogIn } from 'lucide-react';
import { useState, type SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DialogFooter } from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { isApiError } from '@/lib/api';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { reasonProblem, SUPPORT_REASON_MAX, useEnterSupport, useLeaveSupport, useOpenSupport } from './supportAccess';

/*
 * Entrar como soporte desde Plataforma → Clientes (0.44.0, modulos.md M22): el motivo antes de entrar (en la ficha del
 * cliente) y las entradas abiertas arriba de la lista de clientes, para volver a una o salir.
 */

/** El motivo y «Entrar al negocio». Al entrar va directo al negocio. */
export function EnterSupportForm({ workspace, onCancel }: { workspace: { id: string; name: string }; onCancel: () => void }) {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const enter = useEnterSupport();
    const [reason, setReason] = useState('');
    const [problem, setProblem] = useState<string | null>(null);
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        const local = reasonProblem(reason);
        if (local !== null) {
            setProblem(t(`platform.support.${local}`));
            return;
        }
        setProblem(null);
        enter.mutate(
            { workspace: workspace.id, reason },
            {
                onSuccess: (res) => {
                    if (res.support_session === null) {
                        toast.success(t('platform.support.already'));
                    }
                    void navigate(`/w/${res.workspace_id}`);
                },
                onError: (err) => {
                    const field = isApiError(err) ? err.fieldErrors.reason : undefined;
                    if (field) {
                        setProblem(field);
                    } else {
                        toast.error(t('errors.title'), isApiError(err) ? err.message : undefined);
                    }
                },
            },
        );
    };
    return (
        <form onSubmit={submit} className="igr:space-y-3 igr:py-2" noValidate>
            <p className="igr:text-sm igr:font-medium">{t('platform.support.title', { name: workspace.name })}</p>
            <p className="igr:text-sm igr:text-muted-foreground">{t('platform.support.hint')}</p>
            <div className="igr:space-y-1.5">
                <Label htmlFor="support-reason">{t('platform.support.reason')}</Label>
                <Textarea
                    id="support-reason"
                    rows={2}
                    value={reason}
                    maxLength={SUPPORT_REASON_MAX}
                    placeholder={t('platform.support.reasonPlaceholder')}
                    aria-invalid={problem !== null}
                    aria-describedby="support-reason-help"
                    onChange={(e) => setReason(e.target.value)}
                />
                <p id="support-reason-help" className="igr:text-xs igr:text-muted-foreground">
                    {t('platform.support.reasonHelp')}
                </p>
                {problem && <p className="igr:text-xs igr:text-destructive">{problem}</p>}
            </div>
            <p className="igr:text-xs igr:text-muted-foreground">{t('platform.support.duration')}</p>
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onCancel}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={enter.isPending}>
                    <LogIn aria-hidden />
                    {t('platform.support.go')}
                </Button>
            </DialogFooter>
        </form>
    );
}

/** Las entradas de soporte abiertas de quien administra la plataforma; nada si no hay. */
export function OpenSupportEntries() {
    const { t, i18n } = useTranslation();
    const open = useOpenSupport();
    const leave = useLeaveSupport();
    const entries = open.data ?? [];
    if (entries.length === 0) {
        return null;
    }
    return (
        <Callout tone="info" icon={LifeBuoy} title={t('platform.support.openTitle')}>
            <p className="igr:text-muted-foreground">{t('platform.support.openHint')}</p>
            <ul className="igr:mt-2 igr:space-y-1.5">
                {entries.map((e) => (
                    <li key={e.workspace_id} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1">
                        <span className="igr:min-w-0 igr:flex-1">
                            <span className="igr:font-medium">{e.workspace_name}</span>
                            <span className="igr:text-muted-foreground">
                                {' '}
                                · {e.reason} · {t('platform.support.until', { when: formatDateTime(e.expires_at, i18n.language) })}
                            </span>
                        </span>
                        <Button asChild size="sm" variant="outline">
                            <Link to={`/w/${e.workspace_id}`}>{t('platform.support.open')}</Link>
                        </Button>
                        <Button
                            size="sm"
                            variant="ghost"
                            loading={leave.isPending && leave.variables === e.workspace_id}
                            onClick={() =>
                                leave.mutate(e.workspace_id, {
                                    onSuccess: () => toast.success(t('platform.support.left', { name: e.workspace_name })),
                                    onError: (err) => toast.error(t('errors.title'), isApiError(err) ? err.message : undefined),
                                })
                            }
                        >
                            {t('platform.support.leave')}
                        </Button>
                    </li>
                ))}
            </ul>
        </Callout>
    );
}

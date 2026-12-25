import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardFooter, CardHeading } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { FieldError } from '@/components/ui/misc';
import { errorMessage } from '@/features/contacts/errors';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { type ConsentMode, useConsentMode } from './api';
import { CookieSites } from './CookieSites';

const MODES = ['auto', 'strict', 'informed'] as const;

/** Cómo se mide a los visitantes antes y después de que respondan al aviso de cookies (cumplimiento.md §3.3). */
export function ModeCard({ current, canManage }: { current: ConsentMode; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useConsentMode(workspace.id);
    const [mode, setMode] = useState<ConsentMode>(current);
    const dirty = mode !== current;
    const submit = () => save.mutate(mode, { onSuccess: () => toast.success(t('consent.mode.saved')) });
    useUnsaved(dirty, submit, { within: ['seccion'] });

    return (
        <Card className="igr:flex igr:flex-col">
            <CardHeading title={t('consent.mode.title')} description={t('consent.mode.description')} className="igr:grid-cols-1" as="h3" />
            <div className="igr:flex-1 igr:space-y-3 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                <fieldset className="igr:space-y-2">
                    <legend className="igr:sr-only">{t('consent.mode.title')}</legend>
                    {MODES.map((m) => (
                        <ChoiceCard
                            key={m}
                            name="consent-mode"
                            value={m}
                            size="sm"
                            checked={mode === m}
                            disabled={!canManage}
                            onChange={() => setMode(m)}
                            title={t(`consent.mode.${m}`)}
                            description={t(`consent.mode.${m}Help`)}
                            badge={
                                // Lo elegido ya se ve en el círculo: solo hace falta decir cuál es el de ahora mientras se cambia.
                                dirty && current === m ? (
                                    <span className="igr:text-caption igr:text-muted-foreground">{t('consent.mode.current')}</span>
                                ) : m === 'auto' ? (
                                    <span className="igr:text-caption igr:text-muted-foreground">{t('consent.mode.recommended')}</span>
                                ) : null
                            }
                        />
                    ))}
                </fieldset>
                {/* Pasar a informado relaja la protección (queda en la auditoría). */}
                {dirty && mode === 'informed' ? <Callout tone="warning">{t('consent.mode.relaxWarning')}</Callout> : null}
                <FieldError message={save.isError ? errorMessage(save.error, t) : undefined} />
                <CookieSites canManage={canManage} />
            </div>
            {canManage && dirty ? (
                <CardFooter className="igr:justify-end">
                    <Button variant="ghost" onClick={() => setMode(current)}>
                        {t('common.cancel')}
                    </Button>
                    <Button loading={save.isPending} onClick={submit}>
                        {t('consent.page.saveMode')}
                    </Button>
                </CardFooter>
            ) : null}
        </Card>
    );
}

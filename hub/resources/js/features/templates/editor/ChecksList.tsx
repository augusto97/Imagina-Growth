import { CircleAlert, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { type TemplateCheck, useBusinessProfile } from '../api';
import { BusinessProfileDialog } from '../TemplateDialogs';

/** Lo que el editor ya dice en otro lado: en qué va con Meta (arriba del mensaje) y lo que no cabe en el SMS (debajo del texto). */
const SAID_ELSEWHERE = ['wa_not_submitted', 'wa_template_missing', 'wa_not_approved', 'sms_too_long', 'sms_unicode'];

/**
 * Lo que le falta a un mensaje para poder usarlo, o lo que conviene revisar antes de enviarlo (0.84.0): arriba y solo si hay algo.
 * Antes era una tarjeta al final de la página que casi siempre decía «Todo en orden». Las revisiones del hub traen su frase; las de
 * mientras se escribe (`live`), solo el código.
 */
export function PendingChecks({ checks, live }: { checks: TemplateCheck[]; live: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const [filling, setFilling] = useState(false);
    // Quién envía el correo se completa aquí mismo; al guardarlo, el aviso se va.
    const needsProfile = checks.some((c) => c.code === 'profile_incomplete');
    const profile = useBusinessProfile(workspace.id, needsProfile);
    const filled = `${profile.data?.address ?? ''}${profile.data?.contact ?? ''}`.trim() !== '';
    const visible = checks.filter((c) => !SAID_ELSEWHERE.includes(c.code) && !(filled && c.code === 'profile_incomplete'));
    const errors = visible.filter((c) => c.level === 'error');
    const list = [...errors, ...visible.filter((c) => c.level !== 'error')];
    if (list.length === 0) return null;
    return (
        <Callout
            tone={errors.length > 0 ? 'warning' : 'neutral'}
            title={t(errors.length > 0 ? 'templates.checks.toFix' : 'templates.checks.toReview')}
            action={
                needsProfile && canManage ? (
                    <>
                        <Button type="button" size="sm" variant="outline" onClick={() => setFilling(true)}>
                            {t('templates.checks.fillProfile')}
                        </Button>
                        <BusinessProfileDialog open={filling} onOpenChange={setFilling} canManage />
                    </>
                ) : undefined
            }
        >
            <ul className="igr:space-y-1">
                {list.map((c) => (
                    <li key={c.code} className="igr:flex igr:items-start igr:gap-1.5">
                        {c.level === 'error' ? (
                            <CircleAlert className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-destructive-icon" aria-label={t('templates.checks.error')} />
                        ) : (
                            <TriangleAlert className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-label={t('templates.checks.warning')} />
                        )}
                        <span>{live ? t(`templates.checks.codes.${c.code}`) : c.message}</span>
                    </li>
                ))}
            </ul>
        </Callout>
    );
}

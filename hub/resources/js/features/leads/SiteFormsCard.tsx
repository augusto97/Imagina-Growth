import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { BoxFold } from '@/components/ui/fold';
import { useWorkspace } from '@/hooks/useWorkspace';
import { errorMessage } from '@/features/contacts/errors';
import { useSaveToSheet } from '@/features/sheets/useSaveToSheet';
import { toast } from '@/stores/toast';
import { useSaveSiteForm, useSiteForms } from './api';
import type { SiteForm } from './types';

/** «Formularios de tu sitio» (0.75.0): qué respuestas de cada formulario se guardan. */
export function SiteFormsCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const forms = useSiteForms(workspace.id);
    // Sin sitio conectado o sin permiso no hay nada que elegir: la tarjeta no aparece.
    if (forms.data === undefined) return null;
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('leads.settings.siteForms.title')}</CardTitle>
                <CardDescription>{t('leads.settings.siteForms.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-2">
                {forms.data.data.length === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('leads.settings.siteForms.empty')}</p> : null}
                {forms.data.data.map((form) => (
                    <SiteFormRow key={form.id} form={form} />
                ))}
            </CardContent>
        </Card>
    );
}

function SiteFormRow({ form }: { form: SiteForm }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveSiteForm(workspace.id);
    // «Guardar en una hoja» (0.90.0): cada respuesta de este formulario.
    const sheet = useSaveToSheet({ subject: 'form', form: 'site', form_id: form.id });
    const toggle = (key: string, keep: boolean) =>
        save.mutate(
            { id: form.id, skip: keep ? form.skip.filter((k) => k !== key) : [...form.skip, key] },
            { onSuccess: () => toast.success(t('leads.settings.siteForms.saved')), onError: (e) => toast.error(errorMessage(e, t)) },
        );
    return (
        <BoxFold
            className="igr:bg-transparent"
            label={form.name}
            hint={form.site}
            aside={form.skip.length > 0 ? <Badge variant="outline">{t('leads.settings.siteForms.skipped', { count: form.skip.length })}</Badge> : null}
        >
            <fieldset disabled={save.isPending} className="igr:space-y-1.5">
                <legend className="igr:sr-only">{t('leads.settings.siteForms.keep')}</legend>
                {form.questions.map((q) => (
                    <label key={q.key} className="igr:flex igr:items-start igr:gap-2 igr:py-0.5 igr:text-support">
                        <input type="checkbox" className="igr:mt-0.5 igr:size-4" checked={!form.skip.includes(q.key)} onChange={(e) => toggle(q.key, e.target.checked)} />
                        <span className="igr:min-w-0 igr:break-words">{q.label}</span>
                    </label>
                ))}
            </fieldset>
            {sheet.button ? <div className="igr:mt-3">{sheet.button}</div> : null}
            {sheet.dialog}
        </BoxFold>
    );
}

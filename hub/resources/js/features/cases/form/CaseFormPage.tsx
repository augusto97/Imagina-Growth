import { useTranslation } from 'react-i18next';
import { PageHeader } from '@/components/ui/page-header';
import { CaseFormSettings } from './CaseFormSettings';

/** Los ajustes del formulario público en su propia dirección (`/casos/formulario`), mientras no tengan su lugar en los ajustes de los casos. */
export function CaseFormPage() {
    const { t } = useTranslation();
    return (
        <>
            <PageHeader title={t('casesForm.title')} description={t('casesForm.description')} />
            <CaseFormSettings />
        </>
    );
}

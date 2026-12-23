import { useTranslation } from 'react-i18next';
import { useAdministrators } from '@/app/NoAccess';
import { useWorkspace } from '@/hooks/useWorkspace';

/**
 * Lo que solo conecta quien administra (0.84.0, P12): a quién pedírselo, por su nombre. Antes decía «quien administra la cuenta» y
 * dejaba a la persona averiguando quién era. `what`: qué hay que pedir.
 */
export function AskWho({ what }: { what: 'readOnly' | 'channel' | 'site' | 'connect' | 'again' | 'review' | 'ai' }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return <>{t(`connections.askWho.${what}`, { who: useAdministrators(workspace.id) || t('connections.askWho.nobody') })}</>;
}

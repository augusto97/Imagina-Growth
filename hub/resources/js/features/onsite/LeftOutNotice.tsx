import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { LeftOut } from './webs';

/** En qué webs no va a salir aunque se publique (0.95.0), por qué y qué sí se puede. */
export function LeftOutNotice({ out }: { out: LeftOut }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const webs = new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(out.webs);
    return (
        <Callout tone="warning" title={t('onsite.leftOut.title', { webs })}>
            {t(`onsite.leftOut.${out.reason}`)}
        </Callout>
    );
}

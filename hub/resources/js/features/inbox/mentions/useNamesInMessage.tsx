import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { LINK } from './look';
import { namesIn, withoutNames } from './names';
import { useMates } from './useMates';

/**
 * Un mensaje para el cliente que se escribe fuera del editor, como uno ya programado (0.88.0): mientras nombre a alguien del equipo no se
 * guarda, y con un toque se quita el nombre.
 */
export function useNamesInMessage(text: string, setText: (text: string) => void): { named: boolean; line: ReactNode } {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { mates } = useMates(text.includes('@'));
    const labels = [...new Set(namesIn(text, mates).map((f) => `«@${f.label}»`))];
    return {
        named: labels.length > 0,
        line: (
            <p role="status" className="igr:text-caption igr:text-pretty igr:text-warning igr:empty:hidden">
                {labels.length > 0 ? (
                    <>
                        {t('named.inLater', { count: labels.length, names: new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(labels) })}{' '}
                        <button type="button" className={LINK} onClick={() => setText(withoutNames(text, mates))}>
                            {t('named.takeOut', { count: labels.length })}
                        </button>
                    </>
                ) : null}
            </p>
        ),
    };
}

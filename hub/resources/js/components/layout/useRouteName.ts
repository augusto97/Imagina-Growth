import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { useLocation } from 'react-router';
import { setRouteName } from '@/lib/pageTitle';
import { activeChild, sectionName } from './nav';
import type { PageContextValue } from './pageContext';

/** Le dice a la pestaña cómo llama el menú a esta pantalla («Leads»); en un detalle manda su propio título (0.84.0). */
export function useRouteName(page: PageContextValue | null): void {
    const { t } = useTranslation();
    const { pathname } = useLocation();
    let name = '';
    if (page?.item) name = t(`nav.${page.opened?.key ?? activeChild(page.item, pathname, page.base) ?? page.item.key}`);
    else if (page) name = sectionName(t, page.section.key, page.vertical);
    const detail = page?.isDetail === true;
    useEffect(() => {
        setRouteName(name === '' ? null : { name, detail });
    }, [name, detail]);
    useEffect(() => () => setRouteName(null), []);
}

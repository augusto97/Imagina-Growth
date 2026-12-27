import { ExternalLink } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { SiteDetail } from '@/api/types';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { said, useCheckWeb } from './api';
import { CheckResult } from './CheckResult';
import type { WebCheck } from './types';

/**
 * «Ya lo pegué» (0.95.0): la mira y dice qué pasó y qué hacer. Mientras falta, espera la primera visita: `useSite` vuelve a preguntar solo. Con
 * `look` la mira una vez al abrir, porque ya estuvo aquí y puede tener el código puesto.
 */
export function CheckLine({
    site,
    last,
    waiting = true,
    primary = true,
    look = false,
    other = false,
}: {
    site: SiteDetail;
    /** Lo último que se supo. */
    last: WebCheck | null;
    waiting?: boolean;
    primary?: boolean;
    look?: boolean;
    /** Lo pone otra persona: quien mira no dice «Ya lo pegué». */
    other?: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const check = useCheckWeb(workspace.id, site.id);
    const [seen, setSeen] = useState(last);
    const review = () => check.mutate(undefined, { onSuccess: (r) => setSeen(r.check), onError: (e) => toast.error(t('anyWeb.install.checkFailed'), said(e, t('errors.generic'))) });
    const asked = useRef(false);
    useEffect(() => {
        if (!look || asked.current) return;
        asked.current = true;
        review();
    });
    return (
        <div className="igr:space-y-3">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <Button type="button" variant={primary ? 'default' : 'outline'} loading={check.isPending} onClick={review}>
                    {t(!waiting || seen !== null ? 'anyWeb.install.checkAgain' : other ? 'anyWeb.install.checkOther' : 'anyWeb.install.check')}
                </Button>
                <Button asChild variant="ghost">
                    <a href={site.url} target="_blank" rel="noopener noreferrer">
                        {t('anyWeb.openWeb')}
                        <ExternalLink aria-hidden />
                    </a>
                </Button>
            </div>
            {seen !== null && !check.isPending ? <CheckResult workspaceId={workspace.id} siteId={site.id} check={seen} onFixed={review} /> : null}
            {waiting ? (
                <p className="igr:flex igr:items-center igr:gap-2 igr:text-caption igr:text-muted-foreground" role="status">
                    <span className="igr:relative igr:flex igr:size-2.5 igr:shrink-0" aria-hidden>
                        <span className="igr:absolute igr:inline-flex igr:size-full igr:animate-ping igr:rounded-full igr:bg-primary igr:opacity-60 igr:motion-reduce:animate-none" />
                        <span className="igr:relative igr:inline-flex igr:size-2.5 igr:rounded-full igr:bg-primary" />
                    </span>
                    {t('anyWeb.install.waiting')}
                </p>
            ) : null}
        </div>
    );
}

import { ArrowRight, Sparkles } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useKits } from './api';
import { kitIcon } from './icons';
import { UndoKit } from './UndoKit';

/**
 * Configuración → Tu negocio → «Lo de tu oficio» (0.89.0): para quien ya usa la app. Sin oficio, la invitación; con uno, cuándo quedó
 * listo, los datos que le faltan y «Deshacer» mientras se pueda.
 */
export function KitCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const kits = useKits(workspace.id);
    const page = `/w/${workspace.id}/ajustes/oficio`;
    const applied = kits.data?.applied ?? null;
    const missing = applied?.missing ?? 0;
    return (
        <Card>
            <CardHeader className="igr:flex-row igr:items-start igr:gap-3">
                <IconTile icon={applied ? kitIcon(applied.icon) : Sparkles} tone="violet" />
                <div className="igr:min-w-0">
                    <CardTitle>{applied ? applied.name : t('kits.card.title')}</CardTitle>
                    <CardDescription className="igr:mt-0.5">{applied?.applied_at ? t('kits.card.applied', { date: formatDate(applied.applied_at, workspace.locale) }) : t('kits.card.description')}</CardDescription>
                </div>
            </CardHeader>
            <CardContent className="igr:space-y-2 igr:pt-3 igr:text-support igr:text-muted-foreground">
                <StaleLine query={kits} />
                {blockedByError(kits) ? (
                    <ErrorState error={kits.error} onRetry={() => void kits.refetch()} />
                ) : kits.isPending ? (
                    <Skeleton className="igr:h-12" />
                ) : applied ? (
                    <>
                        {missing > 0 ? <p className="igr:font-medium igr:text-foreground">{t('kits.card.missing', { count: missing })}</p> : null}
                        <p>{applied.can_undo && applied.undo_until ? t('kits.card.until', { date: formatDate(applied.undo_until, workspace.locale) }) : t('kits.card.kept')}</p>
                    </>
                ) : (
                    <p className="igr:max-w-3xl">{t('kits.card.body')}</p>
                )}
            </CardContent>
            {kits.data ? (
                <CardFooter className="igr:justify-end">
                    {applied ? (
                        <>
                            <UndoKit applied={applied} size="md" className="igr:mr-auto" />
                            <Button asChild variant="outline">
                                <Link to={page}>{t('kits.card.change')}</Link>
                            </Button>
                            <Button asChild>
                                <Link to={`${page}?oficio=${encodeURIComponent(applied.kit)}${missing > 0 ? '&paso=datos' : ''}`}>{t(missing > 0 ? 'kits.card.fill' : 'kits.card.open')}</Link>
                            </Button>
                        </>
                    ) : (
                        <Button asChild>
                            <Link to={page}>
                                {t('kits.card.cta')}
                                <ArrowRight aria-hidden />
                            </Link>
                        </Button>
                    )}
                </CardFooter>
            ) : null}
        </Card>
    );
}

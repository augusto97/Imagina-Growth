import { ListChecks, Wrench } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { CopyButton } from '@/components/ui/copy-field';
import { BoxFold } from '@/components/ui/fold';
import { GuideLinks, GuideStepMarker } from '@/features/guides/GuideParts';
import { type GuideLinkKey, type GuideStepStatus, textList } from '@/features/guides/model';
import type { BackupsPayload, S3Provider } from './backups-api';
import { type BackupFix, DRIVE_SCOPE, driveSteps, S3_LINKS, s3Policy } from './backups-model';

/*
 * Qué hay que hacer afuera para que las copias salgan (0.81.0): los pasos en Google Cloud, lo que se crea en cada servicio
 * de S3 y cómo se arregla cada error, con el nombre exacto de lo que falta y el enlace a donde se cambia.
 */

/** Un texto para pegar en la consola del proveedor: el permiso de Drive o la política de IAM. */
function CopyBlock({ label, text }: { label: string; text: string }) {
    const { t } = useTranslation();
    return (
        <div className="igr:min-w-0 igr:space-y-1">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <span className="igr:text-caption igr:font-medium igr:text-foreground">{label}</span>
                <CopyButton value={text} variant="outline" size="sm" label={t('guides.ui.copyValue', { thing: label.toLowerCase() })}>
                    {t('guides.ui.copyAll')}
                </CopyButton>
            </div>
            <pre className="igr:max-h-56 igr:overflow-auto igr:rounded-md igr:border igr:bg-card igr:p-2 igr:font-mono igr:text-caption igr:leading-relaxed igr:whitespace-pre-wrap igr:break-all" tabIndex={0} aria-label={label}>
                {text}
            </pre>
        </div>
    );
}

function Steps({ items }: { items: string[] }) {
    return (
        <ol className="igr:list-decimal igr:space-y-1 igr:pl-5 igr:marker:font-semibold igr:marker:text-primary">
            {items.map((s) => (
                <li key={s}>{s}</li>
            ))}
        </ol>
    );
}

/** «Cómo se arregla»: los pasos de ese error, lo que haya que copiar y el botón que abre el lugar exacto. */
export function FixHelp({ fix, data, bucket }: { fix: BackupFix | null; data: BackupsPayload; bucket?: string | null | undefined }) {
    const { t } = useTranslation();
    if (fix === null) return null;
    const steps = textList(t(`platform.backups.fix.${fix.key}`, { returnObjects: true }));
    return (
        <div className="igr:mt-2 igr:space-y-2.5 igr:rounded-lg igr:border igr:bg-card igr:p-3 igr:text-support igr:text-muted-foreground">
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:font-medium igr:text-foreground">
                <Wrench className="igr:size-3.5 igr:text-primary" aria-hidden />
                {t('platform.backups.fix.title')}
            </p>
            <Steps items={steps} />
            {fix.copy === 'scope' ? <CopyBlock label={t('platform.backups.fix.copyScope')} text={DRIVE_SCOPE} /> : null}
            {fix.copy === 'policy' ? <CopyBlock label={t('platform.backups.fix.copyPolicy')} text={s3Policy(bucket)} /> : null}
            {fix.settings ? (
                <Button asChild size="sm" variant="outline">
                    <Link to="?pestana=ajustes&seccion=google">{t('platform.backups.drive.openSettings')}</Link>
                </Button>
            ) : null}
            <GuideLinks links={fix.links} project={data.drive.project} />
        </div>
    );
}

const DRIVE_LINKS: Partial<Record<string, GuideLinkKey[]>> = { api: ['googleDriveApi'], scope: ['googleDataAccess'], production: ['googleAudience'] };

/** Google Drive de principio a fin. Abierta hasta que las copias funcionen; lo que ya se ve hecho sale marcado. */
export function DriveGuide({ data }: { data: BackupsPayload }) {
    const { t } = useTranslation();
    const steps = driveSteps(data);
    const working = steps.every((s) => s.status !== 'todo') && data.destination?.type === 'drive';
    return (
        <BoxFold icon={ListChecks} label={t('platform.backups.drive.guide.title')} hint={t('platform.backups.drive.guide.summary')} defaultOpen={!working} bodyClassName="igr:space-y-3">
            <ol className="igr:space-y-3">
                {steps.map((step: { id: string; status: GuideStepStatus }, i) => (
                    <li key={step.id} className="igr:flex igr:gap-3">
                        <GuideStepMarker index={i} status={step.status} />
                        <div className="igr:min-w-0 igr:flex-1 igr:space-y-2 igr:text-support igr:text-muted-foreground">
                            <p className="igr:font-medium igr:text-foreground">{t(`platform.backups.drive.guide.steps.${step.id}.title`)}</p>
                            <p>{t(`platform.backups.drive.guide.steps.${step.id}.body`)}</p>
                            {step.id === 'scope' ? <CopyBlock label={t('platform.backups.fix.copyScope')} text={DRIVE_SCOPE} /> : null}
                            <GuideLinks links={DRIVE_LINKS[step.id] ?? []} project={data.drive.project} />
                        </div>
                    </li>
                ))}
            </ol>
        </BoxFold>
    );
}

/** Qué se crea en cada servicio de S3 y dónde sale cada dato, con el enlace a su consola. */
export function S3Guide({ provider, bucket, open }: { provider: S3Provider; bucket: string; open: boolean }) {
    const { t } = useTranslation();
    return (
        <BoxFold icon={ListChecks} label={t('platform.backups.s3.helpTitle')} hint={t('platform.backups.s3.helpSummary')} defaultOpen={open} bodyClassName="igr:space-y-3">
            <div className="igr:space-y-3 igr:text-support igr:text-muted-foreground">
                <Steps items={textList(t(`platform.backups.s3.help.${provider}`, { returnObjects: true }))} />
                {provider === 'aws' ? <CopyBlock label={t('platform.backups.fix.copyPolicy')} text={s3Policy(bucket)} /> : null}
                {/* R2 no guarda versiones: tiene bloqueos por carpeta (docs/despliegue.md §6.1). Amazon ya lo trae en sus pasos. */}
                {provider !== 'r2' && provider !== 'aws' ? <p>{t('platform.backups.s3.versions')}</p> : null}
                <GuideLinks links={[...S3_LINKS[provider].bucket, ...S3_LINKS[provider].keys.filter((k) => !S3_LINKS[provider].bucket.includes(k))]} />
            </div>
        </BoxFold>
    );
}

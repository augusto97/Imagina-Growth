import { BookmarkPlus, ChevronRight } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { HelpTip } from '@/components/ui/help-tip';
import { ApprovalCard } from '@/features/approvals/ApprovalCard';
import { TemplatePreview } from '@/features/templates/editor/TemplatePreview';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime, formatNumber, formatPercent } from '@/lib/format';
import { useCampaignOptions } from './api';
import { paceSummary } from './pace/pace';
import { reportTemplate } from './report';
import { SaveAsTemplateDialog } from './SaveAsTemplateDialog';
import type { CampaignDetail } from './types';

/**
 * La columna de la derecha de la ficha (0.61.0): el mensaje como le llega a la persona y con qué se armó la campaña (a quién, sin
 * quién, límites, grupo de control y prueba A/B). El canal y el inicio ya van en el encabezado. Desde la 0.62.0 el mensaje es de
 * la campaña: se edita en el asistente mientras se puede y, después, se guarda como plantilla para repetir lo que funcionó.
 */
export function ReportSide({ campaign }: { campaign: CampaignDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const options = useCampaignOptions(workspace.id);
    const templateId = reportTemplate(campaign);
    const own = (campaign.messages ?? []).find((m) => m.id === templateId && m.owned) ?? null;
    const [saveAs, setSaveAs] = useState(false);
    const names = new Map((options.data?.segments ?? []).map((s) => [s.id, s.name]));
    const include = campaign.audience.segments_include.map((id) => names.get(id) ?? null).filter((n): n is string => n !== null);
    const exclude = campaign.audience.segments_exclude.map((id) => names.get(id) ?? null).filter((n): n is string => n !== null);
    const audience = campaign.audience.all_contacts ? t('campaigns.listV2.audienceAll') : include.length > 0 ? include.join(', ') : options.isPending ? '…' : t('campaigns.listV2.audienceNone');
    const at = (iso: string) => formatDateTime(iso, workspace.locale, workspace.timezone);
    return (
        <aside className="igr:space-y-4 igr:xl:sticky igr:xl:top-4" aria-label={t('campaigns.report.side.label')}>
            <Card className="igr:overflow-hidden">
                <CardHeading
                    title={t('campaigns.report.side.message')}
                    className="igr:items-center"
                    action={
                        templateId && own === null ? (
                            <Button asChild size="sm" variant="ghost">
                                <Link to={`/w/${workspace.id}/plantillas/${templateId}`}>
                                    {t('campaigns.report.side.openTemplate')}
                                    <ChevronRight />
                                </Link>
                            </Button>
                        ) : own && campaign.editable && canManage ? (
                            <Button asChild size="sm" variant="ghost">
                                <Link to={`/w/${workspace.id}/campanas/${campaign.id}/editar?paso=message`}>
                                    {t('campaigns.report.side.editMessage')}
                                    <ChevronRight />
                                </Link>
                            </Button>
                        ) : own && canManage ? (
                            <Button type="button" size="sm" variant="ghost" onClick={() => setSaveAs(true)}>
                                <BookmarkPlus />
                                {t('campaigns.message.saveAsTemplate')}
                            </Button>
                        ) : undefined
                    }
                />
                <div className="igr:border-t igr:bg-muted/60 igr:p-4">
                    {templateId ? <TemplatePreview templateId={templateId} channel={campaign.channel} /> : <p className="igr:text-support igr:text-muted-foreground">{t('campaigns.listV2.noMessage')}</p>}
                </div>
            </Card>
            {own ? <SaveAsTemplateDialog open={saveAs} onOpenChange={setSaveAs} templateId={own.id} defaultName={campaign.name} /> : null}
            <ApprovalCard campaign={campaign} />
            <Card className="igr:overflow-hidden">
                <CardHeading title={t('campaigns.report.side.details')} />
                <dl className={CARD_ROWS}>
                    <Row label={t('campaigns.report.side.audience')}>{audience}</Row>
                    {exclude.length > 0 ? <Row label={t('campaigns.report.side.excluded')}>{exclude.join(', ')}</Row> : null}
                    {campaign.finished_at ? <Row label={t('campaigns.report.side.finished')}>{at(campaign.finished_at)}</Row> : null}
                    {campaign.send_until ? <Row label={t('campaigns.limits.untilShort')}>{at(campaign.send_until)}</Row> : null}
                    {campaign.daily_cap ? <Row label={t('campaigns.limits.perDay')}>{t('campaigns.limits.perDayValue', { n: formatNumber(campaign.daily_cap, workspace.locale) })}</Row> : null}
                    {campaign.pace ? <Row label={t('campaignPace.page.row')}>{paceSummary(t, campaign.pace, workspace.locale)}</Row> : null}
                    {campaign.coupon_need ? <Row label={t('couponNeed.on.row')}>{t('couponNeed.on.only')}</Row> : null}
                    <Row label={t('campaigns.report.side.holdout')} help={<HelpTip content={t('campaigns.report.side.holdoutHelp')} label={t('campaigns.report.side.holdout')} />}>
                        {campaign.holdout_pct > 0 ? formatPercent(campaign.holdout_pct / 100, workspace.locale) : t('campaigns.report.side.none')}
                    </Row>
                    {campaign.is_ab ? <Row label={t('campaigns.report.side.ab')}>{t('campaigns.report.side.abValue', { count: campaign.variants.length })}</Row> : null}
                </dl>
            </Card>
        </aside>
    );
}

function Row({ label, help, children }: { label: string; help?: ReactNode; children: ReactNode }) {
    return (
        <div className={cn(CARD_ROW, 'igr:items-start igr:justify-between igr:text-support')}>
            <dt className="igr:flex igr:shrink-0 igr:items-center igr:gap-1 igr:text-muted-foreground">
                {label}
                {help}
            </dt>
            <dd className="igr:min-w-0 igr:text-right igr:font-medium igr:break-words">{children}</dd>
        </div>
    );
}

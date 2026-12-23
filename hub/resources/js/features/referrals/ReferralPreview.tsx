import { CheckCircle2, Copy, Gift, MessageCircle, Monitor, PartyPopper, Smartphone } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { DeviceFrame, type PreviewDevice } from '@/components/ui/device-frame';
import { SegmentedControl } from '@/components/ui/segmented';
import { useWorkspace } from '@/hooks/useWorkspace';
import { readableOn } from '@/lib/brand';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { WaBubble } from '@/features/templates/editor/MessageMock';
import { WA_CHAT } from '@/features/templates/waColors';
import { discountText, referrerRewardParts, type ReferrerRewardDraft } from './preview';
import type { DiscountKind } from './types';

export type ShareView = 'whatsapp' | 'account' | 'thanks';

export interface ReferralPreviewData {
    /** El mensaje ya con las variables reemplazadas. */
    message: string;
    friendKind: DiscountKind;
    friendAmount: string | number | null;
    referrer: ReferrerRewardDraft;
    link: string;
}

/** Los textos del regalo como los arma el hub: «10% en su primera compra» y «200 puntos». */
export function useRewardTexts(data: Pick<ReferralPreviewData, 'friendKind' | 'friendAmount' | 'referrer'>) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (n: number) => formatMoney(n, workspace.currency, workspace.locale);
    const gift = discountText(data.friendKind, data.friendAmount, money, t('referrals.preview.freeShipping'));
    const r = referrerRewardParts(data.referrer);
    const referrer =
        r.kind === 'points'
            ? t('referrals.preview.points', { count: r.points, n: formatNumber(r.points, workspace.locale) })
            : r.kind === 'wallet'
              ? t('referrals.preview.wallet', { amount: money(r.amount) })
              : t('referrals.preview.coupon', { gift: discountText(r.couponKind, r.amount, money, t('referrals.preview.freeShipping')) });
    return { gift, friend: t('referrals.preview.firstPurchase', { gift }), referrer };
}

/**
 * Lo que ven el cliente y su amigo (0.61.0): el mensaje que le llega al amigo por WhatsApp, la tarjeta «Invita a tus
 * amigos» de «Mis recompensas» y la invitación de la página de gracias del pedido, con los textos del sitio.
 */
export function ReferralPreview({ view, device, data }: { view: ShareView; device: PreviewDevice; data: ReferralPreviewData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const texts = useRewardTexts(data);
    const color = workspace.brand_kit?.color ?? '#4F46E5';
    const ink = readableOn(color);
    const mobile = device === 'mobile';

    if (view === 'whatsapp') {
        return (
            <div className="igr:mx-auto igr:w-full igr:max-w-[340px]" role="img" aria-label={t('referrals.preview.views.whatsapp')}>
                <div className="igr:overflow-hidden igr:rounded-[30px] igr:border-[7px] igr:border-slate-900 igr:bg-slate-900 igr:shadow-lg igr:dark:border-slate-700">
                    <div className="igr:flex igr:items-center igr:gap-2.5 igr:bg-[#008069] igr:px-3 igr:py-2.5 igr:text-white">
                        <span aria-hidden className="igr:grid igr:size-8 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-white/20 igr:text-[12px] igr:font-semibold">
                            {t('referrals.preview.senderInitials')}
                        </span>
                        <div className="igr:min-w-0">
                            <p className="igr:truncate igr:text-[13.5px] igr:leading-tight igr:font-semibold">{t('referrals.preview.sender')}</p>
                            <p className="igr:text-[11px] igr:leading-tight igr:text-white/80">{t('referrals.preview.online')}</p>
                        </div>
                    </div>
                    <div className={cn('igr:flex igr:min-h-[260px] igr:flex-col igr:gap-1.5 igr:p-3', WA_CHAT)}>
                        <span className="igr:self-center igr:rounded-md igr:bg-white/80 igr:px-2 igr:py-0.5 igr:text-[11px] igr:text-[#54656f] igr:dark:bg-[#182229] igr:dark:text-[#8696a0]">{t('referrals.preview.today')}</span>
                        {/* W7: el texto como le llega al amigo por WhatsApp. */}
                        <div data-testid="share-bubble" className="igr:flex igr:flex-col">
                            <WaBubble body={data.message} />
                        </div>
                        <LinkCard store={workspace.name} gift={texts.friend} link={data.link} color={color} />
                    </div>
                </div>
            </div>
        );
    }

    return (
        <DeviceFrame device={device} label={t('referrals.preview.region')} url={view === 'thanks' ? t('referrals.preview.thanksUrl') : t('referrals.preview.accountUrl')} height={mobile ? 560 : 470}>
            <div className="igr:min-h-full igr:bg-white igr:text-[#111827]" style={{ fontFamily: 'system-ui, -apple-system, Segoe UI, Roboto, sans-serif' }} data-testid="referral-preview">
                <div className="igr:flex igr:items-center igr:justify-between igr:border-b igr:border-[#e5e7eb] igr:px-4 igr:py-3">
                    <span className="igr:truncate igr:text-[14px] igr:font-bold">{workspace.name}</span>
                    <span className="igr:text-[11px] igr:text-[#6b7280]">{t('referrals.preview.myAccount')}</span>
                </div>
                <div className={cn('igr:mx-auto igr:space-y-3 igr:p-4', mobile ? '' : 'igr:max-w-[440px] igr:py-6')}>
                    {view === 'thanks' ? (
                        <>
                            <div className="igr:flex igr:items-start igr:gap-2.5">
                                <CheckCircle2 className="igr:mt-0.5 igr:size-5 igr:shrink-0 igr:text-[#16a34a]" aria-hidden />
                                <div>
                                    <p className="igr:text-[17px] igr:font-semibold igr:leading-tight">{t('referrals.preview.thanksTitle')}</p>
                                    <p className="igr:mt-1 igr:text-[12.5px] igr:text-[#4b5563]">{t('referrals.preview.thanksOrder')}</p>
                                </div>
                            </div>
                            <Card>
                                <h4 className="igr:flex igr:items-center igr:gap-1.5 igr:text-[15px] igr:font-semibold">
                                    <PartyPopper className="igr:size-4" style={{ color }} aria-hidden />
                                    {t('referrals.preview.thanksAsk')}
                                </h4>
                                <p className="igr:mt-1 igr:text-[13px] igr:text-[#374151]">{t('referrals.preview.thanksText', { friend: texts.friend, referrer: texts.referrer })}</p>
                                <div className="igr:mt-3 igr:flex igr:flex-wrap igr:gap-2">
                                    <WaButton label={t('referrals.preview.shareWaThanks')} />
                                    <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:rounded-md igr:border igr:border-[#d1d5db] igr:px-3 igr:py-1.5 igr:text-[12.5px] igr:font-medium">
                                        <Copy className="igr:size-3.5" aria-hidden />
                                        {t('referrals.preview.copyLink')}
                                    </span>
                                </div>
                            </Card>
                            <Skeletons />
                        </>
                    ) : (
                        <>
                            <p className="igr:text-[17px] igr:font-semibold">{t('referrals.preview.myRewards')}</p>
                            <Card>
                                <h4 className="igr:flex igr:items-center igr:gap-1.5 igr:text-[15px] igr:font-semibold">
                                    <Gift className="igr:size-4" style={{ color }} aria-hidden />
                                    {t('referrals.preview.inviteTitle')}
                                </h4>
                                <p className="igr:mt-1 igr:text-[13px] igr:text-[#374151]">{t('referrals.preview.inviteText', { friend: texts.friend, referrer: texts.referrer })}</p>
                                <p className="igr:mt-3 igr:text-[11.5px] igr:text-[#4b5563]">{t('referrals.preview.yourLink')}</p>
                                <div className="igr:mt-1 igr:flex igr:gap-1.5">
                                    <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:rounded-md igr:border igr:border-[#d1d5db] igr:bg-[#f9fafb] igr:px-2.5 igr:py-1.5 igr:font-mono igr:text-[11.5px]">{data.link}</span>
                                    <span className="igr:shrink-0 igr:rounded-md igr:px-2.5 igr:py-1.5 igr:text-[12px] igr:font-semibold" style={{ background: color, color: ink }}>
                                        {t('referrals.preview.copyLink')}
                                    </span>
                                </div>
                                <div className="igr:mt-2.5">
                                    <WaButton label={t('referrals.preview.shareWa')} block />
                                </div>
                            </Card>
                            <Skeletons />
                        </>
                    )}
                </div>
            </div>
        </DeviceFrame>
    );
}

function Card({ children }: { children: ReactNode }) {
    return <section className="igr:rounded-xl igr:border igr:border-[#e5e7eb] igr:p-4 igr:shadow-[0_1px_2px_rgba(0,0,0,.04)]">{children}</section>;
}

function WaButton({ label, block = false }: { label: string; block?: boolean }) {
    return (
        <span className={cn('igr:inline-flex igr:items-center igr:justify-center igr:gap-1.5 igr:rounded-md igr:bg-[#25d366] igr:px-3 igr:py-1.5 igr:text-[12.5px] igr:font-semibold igr:text-[#0b3d1f]', block && 'igr:w-full igr:py-2')}>
            <MessageCircle className="igr:size-3.5" aria-hidden />
            {label}
        </span>
    );
}

/** Las demás tarjetas de la página, en gris: el foco es la invitación. */
function Skeletons() {
    return (
        <div className="igr:space-y-2 igr:pt-1" aria-hidden>
            <span className="igr:block igr:h-2.5 igr:w-3/4 igr:rounded igr:bg-[#f3f4f6]" />
            <span className="igr:block igr:h-2.5 igr:w-2/3 igr:rounded igr:bg-[#f3f4f6]" />
            <span className="igr:block igr:h-2.5 igr:w-1/2 igr:rounded igr:bg-[#f3f4f6]" />
        </div>
    );
}

/** La vista previa del enlace que arma WhatsApp con el nombre de la tienda. */
function LinkCard({ store, gift, link, color }: { store: string; gift: string; link: string; color: string }) {
    const host = (() => {
        try {
            return new URL(link).host;
        } catch {
            return link;
        }
    })();
    return (
        <div className="igr:max-w-[88%] igr:self-start igr:overflow-hidden igr:rounded-lg igr:bg-white igr:shadow-[0_1px_0.5px_rgba(11,20,26,0.13)]" aria-hidden>
            <div className="igr:flex igr:h-16 igr:items-center igr:justify-center" style={{ background: `linear-gradient(135deg, ${color}22, ${color}55)` }}>
                <Gift className="igr:size-6" style={{ color }} />
            </div>
            <div className="igr:px-2.5 igr:py-1.5">
                <p className="igr:truncate igr:text-[12.5px] igr:font-semibold igr:text-[#111b21]">{store}</p>
                <p className="igr:truncate igr:text-[11.5px] igr:text-[#667781]">{gift}</p>
                <p className="igr:truncate igr:text-[11px] igr:text-[#667781]">{host}</p>
            </div>
        </div>
    );
}

/** El lado derecho con la vista previa y sus controles: qué pantalla y en qué dispositivo. */
export function ReferralPreviewAside({ title, description, data, inviteOnThanks = true, badge }: { title: string; description?: string; data: ReferralPreviewData; inviteOnThanks?: boolean; badge?: ReactNode }) {
    const { t } = useTranslation();
    const [view, setView] = useState<ShareView>('whatsapp');
    const [device, setDevice] = useState<PreviewDevice>('desktop');
    const shown: ShareView = view === 'thanks' && !inviteOnThanks ? 'account' : view;
    const options: { value: ShareView; label: string }[] = [
        { value: 'whatsapp', label: t('referrals.preview.views.whatsapp') },
        { value: 'account', label: t('referrals.preview.views.account') },
        ...(inviteOnThanks ? [{ value: 'thanks' as const, label: t('referrals.preview.views.thanks') }] : []),
    ];
    return (
        <aside className="igr:space-y-3 igr:xl:sticky igr:xl:top-4" aria-label={title}>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <div className="igr:min-w-0">
                    <h2 className="igr:flex igr:items-center igr:gap-2 igr:text-[13px] igr:font-semibold">
                        {title}
                        {badge}
                    </h2>
                    {description ? <p className="igr:text-caption igr:text-muted-foreground">{description}</p> : null}
                </div>
                {shown !== 'whatsapp' ? (
                    <SegmentedControl
                        size="sm"
                        iconOnly
                        label={t('referrals.preview.device')}
                        value={device}
                        onChange={setDevice}
                        options={[
                            { value: 'desktop', label: t('referrals.preview.desktop'), icon: Monitor },
                            { value: 'mobile', label: t('referrals.preview.mobile'), icon: Smartphone },
                        ]}
                    />
                ) : null}
            </div>
            <SegmentedControl size="sm" label={t('referrals.preview.view')} value={shown} onChange={setView} options={options} />
            <ReferralPreview view={shown} device={device} data={data} />
        </aside>
    );
}

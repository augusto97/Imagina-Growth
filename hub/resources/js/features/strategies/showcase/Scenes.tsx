import {
    Bot,
    Check,
    ChevronLeft,
    ChevronRight,
    CircleCheck,
    Clock,
    Copy,
    FileText,
    Gift,
    Mail,
    Megaphone,
    MessageCircle,
    Moon,
    Receipt,
    Send,
    ShoppingBag,
    Sparkles,
    Sun,
    UserCheck,
    Users,
    X,
    Zap,
    type LucideIcon,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import {
    Arrow,
    At,
    Avatar,
    Bar,
    Browser,
    Bubble,
    Card,
    Cta,
    Field,
    Ico,
    Note,
    Phone,
    Pill,
    Price,
    Product,
    ProductImage,
    SiteBody,
    Stars,
    Tile,
    useMoney,
    useNumber,
    useScope,
    WaButtons,
} from './kit';
import { cardFor, storyFor, type SceneKind, type SceneSpec, type StoryCard } from './scenes';

/*
 * Las maquetas de Estrategias: una por tipo de escena (`SceneKind`), dibujadas en el lienzo de 320 × 144 de `kit.tsx`.
 * Los primeros ~24 de alto a la izquierda quedan libres para la pastilla de «dónde lo ve» (Showcase). Los textos están
 * en `strategies.showcase`; las de tienda y servicios cambian con `useScope().variant` (sin carritos ni pedidos en
 * servicios).
 */

type SceneProps = { spec: SceneSpec };

const WA_TIME = '10:24';

/* ——— En tu web ——— */

/** El sitio de fondo en una ventana del navegador, con lo que se ponga encima. */
function Site({ dim = false, x = 22, w = 276, products = 4, children }: { dim?: boolean; x?: number; w?: number; products?: number; children?: ReactNode }) {
    return (
        <>
            <Browser x={x} y={26} w={w} h={130}>
                <SiteBody w={w - 2} h={117} dim={dim} products={products} />
            </Browser>
            {children}
        </>
    );
}

function PopupScene() {
    const { t } = useTranslation();
    const { variant } = useScope();
    const services = variant === 'services';
    return (
        <Site dim>
            <Card x={98} y={38} w={124} className="igr:flex igr:flex-col igr:items-center igr:gap-[4px] igr:px-[10px] igr:pt-[10px] igr:pb-[9px] igr:text-center">
                <At x={110} y={5} className="igr:text-muted-foreground">
                    <Ico icon={X} size={6} />
                </At>
                <Tile icon={Gift} size={17} />
                <p className="igr:text-[8px] igr:leading-[10px] igr:font-semibold igr:text-foreground">{services ? t('strategies.showcase.popup.titleServices') : t('strategies.showcase.popup.title')}</p>
                <p className="igr:text-[5.4px] igr:leading-[7px] igr:text-muted-foreground">{t('strategies.showcase.popup.body')}</p>
                <Field className="igr:mt-[2px] igr:w-full igr:text-left">{t('strategies.showcase.popup.field')}</Field>
                <Cta className="igr:w-full">{services ? t('strategies.showcase.popup.ctaServices') : t('strategies.showcase.popup.cta')}</Cta>
            </Card>
        </Site>
    );
}

const WHEEL = ['var(--primary)', 'color-mix(in oklch, var(--primary) 22%, var(--card))', 'var(--brand-2)', 'color-mix(in oklch, var(--brand-2) 22%, var(--card))', 'color-mix(in oklch, var(--primary) 70%, var(--card))', 'color-mix(in oklch, var(--brand-2) 45%, var(--card))'];

/** La ruleta: seis gajos con los colores de la marca y el indicador a la derecha. */
function Wheel({ size }: { size: number }) {
    const r = size / 2;
    const slices = WHEEL.length;
    const arc = (i: number) => {
        const a1 = (i / slices) * Math.PI * 2 - Math.PI / 2;
        const a2 = ((i + 1) / slices) * Math.PI * 2 - Math.PI / 2;
        return `M ${r} ${r} L ${r + r * Math.cos(a1)} ${r + r * Math.sin(a1)} A ${r} ${r} 0 0 1 ${r + r * Math.cos(a2)} ${r + r * Math.sin(a2)} Z`;
    };
    return (
        <svg width={size + 6} height={size} viewBox={`0 0 ${size + 6} ${size}`}>
            {WHEEL.map((fill, i) => (
                <path key={i} d={arc(i)} fill={fill} stroke="var(--card)" strokeWidth={0.8} />
            ))}
            <circle cx={r} cy={r} r={r * 0.2} fill="var(--card)" />
            <circle cx={r} cy={r} r={r * 0.1} fill="var(--primary)" />
            <path d={`M ${size + 5} ${r - 3.5} L ${size - 2} ${r} L ${size + 5} ${r + 3.5} Z`} fill="var(--foreground)" />
        </svg>
    );
}

function WheelScene() {
    const { t } = useTranslation();
    const services = useScope().variant === 'services';
    return (
        <Site dim>
            <Card x={70} y={36} w={180} className="igr:flex igr:items-center igr:gap-[10px] igr:p-[10px]">
                <Wheel size={66} />
                <div className="igr:flex igr:min-w-0 igr:flex-1 igr:flex-col igr:gap-[4px]">
                    <p className="igr:text-[8px] igr:leading-[10px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.wheel.title')}</p>
                    <p className="igr:text-[5.4px] igr:leading-[7px] igr:text-muted-foreground">{services ? t('strategies.showcase.wheel.bodyServices') : t('strategies.showcase.wheel.body')}</p>
                    <Field>{t('strategies.showcase.popup.field')}</Field>
                    <Cta>{t('strategies.showcase.wheel.cta')}</Cta>
                </div>
            </Card>
        </Site>
    );
}

function WaButtonScene() {
    const { t } = useTranslation();
    const { business } = useScope();
    return (
        <Site>
            <Card x={160} y={78} w={104} className="igr:flex igr:items-start igr:gap-[5px] igr:p-[6px]">
                <Avatar name={business || 'A'} size={13} index={3} />
                <div className="igr:min-w-0">
                    <p className="igr:text-[5.8px] igr:leading-[7.5px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.waButton.greeting')}</p>
                    <p className="igr:mt-[1px] igr:text-[5px] igr:leading-[6.5px] igr:text-muted-foreground">{t('strategies.showcase.waButton.reply')}</p>
                </div>
            </Card>
            <At x={268} y={110} w={22} h={22} className="igr:grid igr:place-items-center igr:rounded-full igr:bg-[#25d366] igr:text-white igr:shadow-[0_6px_14px_-4px_rgb(37_211_102/0.55)]">
                <Ico icon={MessageCircle} size={12} stroke={2.4} />
            </At>
        </Site>
    );
}

function QuizScene() {
    const { t } = useTranslation();
    const options = [t('strategies.showcase.quiz.a'), t('strategies.showcase.quiz.b'), t('strategies.showcase.quiz.c')];
    return (
        <Site dim>
            <Card x={96} y={34} w={128} className="igr:flex igr:flex-col igr:gap-[4px] igr:p-[9px]">
                <div className="igr:h-[3px] igr:overflow-hidden igr:rounded-full igr:bg-foreground/10">
                    <div className="igr:h-full igr:w-2/3 igr:rounded-full igr:bg-primary" />
                </div>
                <p className="igr:text-[5px] igr:leading-[6px] igr:text-muted-foreground">{t('strategies.showcase.quiz.step')}</p>
                <p className="igr:text-[7.5px] igr:leading-[9.5px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.quiz.question')}</p>
                {options.map((label, i) => (
                    <span
                        key={label}
                        className={cn(
                            'igr:flex igr:items-center igr:gap-[4px] igr:rounded-[4px] igr:border igr:px-[5px] igr:py-[3px] igr:text-[5.6px] igr:leading-[7px]',
                            i === 1 ? 'igr:border-primary igr:bg-primary/8 igr:font-semibold igr:text-foreground' : 'igr:border-border igr:text-muted-foreground',
                        )}
                    >
                        <span className={cn('igr:grid igr:size-[6px] igr:place-items-center igr:rounded-full igr:border', i === 1 ? 'igr:border-primary igr:bg-primary igr:text-primary-foreground' : 'igr:border-foreground/25')}>
                            {i === 1 ? <Ico icon={Check} size={4} stroke={3} /> : null}
                        </span>
                        {label}
                    </span>
                ))}
            </Card>
        </Site>
    );
}

function WebChatScene() {
    const { t } = useTranslation();
    const { variant } = useScope();
    const services = variant === 'services';
    return (
        <Site x={14} w={206} products={3}>
            <At x={192} y={16} w={114} h={124} className="igr:flex igr:flex-col igr:overflow-hidden igr:rounded-[9px] igr:border igr:border-border igr:bg-card igr:shadow-[0_10px_26px_-10px_rgb(30_27_75/0.4)] igr:dark:shadow-[0_10px_26px_-10px_rgb(0_0_0/0.7)]">
                <div className="igr:flex igr:items-center igr:gap-[4px] igr:bg-primary igr:px-[6px] igr:py-[5px] igr:text-primary-foreground">
                    <span className="igr:grid igr:size-[12px] igr:place-items-center igr:rounded-full igr:bg-white/25">
                        <Ico icon={Sparkles} size={6} />
                    </span>
                    <div className="igr:min-w-0">
                        <p className="igr:text-[6px] igr:leading-[7px] igr:font-semibold">{t('strategies.showcase.webChat.agent')}</p>
                        <p className="igr:flex igr:items-center igr:gap-[2px] igr:text-[4.6px] igr:leading-[6px] igr:opacity-85">
                            <span className="igr:size-[3px] igr:rounded-full igr:bg-emerald-300" />
                            {t('strategies.showcase.webChat.online')}
                        </p>
                    </div>
                </div>
                <div className="igr:flex igr:flex-1 igr:flex-col igr:gap-[4px] igr:p-[6px]">
                    <span className="igr:max-w-[85%] igr:self-start igr:rounded-[6px] igr:rounded-tl-[1.5px] igr:bg-muted igr:px-[5px] igr:py-[3px] igr:text-[5.6px] igr:leading-[7.5px] igr:text-foreground">
                        {t('strategies.showcase.webChat.hello')}
                    </span>
                    <span className="igr:max-w-[85%] igr:self-end igr:rounded-[6px] igr:rounded-tr-[1.5px] igr:bg-primary igr:px-[5px] igr:py-[3px] igr:text-[5.6px] igr:leading-[7.5px] igr:text-primary-foreground">
                        {services ? t('strategies.showcase.webChat.askServices') : t('strategies.showcase.webChat.ask')}
                    </span>
                    <span className="igr:max-w-[85%] igr:self-start igr:rounded-[6px] igr:rounded-tl-[1.5px] igr:bg-muted igr:px-[5px] igr:py-[3px] igr:text-[5.6px] igr:leading-[7.5px] igr:text-foreground">
                        {services ? t('strategies.showcase.webChat.answerServices') : t('strategies.showcase.webChat.answer')}
                    </span>
                </div>
                <div className="igr:flex igr:items-center igr:gap-[3px] igr:border-t igr:border-border igr:px-[5px] igr:py-[4px]">
                    <span className="igr:flex-1 igr:truncate igr:text-[5.2px] igr:text-muted-foreground">{t('strategies.showcase.webChat.input')}</span>
                    <span className="igr:grid igr:size-[11px] igr:place-items-center igr:rounded-full igr:bg-primary igr:text-primary-foreground">
                        <Ico icon={Send} size={5.5} />
                    </span>
                </div>
            </At>
        </Site>
    );
}

function BackInStockScene() {
    const { t } = useTranslation();
    return (
        <>
            <Browser x={18} y={26} w={214} h={130}>
                <div className="igr:absolute igr:inset-0 igr:flex igr:gap-[9px] igr:p-[9px]">
                    <div className="igr:relative igr:shrink-0">
                        <ProductImage hue={1} style={{ width: 82, height: 86 }} />
                        <Pill className="igr:absolute igr:top-[4px] igr:left-[4px] igr:bg-foreground/75 igr:text-background">{t('strategies.showcase.backInStock.soldOut')}</Pill>
                    </div>
                    <div className="igr:flex igr:min-w-0 igr:flex-1 igr:flex-col igr:gap-[4px] igr:pt-[2px]">
                        <Bar w="85%" h={5} className="igr:bg-foreground/25" />
                        <Bar w="60%" h={3} />
                        <Price cop={129900} className="igr:text-[7px] igr:text-foreground" />
                        <div className="igr:mt-[3px] igr:flex igr:flex-col igr:gap-[3px] igr:rounded-[5px] igr:bg-muted/80 igr:p-[5px]">
                            <p className="igr:text-[5.8px] igr:leading-[7.5px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.backInStock.title')}</p>
                            <Field>{t('strategies.showcase.popup.field')}</Field>
                            <Cta>{t('strategies.showcase.backInStock.cta')}</Cta>
                        </div>
                    </div>
                </div>
            </Browser>
            <Arrow from={[200, 96]} to={[238, 76]} bend={10} />
            <Card x={222} y={48} w={88} className="igr:flex igr:items-start igr:gap-[5px] igr:p-[6px]">
                <span className="igr:grid igr:size-[13px] igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-[#25d366] igr:text-white">
                    <Ico icon={MessageCircle} size={7} stroke={2.4} />
                </span>
                <div className="igr:min-w-0">
                    <p className="igr:text-[6px] igr:leading-[7.5px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.backInStock.notice')}</p>
                    <p className="igr:mt-[1px] igr:text-[5px] igr:leading-[6.5px] igr:text-muted-foreground">{t('strategies.showcase.backInStock.noticeBody')}</p>
                </div>
            </Card>
        </>
    );
}

function RewardsScene() {
    const { t } = useTranslation();
    const number = useNumber();
    return (
        <Site>
            <At x={182} y={24} w={112} className="igr:overflow-hidden igr:rounded-[9px] igr:border igr:border-border igr:bg-card igr:shadow-[0_10px_26px_-10px_rgb(30_27_75/0.4)] igr:dark:shadow-[0_10px_26px_-10px_rgb(0_0_0/0.7)]">
                <div className="igr:brand-gradient igr:px-[7px] igr:py-[6px] igr:text-primary-foreground">
                    <p className="igr:text-[5px] igr:leading-[6px] igr:opacity-85">{t('strategies.showcase.rewards.level')}</p>
                    <p className="igr:text-[10px] igr:leading-[12px] igr:font-semibold igr:tabular-nums">{t('strategies.showcase.rewards.points', { points: number(1250) })}</p>
                    <div className="igr:mt-[3px] igr:h-[3px] igr:overflow-hidden igr:rounded-full igr:bg-white/30">
                        <div className="igr:h-full igr:w-[72%] igr:rounded-full igr:bg-white" />
                    </div>
                    <p className="igr:mt-[2px] igr:text-[4.8px] igr:leading-[6px] igr:opacity-85">{t('strategies.showcase.rewards.next', { points: number(250) })}</p>
                </div>
                <div className="igr:flex igr:flex-col igr:gap-[4px] igr:p-[6px]">
                    <div className="igr:flex igr:items-center igr:gap-[4px]">
                        <Tile icon={Gift} size={12} />
                        <span className="igr:flex-1 igr:truncate igr:text-[5.6px] igr:font-medium igr:text-foreground">{t('strategies.showcase.rewards.reward')}</span>
                        <Pill className="igr:bg-primary igr:text-primary-foreground">{t('strategies.showcase.rewards.redeem')}</Pill>
                    </div>
                    <div className="igr:flex igr:items-center igr:gap-[4px]">
                        <Tile icon={Sparkles} size={12} tone="amber" />
                        <span className="igr:flex-1 igr:truncate igr:text-[5.6px] igr:text-muted-foreground">{t('strategies.showcase.rewards.earn')}</span>
                    </div>
                </div>
            </At>
            <At x={232} y={124} className="igr:brand-gradient igr:flex igr:items-center igr:gap-[3px] igr:rounded-full igr:px-[6px] igr:py-[3.5px] igr:text-[5.6px] igr:font-semibold igr:text-primary-foreground igr:shadow-md">
                <Ico icon={Gift} size={6.5} />
                {t('strategies.showcase.rewards.launcher')}
            </At>
        </Site>
    );
}

function ReferralScene() {
    const { t } = useTranslation();
    return (
        <Site dim>
            <Card x={94} y={34} w={132} className="igr:flex igr:flex-col igr:items-center igr:gap-[4px] igr:p-[9px] igr:text-center">
                <div className="igr:flex igr:items-center igr:gap-[5px]">
                    <Avatar name={t('strategies.showcase.customer')} size={16} index={0} />
                    <span className="igr:h-px igr:w-[10px] igr:border-t igr:border-dashed igr:border-foreground/30" />
                    <Tile icon={Gift} size={14} />
                    <span className="igr:h-px igr:w-[10px] igr:border-t igr:border-dashed igr:border-foreground/30" />
                    <Avatar name={t('strategies.showcase.friend')} size={16} index={1} />
                </div>
                <p className="igr:mt-[2px] igr:text-[8px] igr:leading-[10px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.referral.title')}</p>
                <p className="igr:text-[5.4px] igr:leading-[7px] igr:text-muted-foreground">{t('strategies.showcase.referral.body')}</p>
                <div className="igr:mt-[2px] igr:flex igr:w-full igr:items-center igr:gap-[3px] igr:rounded-[4px] igr:border igr:border-border igr:p-[2.5px] igr:pl-[5px]">
                    <Bar w="100%" h={3} className="igr:flex-1" />
                    <span className="igr:flex igr:items-center igr:gap-[2px] igr:rounded-[3px] igr:bg-primary igr:px-[4px] igr:py-[2px] igr:text-[5px] igr:font-semibold igr:text-primary-foreground">
                        <Ico icon={Copy} size={5} />
                        {t('strategies.showcase.referral.copy')}
                    </span>
                </div>
            </Card>
        </Site>
    );
}

function ReviewsScene() {
    const { t } = useTranslation();
    const number = useNumber();
    const services = useScope().variant === 'services';
    const bars = [78, 14, 5, 2, 1];
    return (
        <Browser x={18} y={26} w={284} h={130}>
            <div className="igr:absolute igr:inset-0 igr:flex igr:gap-[10px] igr:p-[10px]">
                <div className="igr:flex igr:w-[74px] igr:shrink-0 igr:flex-col igr:gap-[3px]">
                    <p className="igr:text-[5.4px] igr:font-semibold igr:text-muted-foreground">{t('strategies.showcase.reviews.title')}</p>
                    <p className="igr:text-[15px] igr:leading-[16px] igr:font-semibold igr:text-foreground igr:tabular-nums">4,8</p>
                    <Stars size={6} />
                    <p className="igr:text-[5px] igr:text-muted-foreground">{t('strategies.showcase.reviews.count', { count: 128, formatted: number(128) })}</p>
                    <div className="igr:mt-[2px] igr:flex igr:flex-col igr:gap-[2px]">
                        {bars.map((pct, i) => (
                            <div key={i} className="igr:h-[2.5px] igr:overflow-hidden igr:rounded-full igr:bg-foreground/10">
                                <div className="igr:h-full igr:rounded-full igr:bg-amber-400" style={{ width: `${pct}%` }} />
                            </div>
                        ))}
                    </div>
                </div>
                <div className="igr:grid igr:min-w-0 igr:flex-1 igr:grid-cols-2 igr:gap-[6px]">
                    {[0, 1].map((i) => (
                        <div key={i} className="igr:flex igr:flex-col igr:gap-[3px] igr:rounded-[5px] igr:border igr:border-border igr:p-[6px]">
                            <div className="igr:flex igr:items-center igr:gap-[3px]">
                                <Avatar name={i === 0 ? t('strategies.showcase.customer') : t('strategies.showcase.friend')} size={11} index={i} />
                                <Bar w={30} h={3} className="igr:bg-foreground/20" />
                            </div>
                            <Stars size={5} filled={i === 0 ? 5 : 4} />
                            <Bar w="95%" h={2.5} />
                            <Bar w="80%" h={2.5} />
                            {i === 0 ? (
                                <div className="igr:mt-[1px] igr:flex igr:gap-[3px]">
                                    <ProductImage hue={2} style={{ width: 22, height: 22 }} />
                                    <ProductImage hue={5} style={{ width: 22, height: 22 }} />
                                </div>
                            ) : (
                                <Bar w="60%" h={2.5} />
                            )}
                            <span className="igr:mt-auto igr:inline-flex igr:items-center igr:gap-[2px] igr:text-[4.6px] igr:font-medium igr:text-success">
                                <Ico icon={CircleCheck} size={5} />
                                {services ? t('strategies.showcase.reviews.verifiedServices') : t('strategies.showcase.reviews.verified')}
                            </span>
                        </div>
                    ))}
                </div>
            </div>
        </Browser>
    );
}

function QuoteScene() {
    const { t } = useTranslation();
    const money = useMoney();
    return (
        <Site dim>
            <Card x={84} y={32} w={152} className="igr:flex igr:flex-col igr:gap-[4px] igr:p-[9px]">
                <p className="igr:text-[7.5px] igr:leading-[9.5px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.quote.title')}</p>
                <div className="igr:grid igr:grid-cols-2 igr:gap-[3px]">
                    {[t('strategies.showcase.quote.optionA'), t('strategies.showcase.quote.optionB')].map((label, i) => (
                        <span
                            key={label}
                            className={cn(
                                'igr:truncate igr:rounded-[4px] igr:border igr:px-[4px] igr:py-[3px] igr:text-center igr:text-[5.4px] igr:leading-[7px]',
                                i === 0 ? 'igr:border-primary igr:bg-primary/8 igr:font-semibold igr:text-foreground' : 'igr:border-border igr:text-muted-foreground',
                            )}
                        >
                            {label}
                        </span>
                    ))}
                </div>
                <div className="igr:flex igr:items-center igr:justify-between igr:text-[5.2px] igr:text-muted-foreground">
                    <span>{t('strategies.showcase.quote.size')}</span>
                    <span className="igr:font-semibold igr:text-foreground igr:tabular-nums">80 m²</span>
                </div>
                <div className="igr:relative igr:h-[3px] igr:rounded-full igr:bg-foreground/10">
                    <div className="igr:h-full igr:w-[55%] igr:rounded-full igr:bg-primary" />
                    <span className="igr:absolute igr:top-1/2 igr:left-[55%] igr:size-[7px] igr:-translate-x-1/2 igr:-translate-y-1/2 igr:rounded-full igr:border-[1.5px] igr:border-primary igr:bg-card" />
                </div>
                <div className="igr:mt-[2px] igr:flex igr:items-center igr:justify-between igr:rounded-[5px] igr:bg-brand-soft igr:px-[6px] igr:py-[4px]">
                    <span className="igr:text-[5.2px] igr:text-brand-soft-foreground">{t('strategies.showcase.quote.result')}</span>
                    <span className="igr:text-[8.5px] igr:font-semibold igr:text-foreground igr:tabular-nums">{money(350000)}</span>
                </div>
                <Cta>{t('strategies.showcase.quote.cta')}</Cta>
            </Card>
        </Site>
    );
}

/** Un celular genérico (no WhatsApp) con una página adentro. */
function Device({ x, y, w, h, children }: { x: number; y: number; w: number; h: number; children: ReactNode }) {
    return (
        <At x={x} y={y} w={w} h={h} className="igr:overflow-hidden igr:rounded-[15px] igr:border-[3.5px] igr:border-slate-900 igr:bg-card igr:shadow-[0_10px_26px_-10px_rgb(30_27_75/0.4)] igr:dark:border-slate-600">
            {children}
        </At>
    );
}

function LandingScene() {
    const { t } = useTranslation();
    const shares: [LucideIcon, string][] = [
        [MessageCircle, t('strategies.showcase.landing.whatsapp')],
        [Users, t('strategies.showcase.landing.social')],
        [Zap, t('strategies.showcase.landing.qr')],
    ];
    return (
        <>
            <Card x={22} y={40} w={124} className="igr:flex igr:flex-col igr:gap-[4px] igr:p-[7px]">
                <p className="igr:text-[6.4px] igr:leading-[8px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.landing.share')}</p>
                {shares.map(([icon, label]) => (
                    <span key={label} className="igr:flex igr:items-center igr:gap-[4px] igr:text-[5.6px] igr:text-muted-foreground">
                        <Tile icon={icon} size={11} />
                        {label}
                    </span>
                ))}
            </Card>
            <Arrow from={[146, 70]} to={[184, 62]} bend={-8} />
            <Device x={190} y={12} w={112} h={160}>
                <div className="igr:h-[38px] igr:bg-gradient-to-br igr:from-teal-200 igr:to-sky-200 igr:dark:from-teal-400/30 igr:dark:to-sky-400/30" />
                <div className="igr:flex igr:flex-col igr:gap-[4px] igr:p-[7px]">
                    <p className="igr:text-[7.5px] igr:leading-[9px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.landing.title')}</p>
                    <Bar w="90%" h={3} />
                    <Bar w="70%" h={3} />
                    <Field className="igr:mt-[2px]">{t('strategies.showcase.landing.name')}</Field>
                    <Field>{t('strategies.showcase.popup.field')}</Field>
                    <Cta>{t('strategies.showcase.landing.cta')}</Cta>
                </div>
            </Device>
        </>
    );
}

function RecommendScene() {
    const { t } = useTranslation();
    return (
        <Browser x={18} y={26} w={284} h={130}>
            <div className="igr:absolute igr:inset-0 igr:p-[9px]">
                <div className="igr:flex igr:gap-[8px]">
                    <ProductImage hue={0} style={{ width: 46, height: 40 }} />
                    <div className="igr:flex igr:flex-1 igr:flex-col igr:gap-[3px] igr:pt-[2px]">
                        <Bar w="45%" h={4.5} className="igr:bg-foreground/25" />
                        <Bar w="30%" h={3} />
                        <Price cop={129900} className="igr:text-[6.5px] igr:text-foreground" />
                    </div>
                </div>
                <p className="igr:mt-[7px] igr:mb-[4px] igr:flex igr:items-center igr:gap-[3px] igr:text-[6px] igr:font-semibold igr:text-foreground">
                    <Ico icon={Sparkles} size={6} className="igr:text-primary" />
                    {t('strategies.showcase.recommend.title')}
                </p>
                <div className="igr:flex igr:gap-[6px]">
                    {[1, 2, 3, 4, 5].map((hue, i) => (
                        <div key={hue} className={cn('igr:rounded-[5px] igr:p-[2px]', i === 0 && 'igr:ring-1 igr:ring-primary/50')}>
                            <Product hue={hue} cop={[59900, 89900, 39900, 74900, 99900][i] ?? 59900} w={46} imageH={34} />
                        </div>
                    ))}
                </div>
            </div>
        </Browser>
    );
}

function BannerScene() {
    const { t } = useTranslation();
    const money = useMoney();
    return (
        <Browser x={22} y={26} w={276} h={130}>
            <div className="igr:flex igr:h-[17px] igr:items-center igr:justify-center igr:gap-[6px] igr:bg-primary igr:px-[8px] igr:text-primary-foreground">
                <span data-part="price" className="igr:text-[5.8px] igr:font-semibold">
                    {t('strategies.showcase.banner.text', { amount: money(30000) })}
                </span>
                <span className="igr:h-[3px] igr:w-[44px] igr:overflow-hidden igr:rounded-full igr:bg-white/30">
                    <span className="igr:block igr:h-full igr:w-[75%] igr:rounded-full igr:bg-white" />
                </span>
            </div>
            <div className="igr:relative igr:h-[100px]">
                <SiteBody w={274} h={100} />
            </div>
        </Browser>
    );
}

/* ——— Por WhatsApp ——— */

/** Lo que va pegado al mensaje (dentro de la burbuja, arriba del texto). */
function StoryCardView({ card, story }: { card: StoryCard; story: string }) {
    const { t, i18n } = useTranslation();
    const box = 'igr:mb-[3px] igr:rounded-[4px] igr:bg-[#f0f2f5]';
    switch (card) {
        case 'cart':
            return (
                <div data-part="cart" className={cn(box, 'igr:flex igr:items-center igr:gap-[4px] igr:p-[3px]')}>
                    <span className="igr:flex">
                        <ProductImage hue={0} style={{ width: 15, height: 15 }} />
                        <ProductImage hue={1} className="igr:-ml-[5px] igr:ring-1 igr:ring-[#f0f2f5]" style={{ width: 15, height: 15 }} />
                    </span>
                    <span className="igr:flex-1 igr:text-[5.2px] igr:leading-[6.5px] igr:text-[#667781]">{t('strategies.showcase.cards.cartItems')}</span>
                    <Price cop={219800} className="igr:text-[6px] igr:text-[#111b21]" />
                </div>
            );
        case 'pay':
            return (
                <div data-part="order" className={cn(box, 'igr:flex igr:items-center igr:gap-[4px] igr:p-[4px]')}>
                    <span className="igr:grid igr:size-[13px] igr:place-items-center igr:rounded-[3px] igr:bg-white igr:text-[#008069]">
                        <Ico icon={Receipt} size={7} />
                    </span>
                    <span className="igr:flex-1 igr:text-[5.2px] igr:leading-[6.5px] igr:text-[#667781]">{t('strategies.showcase.cards.order')}</span>
                    <Price cop={184900} className="igr:text-[6px] igr:text-[#111b21]" />
                </div>
            );
        case 'product':
            return (
                <div className="igr:mb-[3px]">
                    <ProductImage hue={story.length} style={{ height: 34 }} />
                    <div className="igr:mt-[2px] igr:flex igr:items-center igr:justify-between">
                        <span className="igr:h-[3px] igr:w-[40%] igr:rounded-full igr:bg-[#111b21]/15" />
                        <Price cop={89900} className="igr:text-[6px] igr:text-[#111b21]" />
                    </div>
                </div>
            );
        case 'coupon':
            return (
                <div className={cn('igr:mb-[3px] igr:flex igr:flex-col igr:items-center igr:rounded-[4px] igr:border igr:border-dashed igr:border-[#008069]/60 igr:bg-[#e7f6f1] igr:py-[3px]')}>
                    <span className="igr:text-[7px] igr:leading-[8.5px] igr:font-bold igr:text-[#00684f]">{t('strategies.showcase.cards.coupon')}</span>
                    <span className="igr:font-mono igr:text-[5px] igr:tracking-wider igr:text-[#00684f]/80">{t('strategies.showcase.cards.code')}</span>
                </div>
            );
        case 'stars':
            return (
                <div className={cn(box, 'igr:flex igr:flex-col igr:items-center igr:gap-[1px] igr:py-[3px]')}>
                    <Stars size={8} />
                    <span className="igr:text-[4.8px] igr:text-[#667781]">{t('strategies.showcase.cards.rate')}</span>
                </div>
            );
        case 'event':
            return (
                <div className={cn(box, 'igr:flex igr:items-center igr:gap-[4px] igr:p-[3px]')}>
                    <span className="igr:flex igr:w-[16px] igr:flex-col igr:items-center igr:overflow-hidden igr:rounded-[3px] igr:bg-white">
                        <span className="igr:w-full igr:bg-[#e5484d] igr:text-center igr:text-[3.8px] igr:leading-[5px] igr:font-semibold igr:text-white igr:uppercase">{t('strategies.showcase.cards.month')}</span>
                        <span className="igr:text-[7px] igr:leading-[9px] igr:font-bold igr:text-[#111b21]">18</span>
                    </span>
                    <span className="igr:flex igr:min-w-0 igr:flex-col">
                        <span className="igr:text-[5.4px] igr:leading-[7px] igr:font-semibold igr:text-[#111b21]">{t('strategies.showcase.cards.when')}</span>
                        <span className="igr:text-[4.8px] igr:leading-[6px] igr:text-[#667781]">{t('strategies.showcase.cards.where')}</span>
                    </span>
                </div>
            );
        case 'property':
            return (
                <div className="igr:mb-[3px]">
                    <div className="igr:relative igr:h-[32px] igr:overflow-hidden igr:rounded-[4px] igr:bg-gradient-to-b igr:from-sky-200 igr:to-emerald-100">
                        <span className="igr:absolute igr:bottom-0 igr:left-[18%] igr:h-[16px] igr:w-[34%] igr:bg-white/85" />
                        <span className="igr:absolute igr:bottom-[16px] igr:left-[15%] igr:h-0 igr:w-0 igr:border-x-[13px] igr:border-b-[9px] igr:border-x-transparent igr:border-b-white/85" />
                        <span className="igr:absolute igr:right-[14%] igr:bottom-0 igr:h-[22px] igr:w-[26%] igr:bg-white/60" />
                    </div>
                    <span className="igr:mt-[2px] igr:block igr:text-[5px] igr:leading-[6.5px] igr:text-[#667781]">{t('strategies.showcase.cards.property')}</span>
                </div>
            );
        case 'doc': {
            const name = i18n.exists(`strategies.showcase.stories.${story}.doc`) ? t(`strategies.showcase.stories.${story}.doc`) : t('strategies.showcase.cards.doc');
            return (
                <div className={cn(box, 'igr:flex igr:items-center igr:gap-[4px] igr:p-[4px]')}>
                    <span className="igr:grid igr:size-[13px] igr:place-items-center igr:rounded-[3px] igr:bg-[#e5484d] igr:text-white">
                        <Ico icon={FileText} size={7} />
                    </span>
                    <span className="igr:flex igr:min-w-0 igr:flex-col">
                        <span className="igr:truncate igr:text-[5.4px] igr:leading-[7px] igr:font-semibold igr:text-[#111b21]">{name}</span>
                        <span className="igr:text-[4.6px] igr:leading-[6px] igr:text-[#667781]">{t('strategies.showcase.cards.docMeta')}</span>
                    </span>
                </div>
            );
        }
        default:
            return null;
    }
}

/** La historia: lo que pasó (a la izquierda) → el mensaje que le llega (en el celular). */
function MessageScene({ spec }: SceneProps) {
    const { t, i18n } = useTranslation();
    const { variant } = useScope();
    const key = storyFor(spec, variant) ?? 'abandoned_cart';
    const base = `strategies.showcase.stories.${key}`;
    const card = cardFor(spec, variant);
    const buttons =
        card === 'buttons'
            ? [t(`${base}.b1`), t(`${base}.b2`)].slice(0, spec.buttons ?? 1)
            : i18n.exists(`${base}.cta`)
              ? [t(`${base}.cta`)]
              : [];
    return (
        <>
            <Note x={18} y={46} w={124} title={t(`${base}.trigger`)} sub={t(`${base}.when`)} />
            {spec.ai ? (
                <At x={18} y={84} className="igr:flex igr:items-center igr:gap-[3px] igr:rounded-full igr:bg-card/90 igr:px-[5px] igr:py-[2.5px] igr:text-[5.2px] igr:font-medium igr:text-muted-foreground igr:ring-1 igr:ring-border">
                    <Ico icon={Sparkles} size={6} className="igr:text-primary" />
                    {t('strategies.showcase.aiReads')}
                </At>
            ) : null}
            <Arrow from={[142, 62]} to={[186, 58]} bend={-10} />
            <Phone x={192} y={10}>
                <Bubble time={WA_TIME} ai={spec.ai} aiLabel={t('strategies.showcase.ai')}>
                    <StoryCardView card={card} story={key} />
                    {t(`${base}.message`)}
                </Bubble>
                {buttons.length > 0 ? <WaButtons labels={buttons} /> : null}
            </Phone>
        </>
    );
}

function NpsScene() {
    const { t } = useTranslation();
    const { variant } = useScope();
    const services = variant === 'services';
    const color = (n: number) => (n <= 6 ? 'igr:bg-rose-100 igr:text-rose-800' : n <= 8 ? 'igr:bg-amber-100 igr:text-amber-800' : 'igr:bg-emerald-100 igr:text-emerald-800');
    return (
        <>
            <Note x={18} y={46} w={124} title={services ? t('strategies.showcase.nps.triggerServices') : t('strategies.showcase.nps.trigger')} sub={t('strategies.showcase.nps.when')} />
            <Arrow from={[142, 62]} to={[186, 58]} bend={-10} />
            <Phone x={192} y={10}>
                <Bubble time={WA_TIME}>
                    {t('strategies.showcase.nps.question')}
                    <span className="igr:mt-[3px] igr:grid igr:grid-cols-11 igr:gap-[1px]">
                        {Array.from({ length: 11 }, (_, n) => (
                            <span key={n} className={cn('igr:rounded-[1.5px] igr:text-center igr:text-[4.2px] igr:leading-[6px] igr:font-semibold', n === 9 ? 'igr:bg-[#008069] igr:text-white' : color(n))}>
                                {n}
                            </span>
                        ))}
                    </span>
                </Bubble>
                <Bubble from="customer" time={WA_TIME}>
                    {t('strategies.showcase.nps.answer')}
                </Bubble>
            </Phone>
        </>
    );
}

function MapReviewsScene() {
    const { t } = useTranslation();
    const { business } = useScope();
    return (
        <>
            <Card x={18} y={34} w={128} className="igr:overflow-hidden">
                <div className="igr:relative igr:h-[40px] igr:bg-[#e8efe6] igr:dark:bg-emerald-400/15">
                    <svg className="igr:absolute igr:inset-0 igr:text-white/90 igr:dark:text-white/15" width="128" height="40" viewBox="0 0 128 40" fill="none">
                        <path d="M0 28 L128 18 M38 0 L52 40 M86 0 L78 40 M0 9 L128 6" stroke="currentColor" strokeWidth="3" />
                    </svg>
                    <span className="igr:absolute igr:top-[9px] igr:left-[58px] igr:grid igr:size-[13px] igr:place-items-center igr:rounded-full igr:rounded-br-none igr:bg-rose-500 igr:text-white igr:shadow-sm igr:[transform:rotate(45deg)]">
                        <span className="igr:size-[4px] igr:rounded-full igr:bg-white" />
                    </span>
                </div>
                <div className="igr:flex igr:flex-col igr:gap-[3px] igr:p-[6px]">
                    <p className="igr:truncate igr:text-[6.5px] igr:leading-[8px] igr:font-semibold igr:text-foreground">{business}</p>
                    <span className="igr:flex igr:items-center igr:gap-[3px] igr:text-[5.4px] igr:font-semibold igr:text-foreground igr:tabular-nums">
                        4,9 <Stars size={5.5} />
                    </span>
                    <span className="igr:mt-[1px] igr:rounded-[4px] igr:border igr:border-border igr:py-[2.5px] igr:text-center igr:text-[5.4px] igr:font-semibold igr:text-primary">{t('strategies.showcase.mapReviews.write')}</span>
                </div>
            </Card>
            <Arrow from={[190, 98]} to={[150, 84]} bend={8} />
            <Phone x={192} y={10}>
                <Bubble time={WA_TIME}>{t('strategies.showcase.mapReviews.message')}</Bubble>
                <WaButtons labels={[t('strategies.showcase.mapReviews.cta')]} />
            </Phone>
        </>
    );
}

function CampaignScene() {
    const { t } = useTranslation();
    const { variant } = useScope();
    const number = useNumber();
    const services = variant === 'services';
    return (
        <>
            <Card x={18} y={36} w={128} className="igr:flex igr:flex-col igr:gap-[5px] igr:p-[7px]">
                <p className="igr:text-[5px] igr:font-semibold igr:tracking-wide igr:text-muted-foreground igr:uppercase">{t('strategies.showcase.campaign.to')}</p>
                <div className="igr:flex igr:items-center igr:gap-[4px]">
                    <span className="igr:flex">
                        {[0, 1, 2].map((i) => (
                            <Avatar key={i} name={['L', 'C', 'S'][i] ?? ''} size={11} index={i} className={i > 0 ? 'igr:-ml-[3px]' : undefined} />
                        ))}
                    </span>
                    <span className="igr:min-w-0">
                        <span className="igr:block igr:truncate igr:text-[6px] igr:leading-[7.5px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.campaign.segment')}</span>
                        <span className="igr:block igr:text-[5px] igr:leading-[6.5px] igr:text-muted-foreground">{t('strategies.showcase.campaign.people', { count: 860, formatted: number(860) })}</span>
                    </span>
                </div>
                <span className="igr:flex igr:items-center igr:gap-[3px] igr:text-[5.4px] igr:text-muted-foreground">
                    <Ico icon={Clock} size={6} />
                    {t('strategies.showcase.campaign.when')}
                </span>
                <span className="igr:flex igr:items-center igr:gap-[3px] igr:text-[5.4px] igr:font-medium igr:text-success">
                    <Ico icon={CircleCheck} size={6} />
                    {t('strategies.showcase.campaign.legal')}
                </span>
            </Card>
            <Arrow from={[146, 62]} to={[186, 58]} bend={-10} />
            <Phone x={192} y={10}>
                <Bubble time={WA_TIME}>
                    <span className="igr:mb-[3px] igr:block igr:h-[30px] igr:rounded-[4px] igr:brand-gradient" />
                    {services ? t('strategies.showcase.campaign.messageServices') : t('strategies.showcase.campaign.message')}
                </Bubble>
                <WaButtons labels={[t('strategies.showcase.campaign.cta')]} />
            </Phone>
        </>
    );
}

function TemplatesScene() {
    const { t } = useTranslation();
    const cards = [
        { x: 36, y: 42, status: 'review' },
        { x: 192, y: 42, status: 'approved' },
        { x: 114, y: 30, status: 'approved' },
    ] as const;
    return (
        <>
            {cards.map((c, i) => (
                <Card key={i} x={c.x} y={c.y} w={92} className="igr:overflow-hidden">
                    <div className="igr:flex igr:flex-col igr:gap-[2px] igr:bg-[#efeae2] igr:p-[5px]">
                        <span className="igr:flex igr:w-[88%] igr:flex-col igr:gap-[2px] igr:rounded-[5px] igr:rounded-tl-[1.5px] igr:bg-white igr:p-[4px]">
                            {i === 2 ? <span className="igr:h-[18px] igr:rounded-[3px] igr:brand-gradient" /> : null}
                            <span className="igr:h-[2.5px] igr:w-[90%] igr:rounded-full igr:bg-[#111b21]/15" />
                            <span className="igr:h-[2.5px] igr:w-[70%] igr:rounded-full igr:bg-[#111b21]/15" />
                            <span className="igr:h-[2.5px] igr:w-[80%] igr:rounded-full igr:bg-[#111b21]/15" />
                        </span>
                        <span className="igr:w-[88%] igr:rounded-[4px] igr:bg-white igr:py-[2px] igr:text-center igr:text-[4.8px] igr:font-medium igr:text-[#027eb5]">{t('strategies.showcase.templates.button')}</span>
                    </div>
                    {/* La tarjeta de la izquierda queda medio tapada: su estado va al lado que se ve. */}
                    <div className={cn('igr:flex igr:items-center igr:justify-between igr:gap-[3px] igr:px-[5px] igr:py-[4px]', i === 0 && 'igr:flex-row-reverse')}>
                        <Bar w={34} h={3} className="igr:bg-foreground/20" />
                        <Pill className={c.status === 'approved' ? 'igr:bg-success/12 igr:text-success' : 'igr:bg-warning/12 igr:text-warning'}>
                            {c.status === 'approved' ? t('strategies.showcase.templates.approved') : t('strategies.showcase.templates.review')}
                        </Pill>
                    </div>
                </Card>
            ))}
        </>
    );
}

function QrCode({ size }: { size: number }) {
    const n = 21;
    const cell = size / n;
    const finder = (x: number, y: number) => x < 7 && y < 7;
    const inFinder = (x: number, y: number) => finder(x, y) || finder(n - 1 - x, y) || finder(x, n - 1 - y);
    const finderDark = (x: number, y: number) => {
        const fx = x < 7 ? x : x > n - 8 ? n - 1 - x : x;
        const fy = y < 7 ? y : y > n - 8 ? n - 1 - y : y;
        const ring = fx === 0 || fx === 6 || fy === 0 || fy === 6;
        const core = fx >= 2 && fx <= 4 && fy >= 2 && fy <= 4;
        return ring || core;
    };
    const cells: [number, number][] = [];
    for (let y = 0; y < n; y++) {
        for (let x = 0; x < n; x++) {
            const dark = inFinder(x, y) ? finderDark(x, y) : (x * 7 + y * 13 + x * y * 3) % 5 < 2;
            if (dark) cells.push([x, y]);
        }
    }
    return (
        <svg width={size} height={size} viewBox={`0 0 ${size} ${size}`} className="igr:text-foreground">
            {cells.map(([x, y]) => (
                <rect key={`${x}-${y}`} x={x * cell} y={y * cell} width={cell + 0.05} height={cell + 0.05} fill="currentColor" />
            ))}
        </svg>
    );
}

function QrScene() {
    const { t } = useTranslation();
    return (
        <>
            <Card x={34} y={30} w={100} className="igr:flex igr:flex-col igr:items-center igr:gap-[4px] igr:p-[8px] igr:text-center">
                <p className="igr:text-[7px] igr:leading-[8.5px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.qr.title')}</p>
                <span className="igr:rounded-[4px] igr:bg-card igr:p-[3px] igr:ring-1 igr:ring-border">
                    <QrCode size={52} />
                </span>
                <p className="igr:flex igr:items-center igr:gap-[2px] igr:text-[5.2px] igr:text-muted-foreground">
                    <Ico icon={MessageCircle} size={5.5} className="igr:text-[#1fa855]" />
                    {t('strategies.showcase.qr.body')}
                </p>
            </Card>
            <Arrow from={[136, 76]} to={[186, 62]} bend={-6} />
            <Phone x={192} y={10}>
                <Bubble from="customer" time={WA_TIME}>
                    {t('strategies.showcase.qr.message')}
                </Bubble>
                <Bubble time={WA_TIME}>{t('strategies.showcase.qr.reply')}</Bubble>
            </Phone>
        </>
    );
}

/* ——— En tus chats ——— */

function AiChatScene() {
    const { t } = useTranslation();
    const { variant } = useScope();
    const services = variant === 'services';
    return (
        <>
            <Card x={18} y={40} w={128} className="igr:flex igr:flex-col igr:gap-[5px] igr:p-[7px]">
                <div className="igr:flex igr:items-center igr:gap-[5px]">
                    <Tile icon={Bot} size={16} tone="brand" />
                    <div className="igr:min-w-0">
                        <p className="igr:text-[6.4px] igr:leading-[8px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.aiChat.agent')}</p>
                        <p className="igr:text-[5px] igr:leading-[6.5px] igr:text-muted-foreground">{t('strategies.showcase.aiChat.speed')}</p>
                    </div>
                </div>
                <div className="igr:flex igr:flex-wrap igr:gap-[3px]">
                    <Pill className="igr:bg-brand-soft igr:text-brand-soft-foreground">{services ? t('strategies.showcase.aiChat.skillServices') : t('strategies.showcase.aiChat.skill')}</Pill>
                    <Pill className="igr:bg-muted igr:text-muted-foreground">{t('strategies.showcase.aiChat.handoff')}</Pill>
                </div>
            </Card>
            <Arrow from={[146, 62]} to={[186, 58]} bend={-10} />
            <Phone x={192} y={10}>
                <Bubble from="customer" time={WA_TIME}>
                    {services ? t('strategies.showcase.aiChat.askServices') : t('strategies.showcase.aiChat.ask')}
                </Bubble>
                <Bubble time={WA_TIME} ai aiLabel={t('strategies.showcase.aiChat.label')}>
                    {services ? (
                        t('strategies.showcase.aiChat.answerServices')
                    ) : (
                        <>
                            {t('strategies.showcase.aiChat.answer')}
                            <span className="igr:mt-[3px] igr:flex igr:items-center igr:gap-[4px] igr:rounded-[4px] igr:bg-[#f0f2f5] igr:p-[3px]">
                                <ProductImage hue={1} style={{ width: 16, height: 16 }} />
                                <span className="igr:h-[3px] igr:flex-1 igr:rounded-full igr:bg-[#111b21]/15" />
                                <Price cop={129900} className="igr:text-[5.6px] igr:text-[#111b21]" />
                            </span>
                        </>
                    )}
                </Bubble>
                {services ? <WaButtons labels={[t('strategies.showcase.aiChat.slotA'), t('strategies.showcase.aiChat.slotB')]} /> : null}
            </Phone>
        </>
    );
}

function AfterHoursScene() {
    const { t } = useTranslation();
    return (
        <>
            <Note x={18} y={36} w={128} icon={Moon} title={t('strategies.showcase.afterHours.closed')} sub={t('strategies.showcase.afterHours.time')} />
            <Note x={18} y={78} w={128} icon={Sun} tone="amber" title={t('strategies.showcase.afterHours.morning')} sub={t('strategies.showcase.afterHours.morningBody')} />
            <Arrow from={[146, 52]} to={[186, 50]} bend={-6} />
            <Phone x={192} y={10}>
                <Bubble from="customer" time="23:48">
                    {t('strategies.showcase.afterHours.ask')}
                </Bubble>
                <Bubble time="23:48" ai aiLabel={t('strategies.showcase.aiChat.label')}>
                    {t('strategies.showcase.afterHours.answer')}
                </Bubble>
            </Phone>
        </>
    );
}

function QualifyScene() {
    const { t } = useTranslation();
    const rows = [t('strategies.showcase.qualify.need'), t('strategies.showcase.qualify.when'), t('strategies.showcase.qualify.zone')];
    return (
        <>
            <Card x={18} y={30} w={128} className="igr:flex igr:flex-col igr:gap-[4px] igr:p-[7px]">
                <div className="igr:flex igr:items-center igr:gap-[4px]">
                    <Avatar name={t('strategies.showcase.customer')} size={14} index={0} />
                    <div className="igr:min-w-0 igr:flex-1">
                        <p className="igr:text-[6.2px] igr:leading-[7.5px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.customer')}</p>
                        <p className="igr:text-[5px] igr:leading-[6px] igr:text-muted-foreground">{t('strategies.showcase.qualify.title')}</p>
                    </div>
                    <Pill className="igr:bg-orange-100 igr:text-orange-800 igr:dark:bg-orange-400/15 igr:dark:text-orange-300">{t('strategies.showcase.qualify.hot')}</Pill>
                </div>
                {rows.map((row) => (
                    <span key={row} className="igr:flex igr:items-center igr:gap-[3px] igr:text-[5.4px] igr:leading-[7px] igr:text-foreground">
                        <Ico icon={CircleCheck} size={6} className="igr:text-success" />
                        {row}
                    </span>
                ))}
            </Card>
            <Arrow from={[186, 74]} to={[148, 66]} bend={6} />
            <Phone x={192} y={10}>
                <Bubble time={WA_TIME} ai aiLabel={t('strategies.showcase.aiChat.label')}>
                    {t('strategies.showcase.qualify.question')}
                </Bubble>
                <WaButtons labels={[t('strategies.showcase.qualify.optionA'), t('strategies.showcase.qualify.optionB')]} />
                <Bubble from="customer" time={WA_TIME}>
                    {t('strategies.showcase.qualify.optionB')}
                </Bubble>
            </Phone>
        </>
    );
}

/* ——— Para tu equipo y en tu panel ——— */

/** Una ventana del panel con su título (sin la barra del navegador). */
function Panel({ title, badge, children, x = 18, w = 284 }: { title: string; badge?: ReactNode; children: ReactNode; x?: number; w?: number }) {
    return (
        <Card x={x} y={28} w={w} h={124} className="igr:overflow-hidden">
            <div className="igr:flex igr:h-[18px] igr:items-center igr:justify-between igr:border-b igr:border-border igr:px-[8px]">
                <p className="igr:text-[6.4px] igr:font-semibold igr:text-foreground">{title}</p>
                {badge}
            </div>
            <div className="igr:relative igr:h-[106px]">{children}</div>
        </Card>
    );
}

function InboxScene() {
    const { t } = useTranslation();
    const rows = [
        { name: t('strategies.showcase.customer'), agent: t('strategies.showcase.agentA'), fresh: true },
        { name: t('strategies.showcase.people.b'), agent: t('strategies.showcase.agentB'), fresh: false },
        { name: t('strategies.showcase.people.c'), agent: t('strategies.showcase.agentA'), fresh: false },
        { name: t('strategies.showcase.people.d'), agent: t('strategies.showcase.agentB'), fresh: false },
    ];
    return (
        <Panel title={t('strategies.showcase.inbox.title')} badge={<Pill className="igr:bg-brand-soft igr:text-brand-soft-foreground">{t('strategies.showcase.inbox.rule')}</Pill>}>
            <div className="igr:flex igr:flex-col igr:p-[4px]">
                {rows.map((row, i) => (
                    <div key={i} className={cn('igr:flex igr:items-center igr:gap-[5px] igr:rounded-[5px] igr:px-[5px] igr:py-[4px]', row.fresh && 'igr:bg-brand-soft/60')}>
                        <Avatar name={row.name} size={14} index={i} />
                        <div className="igr:flex igr:min-w-0 igr:flex-1 igr:flex-col igr:gap-[2px]">
                            <span className="igr:flex igr:items-center igr:gap-[3px] igr:text-[6px] igr:leading-[7px] igr:font-semibold igr:text-foreground">
                                {row.name}
                                {row.fresh ? <Pill className="igr:bg-primary igr:text-primary-foreground">{t('strategies.showcase.inbox.new')}</Pill> : null}
                            </span>
                            <Bar w={`${70 - i * 8}%`} h={2.5} />
                        </div>
                        <span className="igr:flex igr:items-center igr:gap-[3px] igr:rounded-full igr:bg-muted igr:py-[1.5px] igr:pr-[5px] igr:pl-[1.5px] igr:text-[5.2px] igr:font-medium igr:text-foreground">
                            <Avatar name={row.agent} size={9} index={i % 2 === 0 ? 4 : 2} />
                            {row.agent}
                        </span>
                    </div>
                ))}
            </div>
        </Panel>
    );
}

function FlowScene() {
    const { t } = useTranslation();
    const { variant } = useScope();
    const services = variant === 'services';
    const node = (x: number, y: number, w: number, icon: LucideIcon, label: string, tone?: 'success' | 'wa') => (
        <At x={x} y={y} w={w} h={22} className="igr:flex igr:items-center igr:gap-[4px] igr:rounded-[5px] igr:border igr:border-border igr:bg-card igr:px-[5px] igr:shadow-xs">
            {tone === 'wa' ? (
                <span className="igr:grid igr:size-[11px] igr:shrink-0 igr:place-items-center igr:rounded-[3px] igr:bg-[#25d366] igr:text-white">
                    <Ico icon={icon} size={6} />
                </span>
            ) : tone === 'success' ? (
                <span className="igr:grid igr:size-[11px] igr:shrink-0 igr:place-items-center igr:rounded-[3px] igr:bg-success/15 igr:text-success">
                    <Ico icon={icon} size={6} />
                </span>
            ) : (
                <Tile icon={icon} size={11} />
            )}
            <span className="igr:truncate igr:whitespace-nowrap igr:text-[5.6px] igr:font-medium igr:text-foreground">{label}</span>
        </At>
    );
    return (
        <Panel title={t('strategies.showcase.flow.title')} badge={<Pill className="igr:bg-success/12 igr:text-success">{t('strategies.showcase.flow.on')}</Pill>}>
            <div
                className="igr:absolute igr:inset-0 igr:text-foreground/10"
                style={{ backgroundImage: 'radial-gradient(currentColor 0.7px, transparent 0.9px)', backgroundSize: '9px 9px' }}
            />
            <svg className="igr:absolute igr:inset-0 igr:text-foreground/30" width="284" height="106" viewBox="0 0 284 106" fill="none">
                <path d="M84 53 H150 M208 53 C218 53 218 27 228 27 M208 53 C218 53 218 79 228 79" stroke="currentColor" strokeWidth="1" />
            </svg>
            {node(6, 42, 78, Zap, services ? t('strategies.showcase.flow.triggerServices') : t('strategies.showcase.flow.trigger'))}
            {/* La espera va sobre la línea, como en el constructor: deja espacio a los nombres de los pasos. */}
            <At x={95} y={46} h={14} className="igr:flex igr:items-center igr:gap-[2px] igr:whitespace-nowrap igr:rounded-full igr:border igr:border-border igr:bg-card igr:px-[4px] igr:text-[5px] igr:font-medium igr:text-muted-foreground igr:shadow-xs">
                <Ico icon={Clock} size={5.5} />
                {t('strategies.showcase.flow.wait')}
            </At>
            {node(150, 42, 58, MessageCircle, t('strategies.showcase.flow.send'), 'wa')}
            {node(228, 16, 52, Check, services ? t('strategies.showcase.flow.goalServices') : t('strategies.showcase.flow.goal'), 'success')}
            {node(228, 68, 52, Mail, t('strategies.showcase.flow.remind'))}
        </Panel>
    );
}

function CalendarScene() {
    const { t } = useTranslation();
    const days = Array.from({ length: 14 }, (_, i) => i + 15);
    const today = 17;
    // Fechas del calendario comercial de los tres países (CommercialCalendar): vacaciones de fin de año y Navidad.
    const events: Record<number, { label: string; tone: string }> = {
        15: { label: t('strategies.showcase.calendar.eventB'), tone: 'igr:bg-amber-100 igr:text-amber-800 igr:dark:bg-amber-400/15 igr:dark:text-amber-300' },
        [today]: { label: t('strategies.showcase.calendar.eventA'), tone: 'igr:bg-primary/15 igr:text-brand-soft-foreground' },
        24: { label: t('strategies.showcase.calendar.eventC'), tone: 'igr:bg-emerald-100 igr:text-emerald-800 igr:dark:bg-emerald-400/15 igr:dark:text-emerald-300' },
    };
    return (
        <Panel
            title={t('strategies.showcase.calendar.month')}
            badge={
                <span className="igr:flex igr:gap-[3px] igr:text-muted-foreground">
                    <Ico icon={ChevronLeft} size={6} />
                    <Ico icon={ChevronRight} size={6} />
                </span>
            }
        >
            <div className="igr:grid igr:grid-cols-7 igr:gap-[3px] igr:p-[6px]">
                {days.map((d) => (
                    <div key={d} className={cn('igr:flex igr:h-[44px] igr:min-w-0 igr:flex-col igr:gap-[2px] igr:rounded-[4px] igr:border igr:border-border igr:p-[2px]', d === today && 'igr:border-primary/50')}>
                        <span className={cn('igr:px-[1px] igr:text-[5.4px] igr:font-semibold igr:tabular-nums', d === today ? 'igr:text-primary' : 'igr:text-muted-foreground')}>{d}</span>
                        {events[d] ? <span className={cn('igr:truncate igr:rounded-[2px] igr:px-[1.5px] igr:py-[1px] igr:text-[4.4px] igr:leading-[5.5px] igr:font-semibold', events[d].tone)}>{events[d].label}</span> : null}
                    </div>
                ))}
            </div>
        </Panel>
    );
}

function CopilotScene() {
    const { t } = useTranslation();
    return (
        <Panel title={t('strategies.showcase.copilot.title')} badge={<Ico icon={Sparkles} size={7} className="igr:text-primary" />}>
            <div className="igr:flex igr:flex-col igr:gap-[6px] igr:p-[8px]">
                <div className="igr:flex igr:items-center igr:gap-[4px] igr:rounded-[5px] igr:border igr:border-primary/40 igr:bg-brand-soft/40 igr:p-[4px] igr:pl-[6px]">
                    <Ico icon={Sparkles} size={6.5} className="igr:text-primary" />
                    <span className="igr:flex-1 igr:truncate igr:text-[6px] igr:text-foreground">{t('strategies.showcase.copilot.prompt')}</span>
                    <Cta className="igr:px-[6px]">{t('strategies.showcase.copilot.cta')}</Cta>
                </div>
                <div className="igr:flex igr:gap-[8px]">
                    <div className="igr:flex igr:flex-1 igr:flex-col igr:gap-[4px] igr:rounded-[5px] igr:bg-muted/70 igr:p-[6px]">
                        <p className="igr:text-[5.6px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.copilot.ready')}</p>
                        {[t('strategies.showcase.copilot.who'), t('strategies.showcase.copilot.when'), t('strategies.showcase.copilot.channel')].map((row) => (
                            <span key={row} className="igr:flex igr:items-center igr:gap-[3px] igr:text-[5.2px] igr:text-muted-foreground">
                                <Ico icon={CircleCheck} size={5.5} className="igr:text-success" />
                                {row}
                            </span>
                        ))}
                    </div>
                    <div className="igr:flex igr:w-[100px] igr:flex-col igr:gap-[2px] igr:rounded-[5px] igr:bg-[#efeae2] igr:p-[5px]">
                        <span className="igr:rounded-[5px] igr:rounded-tl-[1.5px] igr:bg-white igr:p-[4px] igr:text-[5.2px] igr:leading-[7px] igr:text-[#111b21]">{t('strategies.showcase.copilot.message')}</span>
                    </div>
                </div>
            </div>
        </Panel>
    );
}

/* ——— En tus anuncios ——— */

function AdsCard({ children }: { children: ReactNode }) {
    const { t } = useTranslation();
    return (
        <Card x={178} y={26} w={126} h={110} className="igr:flex igr:flex-col igr:gap-[5px] igr:p-[7px]">
            <div className="igr:flex igr:items-center igr:gap-[4px]">
                <Tile icon={Megaphone} size={12} />
                <span className="igr:text-[6px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.ads.platform')}</span>
            </div>
            {children}
        </Card>
    );
}

function AdsSignalScene() {
    const { t } = useTranslation();
    const { variant } = useScope();
    const services = variant === 'services';
    const bars = [30, 38, 34, 46, 58, 72];
    return (
        <>
            <Card x={18} y={44} w={120} className="igr:flex igr:items-center igr:gap-[5px] igr:p-[7px]">
                <Tile icon={services ? UserCheck : ShoppingBag} size={16} />
                <div className="igr:min-w-0">
                    <p className="igr:text-[6.2px] igr:leading-[8px] igr:font-semibold igr:text-foreground">{services ? t('strategies.showcase.ads.leadServices') : t('strategies.showcase.ads.sale')}</p>
                    {services ? <p className="igr:text-[5px] igr:text-muted-foreground">{t('strategies.showcase.ads.leadBody')}</p> : <Price cop={189900} className="igr:text-[6px] igr:text-foreground" />}
                </div>
            </Card>
            <At x={18} y={84} className="igr:flex igr:items-center igr:gap-[3px] igr:rounded-full igr:bg-card/90 igr:px-[5px] igr:py-[2.5px] igr:text-[5.2px] igr:font-medium igr:text-muted-foreground igr:ring-1 igr:ring-border">
                <Ico icon={Zap} size={6} className="igr:text-primary" />
                {t('strategies.showcase.ads.server')}
            </At>
            <Arrow from={[138, 62]} to={[174, 64]} bend={-8} />
            <AdsCard>
                <div className="igr:flex igr:h-[50px] igr:items-end igr:gap-[4px] igr:border-b igr:border-border igr:pb-[1px]">
                    {bars.map((h, i) => (
                        <span key={i} className={cn('igr:flex-1 igr:rounded-t-[2px]', i >= 4 ? 'igr:bg-primary' : 'igr:bg-primary/25')} style={{ height: `${h}%` }} />
                    ))}
                </div>
                <span className="igr:flex igr:items-center igr:gap-[3px] igr:text-[5.4px] igr:font-medium igr:text-success">
                    <Ico icon={CircleCheck} size={6} />
                    {services ? t('strategies.showcase.ads.receivedServices') : t('strategies.showcase.ads.received')}
                </span>
                <span className="igr:text-[5px] igr:text-muted-foreground">{services ? t('strategies.showcase.ads.learnServices') : t('strategies.showcase.ads.learn')}</span>
            </AdsCard>
        </>
    );
}

function AudienceScene() {
    const { t } = useTranslation();
    const number = useNumber();
    return (
        <>
            <Card x={18} y={40} w={124} className="igr:flex igr:flex-col igr:gap-[4px] igr:p-[7px]">
                <p className="igr:text-[6.2px] igr:leading-[8px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.audience.segment')}</p>
                <span className="igr:flex">
                    {[0, 1, 2, 3, 4].map((i) => (
                        <Avatar key={i} name={['L', 'C', 'S', 'A', 'M'][i] ?? ''} size={12} index={i} className={i > 0 ? 'igr:-ml-[3px]' : undefined} />
                    ))}
                </span>
                <p className="igr:text-[5.2px] igr:text-muted-foreground">{t('strategies.showcase.campaign.people', { count: 1240, formatted: number(1240) })}</p>
            </Card>
            <Arrow from={[142, 62]} to={[174, 62]} bend={-8} />
            <AdsCard>
                <ProductImage hue={3} style={{ height: 42 }} />
                <div className="igr:flex igr:items-center igr:justify-between igr:gap-[4px]">
                    <Bar w={50} h={3} className="igr:bg-foreground/20" />
                    <Pill className="igr:bg-primary igr:text-primary-foreground">{t('strategies.showcase.audience.cta')}</Pill>
                </div>
                <span className="igr:flex igr:items-center igr:gap-[3px] igr:text-[5.2px] igr:font-medium igr:text-success">
                    <Ico icon={CircleCheck} size={6} />
                    {t('strategies.showcase.audience.synced')}
                </span>
            </AdsCard>
        </>
    );
}

function LeadAdScene() {
    const { t } = useTranslation();
    const { business } = useScope();
    return (
        <>
            <Card x={18} y={24} w={112} className="igr:flex igr:flex-col igr:gap-[4px] igr:p-[6px]">
                <div className="igr:flex igr:items-center igr:gap-[3px]">
                    <Avatar name={business || 'A'} size={11} index={3} />
                    <span className="igr:min-w-0">
                        <Bar w={36} h={3} className="igr:bg-foreground/20" />
                        <span className="igr:block igr:text-[4.4px] igr:text-muted-foreground">{t('strategies.showcase.leadAd.sponsored')}</span>
                    </span>
                </div>
                <span className="igr:h-[30px] igr:rounded-[4px] igr:bg-gradient-to-br igr:from-sky-200 igr:to-violet-200 igr:dark:from-sky-400/30 igr:dark:to-violet-400/30" />
                <Field>{t('strategies.showcase.landing.name')}</Field>
                <Field>{t('strategies.showcase.popup.field')}</Field>
                <Cta>{t('strategies.showcase.leadAd.cta')}</Cta>
            </Card>
            <Arrow from={[130, 70]} to={[170, 66]} bend={-8} />
            <Card x={176} y={44} w={128} className="igr:flex igr:flex-col igr:gap-[4px] igr:p-[7px]">
                <Pill className="igr:self-start igr:bg-brand-soft igr:text-brand-soft-foreground">{t('strategies.showcase.leadAd.new')}</Pill>
                <div className="igr:flex igr:items-center igr:gap-[4px]">
                    <Avatar name={t('strategies.showcase.customer')} size={14} index={0} />
                    <div className="igr:min-w-0">
                        <p className="igr:text-[6.2px] igr:leading-[7.5px] igr:font-semibold igr:text-foreground">{t('strategies.showcase.customer')}</p>
                        <p className="igr:text-[5px] igr:leading-[6px] igr:text-muted-foreground">{t('strategies.showcase.leadAd.from')}</p>
                    </div>
                </div>
                <span className="igr:flex igr:items-center igr:gap-[3px] igr:text-[5.2px] igr:font-medium igr:text-success">
                    <Ico icon={CircleCheck} size={6} />
                    {t('strategies.showcase.leadAd.followUp')}
                </span>
            </Card>
        </>
    );
}

export const SCENES: Record<SceneKind, (props: SceneProps) => ReactNode> = {
    popup: PopupScene,
    wheel: WheelScene,
    waButton: WaButtonScene,
    quiz: QuizScene,
    webChat: WebChatScene,
    message: MessageScene,
    backInStock: BackInStockScene,
    rewards: RewardsScene,
    referral: ReferralScene,
    reviews: ReviewsScene,
    nps: NpsScene,
    mapReviews: MapReviewsScene,
    aiChat: AiChatScene,
    afterHours: AfterHoursScene,
    inbox: InboxScene,
    adsSignal: AdsSignalScene,
    audience: AudienceScene,
    qualify: QualifyScene,
    quote: QuoteScene,
    flow: FlowScene,
    campaign: CampaignScene,
    calendar: CalendarScene,
    templates: TemplatesScene,
    copilot: CopilotScene,
    landing: LandingScene,
    qr: QrScene,
    leadAd: LeadAdScene,
    recommend: RecommendScene,
    banner: BannerScene,
};

import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { ChatPreview, type ChatMoment } from './ChatPreview';
import { isConversion } from './store';
import { StorePreview } from './StorePreview';
import type { ConsentChannel, CouponConfig, OnsiteOptions, Quiz, WidgetContent, WidgetDesign, WidgetKind } from './types';

/*
 * Vista previa del chat de la web sobre una página de ejemplo (escritorio o celular): se le puede escribir a tu agente
 * (`ChatPreview`). Los de conversión en la tienda (0.55.0) van sobre una ficha de producto de ejemplo (`StorePreview`):
 * dependen del carrito y de las cifras del producto, que la página de ejemplo del hub no tiene. Los demás widgets ya no
 * se aproximan aquí: el editor los pinta con el mismo paquete del plugin dentro de un iframe (`LivePreview.tsx`, W1, 0.30.0).
 */

export type PreviewDevice = 'desktop' | 'mobile';
/**
 * Los momentos del chat de la web (0.26.0): el inicio (se puede escribir), una conversación de ejemplo, el paso a tu
 * equipo, al terminar (la calificación) y solo la burbuja (con la apertura cuando duda). Desde la 0.59.0, el inicio fuera
 * de horario (si el chat dice «en línea» según el horario). Desde la 0.90.0, comprobar quién es (con eso encendido o
 * mientras se configura).
 */
export type PreviewState = 'chat_home' | 'chat_conversation' | 'chat_check' | 'chat_person' | 'chat_rating' | 'chat_closed' | 'chat_away';

export const CHAT_STATES: PreviewState[] = ['chat_home', 'chat_away', 'chat_conversation', 'chat_check', 'chat_person', 'chat_rating', 'chat_closed'];

const CHAT_MOMENT: Record<PreviewState, ChatMoment> = {
    chat_home: 'home',
    chat_conversation: 'conversation',
    chat_check: 'check',
    chat_person: 'person',
    chat_rating: 'rating',
    chat_closed: 'closed',
    chat_away: 'home',
};

export interface PreviewProps {
    kind: WidgetKind;
    design: WidgetDesign;
    content: WidgetContent;
    channels: ConsentChannel[];
    coupon: CouponConfig;
    quiz: Quiz | null;
    options: OnsiteOptions | undefined;
    device: PreviewDevice;
    state: PreviewState;
    /** Chat de la web: el nombre con el que responde y si se le puede escribir desde la vista previa (el editor). */
    chat?: { agentName: string; live: boolean };
    /** Conversión en la tienda: el fin del widget (la cuenta regresiva) y su sitio (la dirección del marco). */
    store?: { endsAt: string | null; siteId: string | null };
}

export function Preview(props: PreviewProps) {
    const { t } = useTranslation();
    const mobile = props.device === 'mobile';
    if (isConversion(props.kind)) {
        return (
            <StorePreview
                kind={props.kind}
                design={props.design}
                content={props.content}
                device={props.device}
                options={props.options}
                siteId={props.store?.siteId ?? null}
                endsAt={props.store?.endsAt ?? null}
            />
        );
    }
    if (props.kind !== 'web_chat') return null;
    // El chat se puede usar (escribirle a tu agente): un grupo con nombre, no una imagen.
    return (
        <div
            className={cn(
                'igr:relative igr:mx-auto igr:overflow-hidden igr:rounded-lg igr:border igr:bg-background igr:shadow-sm',
                mobile ? 'igr:h-[580px] igr:w-[300px]' : 'igr:h-[600px] igr:w-full',
            )}
            role="group"
            aria-label={t('onsite.preview.aria', { kind: t('onsite.kinds.web_chat.name') })}
        >
            <FakePage mobile={mobile} />
            <ChatPreview
                content={props.content}
                design={props.design}
                mobile={mobile}
                moment={CHAT_MOMENT[props.state]}
                away={props.state === 'chat_away'}
                hours={props.options?.wa_button}
                check={props.options?.web_chat?.check}
                agentName={props.chat?.agentName ?? t('onsite.preview.chat.title')}
                live={props.chat?.live ?? false}
            />
        </div>
    );
}

function FakePage({ mobile }: { mobile: boolean }) {
    return (
        <div className="igr:absolute igr:inset-0 igr:p-3" aria-hidden>
            <div className="igr:mb-3 igr:flex igr:items-center igr:gap-1.5">
                <span className="igr:size-2 igr:rounded-full igr:bg-muted-foreground/30" />
                <span className="igr:size-2 igr:rounded-full igr:bg-muted-foreground/30" />
                <span className="igr:size-2 igr:rounded-full igr:bg-muted-foreground/30" />
                <span className="igr:ml-2 igr:h-4 igr:flex-1 igr:rounded igr:bg-muted" />
            </div>
            <div className="igr:mb-3 igr:h-6 igr:w-28 igr:rounded igr:bg-muted" />
            <div className={cn('igr:grid igr:gap-3', mobile ? 'igr:grid-cols-2' : 'igr:grid-cols-4')}>
                {Array.from({ length: mobile ? 4 : 8 }, (_, i) => (
                    <div key={i} className="igr:space-y-1.5">
                        <div className="igr:aspect-square igr:rounded igr:bg-muted" />
                        <div className="igr:h-2 igr:w-3/4 igr:rounded igr:bg-muted" />
                        <div className="igr:h-2 igr:w-1/2 igr:rounded igr:bg-muted" />
                    </div>
                ))}
            </div>
        </div>
    );
}

import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Bubble, Name } from './ChatPreviewParts';
import type { CheckSetup } from './types';

export type CheckStep = 'to' | 'code' | 'done';

/**
 * Comprobar quién es, en la vista previa del chat (0.90.0, docs/diseno/chat-web.md §10): alguien pregunta por lo suyo, llena la tarjeta y tu
 * agente le contesta. Los mismos textos que `tracker/widgets/verify.ts` (lo revisa `identityPart.test.tsx`), que se recorren con sus botones.
 * La tarjeta pide el correo, el WhatsApp o cualquiera de los dos según por dónde pueda salir hoy el código; sin ninguno, el correo.
 */
export function CheckPreview({
    agentName,
    avatar,
    store,
    check,
    step,
    onStep,
    time,
}: {
    agentName: string;
    avatar: string | null;
    store: boolean;
    check: CheckSetup | undefined;
    step: CheckStep;
    onStep: (step: CheckStep) => void;
    time: (h: number, m: number) => string;
}) {
    const { t } = useTranslation();
    const next = useRef<HTMLButtonElement & HTMLParagraphElement>(null);
    // Quien lo recorre con el teclado sigue en el paso nuevo.
    useEffect(() => {
        if (step !== 'to') next.current?.focus({ preventScroll: true });
    }, [step]);
    const ex = store ? 'store' : 'services';
    const whatsapp = check?.whatsapp.state === 'ready';
    const ask = whatsapp && check.email.ready ? 'both' : whatsapp ? 'whatsapp' : 'email';
    const sent = ask === 'whatsapp' ? 'whatsapp' : 'email';
    const card = (key: string, values: Record<string, unknown> = {}) => t(`chatVerify.card.${key}`, values);
    return (
        <>
            <span className="dy">{t('onsite.preview.chat.today')}</span>
            <Bubble from="visitor" text={t(`chatVerify.preview.${ex}.q`)} time={time(10, 41)} />
            <Name name={agentName} photo={avatar} />
            <Bubble from="agent" text={t(`chatVerify.preview.${ex}.ask`)} time={time(10, 41)} />
            {step === 'to' ? (
                <div className="kc" data-chat-check="to">
                    <b>{card('to.title')}</b>
                    <p>{card(`to.${ask}`)}</p>
                    <div className="fi">{card(`to.label.${ask}`)}</div>
                    <button type="button" className="bt" onClick={() => onStep('code')}>
                        {card('to.submit')}
                    </button>
                    <span className="ln">{card('to.later')}</span>
                </div>
            ) : step === 'code' ? (
                <div className="kc" data-chat-check="code">
                    <b>{card('code.title')}</b>
                    <p>{card(`code.${sent}`, { to: sent === 'whatsapp' ? '••• 4567' : 'a•••@correo.co', minutes: check?.minutes ?? 10 })}</p>
                    <div className="fi vc">482913</div>
                    <button type="button" className="bt" ref={next} onClick={() => onStep('done')}>
                        {card('code.submit')}
                    </button>
                    <p className="vo">{card(sent === 'whatsapp' ? 'code.missingWhatsapp' : 'code.missingEmail')}</p>
                    <div className="vr">
                        <span className="ln">{card('code.again')}</span>
                        <span className="ln">{card(ask === 'both' ? 'code.other' : sent === 'whatsapp' ? 'code.changeWhatsapp' : 'code.changeEmail')}</span>
                        <span className="ln">{card('to.later')}</span>
                    </div>
                </div>
            ) : (
                <>
                    <p className="dy" ref={next} tabIndex={-1} style={{ outline: 0 }} data-chat-check="done">
                        <span aria-hidden>✓ </span>
                        <span>{card('done')}</span>
                    </p>
                    <Name name={agentName} photo={avatar} />
                    <Bubble from="agent" text={t(`chatVerify.preview.${ex}.a`)} time={time(10, 42)} />
                </>
            )}
        </>
    );
}

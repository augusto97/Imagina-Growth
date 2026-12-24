import { ArrowRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { compactMoney } from '@/lib/format';
import { chatLink, mobileStrip } from './api';
import { Figure } from './Figure';
import type { HomeConversations } from './types';

/*
 * La primera pantalla del Inicio en el celular (0.29.0, R5): una franja en lugar del saludo y sus dos botones,
 * «$2,19 M vendidos por chats este mes · 3 esperan · Atender». La cifra sale de las ventas desde conversaciones
 * (`MoneyGenerated::fromConversations`), los que esperan de `WaitingChats` y «Atender» abre el chat que más espera; si la IA
 * le pregunta algo a tu equipo (0.87.0), «Responder» abre ese con el cursor en la respuesta.
 * Solo en el celular y la tableta (`igr:lg:hidden`); en el escritorio siguen el saludo y el bloque de conversaciones.
 */
export function MobileStrip({ conversations, currency, base, canOpen, title }: { conversations: HomeConversations; currency: string; base: string; canOpen: boolean; title: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const strip = mobileStrip(conversations, canOpen);
    const waiting =
        strip.waiting > 0 ? (
            <Figure metric="waiting" period="month" label={t('home.detail.open.waiting')} className={cn('igr:font-semibold', strip.sold ? 'igr:text-foreground' : 'igr:text-warning')}>
                {t(strip.sold ? 'home.strip.waiting' : 'home.strip.waitingLong', { count: strip.waiting })}
            </Figure>
        ) : null;
    return (
        <section aria-labelledby="home-strip" className="igr:mb-4 igr:flex igr:items-center igr:gap-3 igr:rounded-2xl igr:border igr:border-primary/15 igr:px-4 igr:py-3 igr:shadow-xs igr:hero-surface igr:lg:hidden">
            <h1 id="home-strip" className="igr:sr-only">
                {title}
            </h1>
            <p className="igr:min-w-0 igr:flex-1 igr:text-support igr:leading-snug igr:text-muted-foreground">
                {strip.sold ? (
                    <>
                        <Figure metric="conversation_sales" period="month" label={t('home.detail.open.conversation_sales')} className="igr:text-section igr:font-semibold igr:text-foreground">
                            {compactMoney(strip.sold, currency, workspace.locale)}
                        </Figure>{' '}
                        {t('home.strip.sold')}
                        {' · '}
                        {waiting ?? t('home.strip.nobodyWaiting')}
                    </>
                ) : (
                    (waiting ?? t('home.strip.allClear'))
                )}
            </p>
            {strip.next ? (
                <Button asChild size="sm" variant="brand" className="igr:shrink-0">
                    <Link to={`${base}/${chatLink(strip.next)}`} aria-label={t(strip.next.asks ? 'home.strip.answerWho' : 'home.strip.attendWho', { name: strip.next.name })}>
                        {t(strip.next.asks ? 'home.strip.answer' : 'home.strip.attend')}
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
            ) : canOpen ? (
                <Button asChild size="sm" variant="outline" className="igr:shrink-0 igr:bg-card/80">
                    <Link to={`${base}/bandeja`}>{t('home.strip.openInbox')}</Link>
                </Button>
            ) : null}
        </section>
    );
}

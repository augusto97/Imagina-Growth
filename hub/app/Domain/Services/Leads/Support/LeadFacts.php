<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Services\Leads\Models\Lead;

/**
 * El texto del aviso al vendedor, armado solo con hechos del lead (nada de IA):
 * «Lead nuevo (puntaje 72): Ana Ruiz, Bogotá, interesada en Asesoría laboral.
 * Vino de Google Ads, vio Precios 3 veces».
 */
final class LeadFacts
{
    public static function channelLabel(?string $channel): ?string
    {
        $key = match ($channel) {
            'paid_google' => 'Google Ads',
            'paid_meta' => 'anuncios de Meta',
            'paid_tiktok' => 'anuncios de TikTok',
            'paid_linkedin' => 'anuncios de LinkedIn',
            'paid_other' => 'anuncios',
            // Canales de datos anteriores a la agrupación por red (0.61.0: el tablero los mostraba en crudo).
            'paid_social' => 'anuncios en redes',
            'paid_search' => 'anuncios en buscadores',
            'ctwa' => 'un anuncio de clic a WhatsApp',
            'organic_search' => 'búsqueda en Google',
            'organic_social' => 'redes sociales',
            'email', 'igr_email' => 'un correo',
            'whatsapp', 'igr_whatsapp' => 'WhatsApp',
            'messenger' => 'Messenger',
            'instagram' => 'Instagram',
            'igr_sms' => 'un SMS',
            'ai_assistants' => 'un asistente de IA',
            'affiliates' => 'un afiliado',
            'referral' => 'otro sitio',
            'direct' => 'visita directa',
            'manual' => 'alta manual',
            'import' => 'otro programa',
            'web_chat' => 'el chat de la web',
            // Lo que trae la página de reservas cuando no hay UTM (lote 0.4.0: antes el aviso decía «Vino de booking_page»).
            'booking_page' => 'la página de reservas',
            null, '' => null,
            default => $channel,
        };
        if ($key === null) {
            return null;
        }
        $label = __($key);

        return is_string($label) ? $label : $key;
    }

    public static function alertText(Lead $lead, ?Contact $contact, string $reason): string
    {
        $title = match ($reason) {
            'hot' => __('Lead caliente (puntaje :score)', ['score' => $lead->score]),
            'qualified' => __('Lead calificado en el chat (puntaje :score)', ['score' => $lead->score]),
            default => __('Lead nuevo (puntaje :score)', ['score' => $lead->score]),
        };
        $who = [$contact !== null && $contact->displayName() !== '' ? $contact->displayName() : __('Sin nombre'), ...self::about($lead, $contact)];
        $parts = self::parts($lead);

        return $title.': '.implode(', ', $who).'.'.($parts !== [] ? ' '.implode(', ', $parts) : '');
    }

    /** Lo mismo para la campana y el celular (0.77.0), sin repetir el motivo ni el nombre: ya van en el título. */
    public static function noticeText(Lead $lead, ?Contact $contact): string
    {
        $lines = [implode(', ', self::about($lead, $contact)), implode(', ', self::parts($lead)), __('Puntaje :score', ['score' => $lead->score])];

        return implode('. ', array_map(mb_ucfirst(...), array_filter($lines, fn (string $v) => $v !== ''))).'.';
    }

    /** @return list<string> de dónde es y qué le interesa */
    private static function about(Lead $lead, ?Contact $contact): array
    {
        return array_values(array_filter([
            $contact !== null && is_string($contact->getAttribute('city')) && $contact->getAttribute('city') !== '' ? (string) $contact->getAttribute('city') : null,
            $lead->service !== null ? (string) __('le interesa :service', ['service' => $lead->service]) : null,
        ]));
    }

    /** @return list<string> por dónde llegó y qué miró */
    private static function parts(Lead $lead): array
    {
        $parts = [];
        $channel = self::channelLabel(is_string($lead->source['channel'] ?? null) ? $lead->source['channel'] : null);
        if (in_array($lead->origin, ['whatsapp', 'messenger', 'instagram', 'web_chat', 'email'], true)) {
            $parts[] = __('Escribió por :channel', ['channel' => match ($lead->origin) {
                'messenger' => 'Messenger', 'instagram' => 'Instagram', 'web_chat' => __('el chat de la web'), 'email' => __('correo'), default => 'WhatsApp',
            }]);
        } elseif ($channel !== null) {
            $parts[] = __('Vino de :channel', ['channel' => $channel]);
        }
        $views = self::pricingViews($lead);
        if ($views > 0) {
            $parts[] = trans_choice('{1} vio Precios 1 vez|[2,*] vio Precios :n veces', $views, ['n' => $views]);
        }

        return $parts;
    }

    public static function pricingViews(Lead $lead): int
    {
        foreach ($lead->score_reasons ?? [] as $r) {
            if (($r['signal'] ?? null) === 'pricing_page') {
                return (int) ($r['detail']['views'] ?? 1);
            }
        }

        return 0;
    }
}

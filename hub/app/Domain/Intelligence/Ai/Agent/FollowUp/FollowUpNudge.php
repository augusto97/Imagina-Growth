<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\FollowUp;

use App\Domain\Intelligence\Ai\Features\Reactivation\ReactivationWriter;
use Carbon\CarbonImmutable;

/**
 * Lo que se le pide a la IA en un seguimiento (0.10.0; por mensaje desde la 0.73.0): va como última nota de la
 * conversación, nunca en el system. Cada mensaje tiene su intención para que no suenen iguales: el primero retoma lo
 * pendiente, los del medio dan un motivo distinto y el último se despide sin presionar.
 */
final class FollowUpNudge
{
    /** La respuesta del modelo cuando la conversación ya terminó. */
    public const SKIP = 'OMITIR';

    /** Con esto empieza la primera línea de un correo. */
    public const SUBJECT = 'Asunto:';

    public static function text(FollowUpPlan $plan, FollowUpRoute $route, CarbonImmutable $last, ?CarbonImmutable $now = null): string
    {
        $hours = max(1, (int) round($last->diffInHours($now ?? CarbonImmutable::now())));
        $days = $hours >= 20;
        $parts = ['[Nota del sistema, no la escribió el cliente] El cliente no responde desde hace '.self::elapsed($hours).'.',
            $plan->total > 1 ? 'Este es el seguimiento '.$plan->step.' de '.$plan->total.'.' : ''];
        if ($plan->byTeam) {
            $parts[] = 'Lo último lo escribió una persona del equipo: sigue su conversación con lo que esa persona dijo, sin contradecirla ni ofrecer algo distinto, y no digas que eres un asistente nuevo.';
        }
        $parts[] = 'Escribe UN mensaje corto y amable para retomar la conversación desde lo último que hablaron: '.self::angle($plan);
        $parts[] = 'No repitas lo que ya dijiste, no presiones, no inventes urgencia, descuentos ni disponibilidad, '
            .($days ? 'saluda con naturalidad en pocas palabras' : 'no vuelvas a saludar').' y no digas que es un mensaje automático.';
        if ($plan->elsewhere !== []) {
            $parts[] = 'Ya le escribiste por otro canal (no lo repitas): «'.implode('» · «', array_map(fn (string $t) => (string) preg_replace('/\s+/u', ' ', $t), $plan->elsewhere)).'».';
        }
        if ($route->via === FollowUpRoute::TEMPLATE) {
            $parts[] = 'Escríbelo en una sola línea, sin saltos de línea, de hasta '.ReactivationWriter::TEMPLATE_MAX.' caracteres.'
                .($route->elsewhere ? ' Va por WhatsApp y la persona no ve allí esta conversación: recuérdale en pocas palabras de qué hablaron.' : '');
        } elseif ($route->via === FollowUpRoute::EMAIL) {
            $parts[] = 'Va por correo y la persona no ve allí esta conversación: recuérdale en pocas palabras de qué hablaron. La primera línea es el asunto, corto y concreto, y empieza con «'.self::SUBJECT.'»; después, el mensaje, sin firma.';
        }
        $parts[] = 'Si la conversación ya terminó (se despidió, ya compró o agendó, dijo que no o no queda nada pendiente), responde solo: '.self::SKIP;

        return implode(' ', array_filter($parts, fn (string $p) => $p !== ''));
    }

    /**
     * El asunto y el cuerpo de un correo. Sin la línea del asunto, `$subject` es null y todo es el mensaje.
     *
     * @return array{subject: string|null, text: string}
     */
    public static function email(string $reply): array
    {
        $lines = preg_split('/\R/u', trim($reply)) ?: [];
        $first = trim((string) ($lines[0] ?? ''), " \t*_");
        if (preg_match('/^asunto\s*:\s*(.+)$/iu', $first, $m) !== 1) {
            return ['subject' => null, 'text' => trim($reply)];
        }
        $text = trim(implode("\n", array_slice($lines, 1)));

        return $text === '' ? ['subject' => null, 'text' => trim($m[1])] : ['subject' => mb_substr(trim($m[1], " \t*_"), 0, 120), 'text' => $text];
    }

    private static function angle(FollowUpPlan $plan): string
    {
        if ($plan->isLast() && $plan->total > 1) {
            return 'es el último, así que ciérralo con amabilidad, dile en pocas palabras cómo puede seguir cuando quiera y no hagas más de una pregunta.';
        }
        if ($plan->step === 1) {
            return 'si quedó algo pendiente, ofrece ayuda concreta o el siguiente paso.';
        }

        return 'usa un motivo distinto a los mensajes anteriores: resuelve la duda que más suele frenar en su caso, da un dato útil de lo que preguntó o propone una opción más sencilla.';
    }

    private static function elapsed(int $hours): string
    {
        if ($hours < 20) {
            return $hours.' '.($hours === 1 ? 'hora' : 'horas');
        }
        $days = max(1, (int) round($hours / 24));

        return $days.' '.($days === 1 ? 'día' : 'días');
    }
}

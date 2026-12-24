<?php

declare(strict_types=1);

namespace App\Domain\Flows\Watches;

use App\Domain\Flows\Graph\Durations;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Lo que espera una automatización, dicho en una frase que se lee completa (0.93.0): «Cuando nadie de tu equipo conteste un chat en 30 minutos,
 * contando solo tu horario, en Instagram». La pantalla la arma con sus propias palabras; esta es para lo que se escribe aquí: la propuesta de la
 * IA, los avisos y lo que lee otra aplicación.
 */
final class WatchWords
{
    /** @param  array<string, mixed>|null  $trigger */
    public static function sentence(Workspace $workspace, ?array $trigger): ?string
    {
        $rule = WatchRule::of($trigger);
        $moment = $rule !== null ? app(WatchedMoments::class)->get($rule->moment) : null;
        if ($rule === null || $moment === null) {
            return null;
        }
        $text = __('Cuando :moment', ['moment' => $moment->words(Durations::words($trigger['for'] ?? null))]);
        $names = self::names($workspace, $moment, $rule->settings);
        if (($names['stages'] ?? []) !== []) {
            $text .= ': '.self::either($names['stages']);
        }
        $extra = [
            $rule->inHours ? __('contando solo tu horario') : null,
            ($names['channels'] ?? []) !== [] ? __('en :list', ['list' => self::either($names['channels'])]) : null,
            ($names['teams'] ?? []) !== [] ? __('en los chats de :list', ['list' => self::either($names['teams'])]) : null,
            ($names['services'] ?? []) !== [] ? __('de :list', ['list' => self::either($names['services'])]) : null,
            ($names['kinds'] ?? []) !== [] ? __('de tipo :list', ['list' => self::either($names['kinds'])]) : null,
            ($rule->settings['cod'] ?? false) === true ? __('también los de contraentrega') : null,
        ];

        return implode(', ', [$text, ...array_filter($extra)]);
    }

    /** Cuánto llevaba o cuánto faltaba, como lo diría una persona: «32 minutos», «3 horas», «12 días». */
    public static function time(int $seconds): string
    {
        return Durations::words(match (true) {
            $seconds < 7200 => ['value' => max(1, intdiv($seconds, 60)), 'unit' => 'minutes'],
            $seconds < 2 * 86400 => ['value' => intdiv($seconds, 3600), 'unit' => 'hours'],
            default => ['value' => intdiv($seconds, 86400), 'unit' => 'days'],
        });
    }

    /**
     * Por qué entró alguien y, si terminó antes de tiempo, qué había pasado: lo que se lee en su recorrido.
     *
     * @return array{why: string|null, ended: array{text: string, at: string|null}|null}|null null: la automatización no empezó así
     */
    public static function run(FlowRun $run): ?array
    {
        $watch = (array) (($run->context ?? [])['watch'] ?? []);
        $moment = app(WatchedMoments::class)->get((string) ($watch['moment'] ?? ''));
        if ($moment === null) {
            return null;
        }
        $what = $run->exit_reason === WatchedRun::REASON ? $watch['ended'] ?? null : null;
        $text = is_array($what) ? self::ended((string) ($what['what'] ?? '')) : null;

        return ['why' => is_int($watch['waited'] ?? null) ? $moment->why(self::time($watch['waited'])) : null,
            'ended' => $text !== null ? ['text' => $text, 'at' => is_string($what['at'] ?? null) ? $what['at'] : null] : null];
    }

    /** Lo que pasó entretanto, para decir «Ya no hacía falta: le respondieron». Las claves las da `WatchedMoment::ended`. */
    public static function ended(string $what): ?string
    {
        $text = match ($what) {
            'answered' => __('le respondieron'),
            'written_again' => __('le volvieron a escribir'),
            'wrote' => __('volvió a escribir'),
            'closed' => __('cerraron el chat'),
            'blocked' => __('bloquearon el chat'),
            'held' => __('dejaron el chat en espera'),
            'reopened' => __('sacaron el chat de espera'),
            'ai_took_it' => __('ya no esperaba a una persona'),
            'confirmed' => __('confirmó la cita'),
            'appointment_cancelled' => __('se canceló la cita'),
            'appointment_moved' => __('la cita cambió de hora'),
            'started' => __('empezó la cita'),
            'won' => __('el lead se ganó'),
            'lost' => __('el lead se perdió'),
            'stage_moved' => __('pasó a otra etapa'),
            'paid' => __('pagó'),
            'paid_part' => __('pagó una parte'),
            'paid_elsewhere' => __('ya no hacía falta pagar con ese enlace'),
            'paying' => __('su pago está en proceso'),
            'link_expired' => __('se venció el enlace'),
            'link_cancelled' => __('anularon el enlace'),
            'quote_accepted' => __('aceptó la cotización'),
            'quote_declined' => __('dijo que no a la cotización'),
            'quote_expired' => __('se venció la cotización'),
            'quote_cancelled' => __('retiraron la cotización'),
            'quote_asked' => __('preguntó algo sobre la cotización'),
            'quote_changed' => __('le mandaron otra versión de la cotización'),
            'case_answered' => __('le dieron respuesta al caso'),
            'case_cancelled' => __('se anuló el caso'),
            'case_more_time' => __('cambió la fecha del caso'),
            'case_due' => __('se venció el caso'),
            'shipped' => __('el pedido salió'),
            'order_cancelled' => __('se canceló el pedido'),
            'renewed' => __('la suscripción se renovó'),
            'subscription_paused' => __('la suscripción quedó en pausa'),
            'subscription_cancelled' => __('se canceló la suscripción'),
            default => null,
        };

        return is_string($text) ? $text : null;
    }

    /**
     * Los nombres de lo que se eligió en cada lista; lo que ya no existe no sale.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, list<string>>
     */
    private static function names(Workspace $workspace, WatchedMoment $moment, array $settings): array
    {
        $chosen = array_filter($settings, fn ($value): bool => is_array($value) && $value !== []);
        if ($chosen === []) {
            return [];
        }
        $out = [];
        foreach ($moment->choices($workspace) as $field => $options) {
            $out[$field] = array_values(array_column(array_filter($options, fn (array $o): bool => in_array($o['value'], (array) ($chosen[$field] ?? []), true)), 'label'));
        }

        return $out;
    }

    /** @param  list<string>  $names «Ventas, Soporte o Cobranza» */
    private static function either(array $names): string
    {
        return self::list($names, (string) __('o'));
    }

    /** @param  list<string>  $names «24 horas y 2 horas» */
    public static function list(array $names, string $word): string
    {
        $last = (string) array_pop($names);

        return $names === [] ? $last : implode(', ', $names).' '.$word.' '.$last;
    }
}

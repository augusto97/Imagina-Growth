<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Un caso en el papel (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4 «La evidencia»): cómo se dicen su tipo, su estado y cada paso de su historia
 * en el PDF (`CasePdf`) y en el registro (`CaseSheet`). Lo que lee el cliente en su página habla de otra manera (`Http\Public\CasePage`).
 */
final class CaseRecord
{
    public static function kind(string $kind): string
    {
        return Str::ucfirst(CaseTexts::kind($kind));
    }

    public static function status(string $status, ?string $waitingOn = null): string
    {
        return (string) match (true) {
            $status === 'received' => __('Recibido'),
            $status === 'reviewing' => __('En revisión'),
            $status === 'resolved' => __('Resuelto'),
            $status === 'cancelled' => __('Anulado'),
            $waitingOn === 'customer' => __('Esperando al cliente'),
            default => __('Esperando a otra empresa'),
        };
    }

    /** Por dónde entró. */
    public static function via(string $via): string
    {
        return (string) match ($via) {
            'chat' => __('En un chat'),
            'form' => __('Por el formulario'),
            'agent' => __('El agente con IA, en un chat'),
            'api' => __('Desde otro sistema'),
            default => __('Lo registró el equipo'),
        };
    }

    /** «24 de diciembre de 2026, 3:15 p. m.»: en un registro la fecha lleva siempre el año. */
    public static function moment(Workspace $ws, string $at): string
    {
        $local = CaseDeadline::local($ws, CarbonImmutable::parse($at))->settings(['locale' => 'es']);

        // La hora no se parte en dos renglones.
        return $local->isoFormat('D [de] MMMM [de] YYYY').', '.str_replace(' ', "\u{A0}", $local->format('g:i').' '.($local->hour < 12 ? __('a. m.') : __('p. m.')));
    }

    /** Un día guardado como `Y-m-d`. */
    public static function day(?string $day): string
    {
        return $day === null || $day === '' ? '' : CarbonImmutable::parse($day, 'UTC')->settings(['locale' => 'es'])->isoFormat('D [de] MMMM [de] YYYY');
    }

    public static function days(int $days): string
    {
        return $days === 0 ? (string) __('el mismo día') : trans_choice('{1} en un día hábil|[2,*] en :count días hábiles', $days);
    }

    /**
     * Qué pasó en ese paso, sin lo que alguien escribió.
     *
     * @param  array<string, mixed>  $step  uno de `CaseDetail` → `history`
     * @param  bool  $names  con los nombres del equipo
     */
    public static function step(array $step, bool $names): string
    {
        $who = fn (mixed $of): ?string => is_array($of) ? ($of['owner'] ?? $of['team'] ?? null) : null;

        return (string) match ($step['kind']) {
            'opened' => match ($step['actor']) {
                'customer' => __('El cliente lo escribió en el formulario'),
                'agent' => __('El agente con IA lo abrió con el cliente en el chat'),
                'app' => __('Llegó desde otro sistema'),
                default => __('El equipo abrió el caso'),
            },
            'edited' => $step['kinds'] !== null ? __('Pasó de :from a :to', ['from' => CaseTexts::kind($step['kinds'][0]), 'to' => CaseTexts::kind($step['kinds'][1])]) : __('Se corrigieron sus datos'),
            'assigned' => match (true) {
                $who($step['to']) === null => __('Quedó sin responsable'),
                $who($step['from']) === null => __('Quedó a cargo de :to', ['to' => $who($step['to'])]),
                default => __('Pasó de :from a :to', ['from' => $who($step['from']), 'to' => $who($step['to'])]),
            },
            'reviewing' => __('Quedó en revisión'),
            'waiting' => match (true) {
                $step['on'] === 'customer' => __('Quedó esperando algo del cliente'),
                $names && $step['check_on'] !== null => __('Quedó esperando a otra empresa, para volver a mirarlo el :day', ['day' => self::day($step['check_on'])]),
                default => __('Quedó esperando a otra empresa'),
            },
            'note' => __('Nota del equipo'),
            'told' => __('Se le escribió al cliente'),
            'added' => $step['actor'] === 'agent' ? __('El cliente agregó algo en el chat') : __('El cliente agregó algo en su página'),
            'step' => $step['done'] ? __('Paso hecho') : __('Paso que se volvió a dejar pendiente'),
            'extended' => $step['from'] !== null ? __('Se dio más tiempo: del :from al :until', ['from' => self::day($step['from']), 'until' => self::day($step['until'])]) : __('Se dio más tiempo: hasta el :until', ['until' => self::day($step['until'])]),
            'resolved' => match (true) {
                $step['took'] === null => __('Se respondió'),
                $step['on_time'] === false => __('Se respondió después de la fecha, :days', ['days' => self::days((int) $step['took'])]),
                default => __('Se respondió a tiempo, :days', ['days' => self::days((int) $step['took'])]),
            },
            'reopened' => $step['actor'] === 'team' ? __('Se volvió a abrir') : __('El cliente dijo que no quedó resuelto y se volvió a abrir'),
            'cancelled' => __('Se anuló'),
            'rated' => __('El cliente calificó la respuesta con :rating de 5', ['rating' => (int) $step['rating']]),
            default => __('Hubo un cambio'),
        };
    }

    /**
     * Por dónde le llegó al cliente.
     *
     * @param  array{via: string, state: string, problem: string|null}|null  $sent
     */
    public static function sent(?array $sent): ?string
    {
        if ($sent === null) {
            return null;
        }
        $via = (string) match ($sent['via']) {
            'email' => __('Por correo'),
            'whatsapp', 'template' => __('Por WhatsApp'),
            'chat' => __('Por el chat'),
            default => '',
        };

        return (string) match (true) {
            $sent['state'] === 'waiting' => __('En camino'),
            $sent['state'] === 'page' || $via === '' => __('Quedó en la página de su caso'),
            $sent['state'] === 'failed' => __(':via · No le llegó. Quedó en la página de su caso', ['via' => $via]),
            $sent['state'] === 'read' => __(':via · Leído', ['via' => $via]),
            $sent['state'] === 'delivered' => __(':via · Entregado', ['via' => $via]),
            default => __(':via · Enviado', ['via' => $via]),
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Flows\Health\FlowHealthText;
use App\Domain\Home\Support\Moment;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\NextStep;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Dates\CalendarDays;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * En qué va cada lead, en una línea (0.92.0, docs/diseno/venta-en-el-chat.md §6): «Espera los colores que le ibas a mandar», «Pidió hablar el lunes».
 *
 * `leads.status_line` guarda **el dato** que se leyó en el chat (`ChatReading`: qué, qué día y la frase) y nunca la frase armada: así «mañana», dicho
 * ayer, hoy dice «hoy». La línea se escribe al mostrarla, con lo más reciente que se sabe: una cita, un compromiso con su día, lo que se leyó, la
 * cotización o cuánto lleva sin contestar. Lo que se leyó antes del último mensaje del cliente ya no vale. Sin IA, o sin nada claro, la escribe el
 * código. Nunca dice una cifra ni una fecha que no esté en los datos.
 *
 * @phpstan-type Line array{kind: string, text: string, quote: string|null, tone: 'today'|'cold'|null}
 * @phpstan-type Read array{kind: string, what: string|null, by: string, quote: string, day: string|null, hour: string|null, span: string, at: string}
 * @phpstan-type Dated array{kind: string, text: string, quote: string|null, tone: 'today'|'cold'|null, at: CarbonImmutable}
 */
final class StatusLine
{
    /** Desde cuántos días sin contestar, o sin abrir la cotización, se está enfriando. */
    public const COLD_DAYS = 3;

    /** Un compromiso que pasó hace más que esto ya no es en lo que va. */
    private const LATE_DAYS = 14;

    private readonly CarbonImmutable $now;

    private readonly string $zone;

    public function __construct(private readonly Workspace $workspace, private readonly LeadPending $pending, ?CarbonImmutable $now = null)
    {
        $this->zone = $workspace->timezone ?: CalendarDays::DEFAULT_TIMEZONE;
        $this->now = ($now ?? CarbonImmutable::now())->setTimezone($this->zone);
    }

    /** @return Line|null */
    public function for(Lead $lead): ?array
    {
        if (! $lead->isOpen()) {
            return null;
        }
        $appointment = $this->pending->appointment($lead);
        if ($appointment !== null) {
            return $this->appointment($appointment);
        }
        $read = $this->read($lead);
        $promise = $read !== null && $read['day'] !== null ? $this->promise($read, $read['day'], $lead) : null;
        if ($promise !== null) {
            return $promise;
        }
        $said = $read !== null && $read['day'] === null ? $this->said($read) : null;
        $silence = $this->silence($lead);
        if ($said !== null && $silence !== null && $silence['at']->lt($said['at']->addDay())) {
            $silence = null; // «Dale, quedo atento» no borra que lo está pensando; volver a escribirle otro día, sí
        }
        $lines = array_values(array_filter([$this->quote($lead), $silence, $said, $this->waiting($lead)]));
        usort($lines, fn (array $a, array $b) => $b['at'] <=> $a['at']);

        return $lines === [] ? null : ['kind' => $lines[0]['kind'], 'text' => $lines[0]['text'], 'quote' => $lines[0]['quote'], 'tone' => $lines[0]['tone']];
    }

    /**
     * El próximo paso que se puede dejar escrito con lo que se leyó, con su día y su frase.
     *
     * @return array{value: string, at: string|null, quote: string|null, from: 'customer'|null}|null
     */
    public function nextStep(Lead $lead): ?array
    {
        $read = $this->read($lead);
        if ($read === null) {
            return null;
        }
        $day = $read['day'] !== null ? CarbonImmutable::parse($read['day'], $this->zone) : null;
        if ($day !== null && $day->lt($this->now->startOfDay())) {
            return null;
        }

        return [
            'value' => match ($read['kind']) {
                'we_send' => (string) __('Mandarle :what', ['what' => $read['what']]),
                'they_send' => (string) __('Revisar si mandó :what', ['what' => $read['what']]),
                'talk' => (string) __('Llamar o escribir'),
                'visit' => (string) __('Esperar su visita'),
                'pay' => (string) __('Confirmar el pago'),
                default => (string) __('Preguntar qué decidió'),
            },
            'at' => $day !== null ? NextStep::at($this->workspace, $day->toDateString().($read['hour'] !== null ? ' '.$read['hour'].' '.$this->zone : ''))->toIso8601String() : null,
            'quote' => $read['quote'],
            'from' => $read['by'] === 'customer' ? 'customer' : null,
        ];
    }

    /**
     * Lo que se leyó en el chat, si todavía es lo último: un mensaje nuevo del cliente lo deja viejo hasta que se vuelva a leer, y lo que el negocio
     * quedó de mandar deja de esperarse cuando le escribe.
     *
     * @return Read|null
     */
    private function read(Lead $lead): ?array
    {
        $line = $lead->status_line;
        if (! is_array($line) || ! is_string($line['kind'] ?? null) || ! is_string($line['until'] ?? null) || ! is_string($line['quote'] ?? null)) {
            return null;
        }
        $until = CarbonImmutable::parse($line['until']);
        [$in, $out] = $this->pending->chat($lead);
        if (($in !== null && $in->gt($until)) || ($line['kind'] === 'we_send' && $out !== null && $out->gt($until))) {
            return null;
        }

        $text = fn (string $key): ?string => is_string($line[$key] ?? null) ? $line[$key] : null;

        return ['kind' => $line['kind'], 'what' => $text('what'), 'by' => (string) $text('by'), 'quote' => $line['quote'], 'day' => $text('day'), 'hour' => $text('hour'), 'span' => $text('span') ?? 'day', 'at' => $text('at') ?? $line['until']];
    }

    /** @return Line */
    private function appointment(Appointment $a): array
    {
        $at = CarbonImmutable::instance($a->starts_at)->setTimezone($this->zone);

        return ['kind' => 'appointment', 'text' => (string) __('Cita :day :time', ['day' => $this->day($at), 'time' => self::time($at)]), 'quote' => null, 'tone' => $at->isSameDay($this->now) ? 'today' : null];
    }

    /**
     * Un compromiso con su día. Si ya pasó y después nadie le escribió, se está enfriando; si alguien le escribió, ya no es en lo que va.
     *
     * @param  Read  $read
     * @return Line|null
     */
    private function promise(array $read, string $on, Lead $lead): ?array
    {
        $day = CarbonImmutable::parse($on, $this->zone);
        $span = $read['span'];
        $end = match ($span) {
            'week' => $day->endOfWeek(CarbonInterface::SUNDAY), 'month' => $day->endOfMonth(), default => $day->endOfDay()
        };
        $late = $end->lt($this->now);
        if ($late && ($end->lt($this->now->subDays(self::LATE_DAYS)) || ($this->pending->chat($lead)[1]?->gt($day) ?? false))) {
            return null;
        }
        $when = match ($span) {
            'week' => $this->now->betweenIncluded($day, $end) ? (string) __('esta semana') : ($day->eq($this->now->startOfWeek(CarbonInterface::MONDAY)->addWeek()) ? (string) __('la próxima semana')
                : (string) __('la semana del :day', ['day' => $day->isoFormat('D [de] MMMM')])),
            'month' => $day->isSameMonth($this->now) ? (string) __('este mes') : (string) __('en :month', ['month' => $day->isoFormat('MMMM')]),
            'month_end' => $day->isSameMonth($this->now) ? (string) __('a fin de mes') : (string) __('a fin de :month', ['month' => $day->isoFormat('MMMM')]),
            default => $this->day($day),
        };
        if ($read['hour'] !== null) {
            $when .= ' '.self::time(CarbonImmutable::parse($on.' '.$read['hour'], $this->zone));
        }
        $what = $read['what'];
        $text = $late ? match ($read['kind']) {
            'we_send' => __('Esperaba :what para :when', ['what' => $what, 'when' => $when]),
            'they_send' => __('Iba a mandar :what :when', ['what' => $what, 'when' => $when]),
            'visit' => __('Iba a pasar :when', ['when' => $when]),
            'pay' => __('Dijo que pagaba :when', ['when' => $when]),
            'talk' => __('Quería hablar :when', ['when' => $when]),
            default => __('Te iba a decir :when', ['when' => $when]),
        } : match ($read['kind']) {
            'we_send' => __('Espera :what para :when', ['what' => $what, 'when' => $when]),
            'they_send' => __('Va a mandar :what :when', ['what' => $what, 'when' => $when]),
            'visit' => __('Va a pasar :when', ['when' => $when]),
            'pay' => __('Dijo que paga :when', ['when' => $when]),
            'talk' => __('Pidió hablar :when', ['when' => $when]),
            'ask_someone' => __('Lo consulta y te dice :when', ['when' => $when]),
            default => __('Lo piensa y te dice :when', ['when' => $when]),
        };

        return ['kind' => $read['kind'], 'text' => (string) $text, 'quote' => $read['quote'], 'tone' => $late ? 'cold' : ($span === 'day' && $day->isSameDay($this->now) ? 'today' : null)];
    }

    /**
     * @param  Read  $read
     * @return Dated
     */
    private function said(array $read): array
    {
        $at = CarbonImmutable::parse($read['at']);
        $days = CalendarDays::since($at, $this->zone, $this->now);
        $what = $read['what'];
        $text = match ($read['kind']) {
            // «Espera los colores que le ibas a mandar»; sin artículo suena mejor «Espera que le mandes…».
            'we_send' => preg_match('/^(?:el|la|los|las|un|una|unos|unas|su|sus)\s/iu', (string) $what) === 1 ? __('Espera :what que le ibas a mandar', ['what' => $what]) : __('Espera que le mandes :what', ['what' => $what]),
            'they_send' => __('Quedó de mandar :what', ['what' => $what]),
            'talk' => __('Pidió que hablen después'),
            'visit' => __('Dijo que va a pasar'),
            'pay' => __('Dijo que va a pagar'),
            'ask_someone' => $what !== null ? __('Lo va a consultar :with', ['with' => self::theirs($what)]) : __('Lo va a consultar con alguien'),
            'comparing' => __('Está comparando opciones'),
            default => __('Lo está pensando'),
        };
        // Desde cuándo: si no, algo de hace un mes se lee como si fuera de hoy.
        $text = $days >= 2 ? __(':text, desde hace :days días', ['text' => $text, 'days' => $days]) : $text;

        return ['kind' => $read['kind'], 'text' => (string) $text, 'quote' => $read['quote'], 'tone' => $days >= self::COLD_DAYS ? 'cold' : null, 'at' => $at];
    }

    /** @return Dated|null */
    private function quote(Lead $lead): ?array
    {
        $q = $this->pending->quote($lead);
        $state = $q?->state();
        if ($q === null || $q->sent_at === null || in_array($state, ['draft', 'cancelled'], true)) {
            return null;
        }
        $at = CarbonImmutable::instance(match ($state) {
            'accepted' => $q->accepted_at ?? $q->sent_at, 'declined' => $q->declined_at ?? $q->sent_at, 'expired' => $q->expires_at ?? $q->sent_at, default => $q->last_viewed_at ?? $q->sent_at
        });
        // Un mensaje suyo de después cuenta más, y también uno nuestro: la cotización ya no es lo último.
        [$in, $out] = $this->pending->chat($lead);
        if (($in !== null && $in->gt($at)) || ($out !== null && $out->gt($at->addMinutes(5)) && $state !== 'expired')) {
            return null;
        }
        $days = CalendarDays::since($at, $this->zone, $this->now);
        $ago = self::ago($days);
        $text = match (true) {
            $state === 'accepted' => __('Aceptó la cotización :ago', ['ago' => $ago]),
            $state === 'declined' => __('Dijo que no a la cotización :ago', ['ago' => $ago]),
            $state === 'expired' => __('La cotización venció :ago', ['ago' => $ago]),
            $q->first_viewed_at !== null => __('Abrió la cotización :ago', ['ago' => $ago]),
            $days === 0 => __('Le mandaste la cotización hoy'),
            default => __('No ha abierto la cotización que le mandaste :ago', ['ago' => $ago]),
        };

        return ['kind' => 'quote', 'text' => (string) $text, 'quote' => null, 'tone' => $state === 'expired' || ($days >= self::COLD_DAYS && $state !== 'accepted') ? 'cold' : null, 'at' => $at];
    }

    /** @return Dated|null */
    private function silence(Lead $lead): ?array
    {
        [$in, $out] = $this->pending->chat($lead);
        $days = $out !== null && ($in === null || $out->gt($in)) ? CalendarDays::since($out, $this->zone, $this->now) : 0;

        return $out === null || $days < 1 ? null
            : ['kind' => 'silence', 'text' => (string) __('Le escribiste :ago y no ha contestado', ['ago' => self::ago($days)]), 'quote' => null, 'tone' => $days >= self::COLD_DAYS ? 'cold' : null, 'at' => $out];
    }

    /**
     * Escribió y nadie le ha contestado, desde hace una hora o más.
     *
     * @return Dated|null
     */
    private function waiting(Lead $lead): ?array
    {
        $since = $this->pending->chat($lead)[2];
        $hours = $since !== null ? (int) floor($since->diffInHours($this->now)) : 0;
        if ($since === null || $hours < 1) {
            return null;
        }
        $days = CalendarDays::since($since, $this->zone, $this->now);
        $ago = $days >= 1 ? self::ago($days) : (string) trans_choice('hace :count hora|hace :count horas', $hours);

        return ['kind' => 'waiting', 'text' => (string) __('Te escribió :ago y falta contestarle', ['ago' => $ago]), 'quote' => null, 'tone' => $days >= 1 ? 'cold' : null, 'at' => $since];
    }

    /** ¿Lleva días sin contestar lo último que le escribimos? Con eso el motivo «No volvió a contestar» ya viene marcado. */
    public function silentDays(Lead $lead): int
    {
        [$in, $out] = $this->pending->chat($lead);

        return $out !== null && ($in === null || $out->gt($in)) ? CalendarDays::since($out, $this->zone, $this->now) : 0;
    }

    /** «hoy», «mañana», «el lunes», «el 12 de enero» */
    private function day(CarbonImmutable $at): string
    {
        return FlowHealthText::date($at, $this->zone, $this->now);
    }

    /** «a las 3 p. m.», «a la 1:30 p. m.» */
    private static function time(CarbonImmutable $at): string
    {
        $time = str_replace(':00', '', Moment::time($at));

        return (string) ($at->hour % 12 === 1 ? __('a la :time', ['time' => $time]) : __('a las :time', ['time' => $time]));
    }

    private static function ago(int $days): string
    {
        return (string) match (true) {
            $days <= 0 => __('hoy'), $days === 1 => __('ayer'), default => __('hace :days días', ['days' => $days])
        };
    }

    /** «con mi socio» es «con su socio» cuando lo cuenta el negocio. */
    private static function theirs(string $what): string
    {
        $what = (string) preg_replace_callback('/\b(mis?|nuestr[oa]s?)\b/iu', fn (array $m): string => str_ends_with(mb_strtolower($m[1]), 's') ? 'sus' : 'su', $what);

        return preg_match('/^con\s/iu', $what) === 1 ? mb_strtolower(mb_substr($what, 0, 1)).mb_substr($what, 1) : 'con '.$what;
    }
}

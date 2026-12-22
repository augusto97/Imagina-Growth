<?php

declare(strict_types=1);

namespace App\Domain\Billing\Platform;

use App\Domain\Backups\Support\BackupHealth;
use App\Domain\Billing\Mail\PlatformAlertMail;
use App\Domain\Billing\Usage\BillingRecipients;
use App\Domain\Workspaces\Models\User;
use App\Support\Monitor\SystemProbe;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Lo que solo arregla quien administra la plataforma (0.77.0, docs/despliegue.md §6): copias de seguridad, Horizon y colas. Pone el
 * punto rojo en «Instalación» y escribe una vez cuando aparece y otra cuando se resuelve (`platform_alerts`). Nunca les
 * llega a los clientes.
 *
 * Lo revisa cada minuto `growth:monitor`, que corre aparte de Horizon y del programador, y el correo sale en el momento y sin
 * pasar por las colas: si lo que se detuvo son las colas, el aviso igual llega.
 */
final class PlatformAlerts
{
    public const BACKUPS = 'backups';

    public const HORIZON = 'horizon';

    public const QUEUES = 'queues';

    /** Si el correo no sale, se vuelve a intentar a los 10 minutos. */
    private const RETRY_MINUTES = 10;

    public function __construct(private readonly SystemProbe $probe, private readonly BackupHealth $backups) {}

    /**
     * Los problemas de este momento, con su texto.
     *
     * @return list<array{key: string, reason: string, title: string, detail: string, tab: string}>
     */
    public function current(): array
    {
        return array_values(array_map(fn (string $key, string $reason): array => ['key' => $key, 'reason' => $reason] + self::text($key, $reason, $this->backups->lastGood()),
            array_keys($problems = array_filter($this->state())), $problems));
    }

    /** Revisa y avisa lo que haga falta. No lanza: un correo que falla no detiene la vigilancia. */
    public function watch(): void
    {
        if (app()->isDownForMaintenance()) {
            return; // se está actualizando: las colas se detienen a propósito
        }
        $now = CarbonImmutable::now();
        $open = DB::table('platform_alerts')->get()->keyBy('key');
        foreach ($this->state() as $key => $reason) {
            $row = $open->get($key);
            if ($reason === '') {
                continue; // no se pudo saber: ni abre ni cierra
            }
            if ($reason === null) {
                // Una alerta de antes por «sin configurar» se cierra sin escribir que ya quedó.
                $quiet = $row !== null && ($row->notified_at === null || $row->reason === BackupHealth::MISSING);
                if ($row !== null && ! $this->stillHigh($key) && ($quiet || $this->send($row, solved: true, now: $now))) {
                    DB::table('platform_alerts')->where('key', $key)->delete();
                }

                continue;
            }
            if ($row === null) {
                DB::table('platform_alerts')->insertOrIgnore(['key' => $key, 'reason' => $reason, 'since' => $now]);
                $row = DB::table('platform_alerts')->where('key', $key)->first();
            } elseif ($row->reason !== $reason) {
                DB::table('platform_alerts')->where('key', $key)->update(['reason' => $reason]);
                $row->reason = $reason;
            }
            if ($row !== null && $row->notified_at === null && $this->due($key, CarbonImmutable::parse((string) $row->since), $now) && $this->send($row, solved: false, now: $now)) {
                DB::table('platform_alerts')->where('key', $key)->update(['notified_at' => $now]);
            }
        }
    }

    /** @return array<string, string|null> problema → motivo, null si está bien o '' si no se pudo saber */
    private function state(): array
    {
        $horizon = $this->probe->horizon();
        $queued = $this->queued();

        return [
            // Sin configurar no es una falla sino algo por hacer (0.79.0): lo dice «Instalación», sin punto rojo ni correo.
            self::BACKUPS => $this->backups->configured() ? $this->backups->problem() : null,
            self::HORIZON => $horizon === 'running' ? null : $horizon,
            self::QUEUES => $queued === null ? '' : ($queued >= self::maxBacklog() ? 'late' : null),
        ];
    }

    /** Unas colas que bajan y suben alrededor del tope no mandan un correo cada vez: se resuelve al bajar a la mitad. */
    private function stillHigh(string $key): bool
    {
        return $key === self::QUEUES && ($this->queued() ?? PHP_INT_MAX) > intdiv(self::maxBacklog(), 2);
    }

    /** ¿Ya lleva lo suficiente? Reiniciar Horizon o un pico de trabajo no es un problema, y un servidor recién instalado todavía no tiene copias. */
    private function due(string $key, CarbonImmutable $since, CarbonImmutable $now): bool
    {
        if ($key === self::BACKUPS) {
            return User::query()->where('created_at', '<=', $now->subHours(BackupHealth::maxAgeHours()))->exists();
        }

        return $since->lessThanOrEqualTo($now->subMinutes((int) config("igr-monitor.alert_after_minutes.{$key}", 5)));
    }

    private function send(object $row, bool $solved, CarbonImmutable $now): bool
    {
        $row = (array) $row;
        $key = (string) $row['key'];
        if ($row['tried_at'] !== null && CarbonImmutable::parse((string) $row['tried_at'])->greaterThan($now->subMinutes(self::RETRY_MINUTES))) {
            return false;
        }
        DB::table('platform_alerts')->where('key', $key)->update(['tried_at' => $now]);
        $text = self::text($key, (string) $row['reason'], $this->backups->lastGood());
        $sent = false;
        foreach (BillingRecipients::platform() as $to) {
            try {
                Mail::to($to)->send(new PlatformAlertMail($key, $solved, $text['title'], $text['detail']));
                $sent = true;
            } catch (Throwable $e) {
                Log::error('igr.platform.alert_mail_failed', ['alert' => $key, 'error' => $e::class]);
            }
        }
        if ($sent) {
            // El siguiente correo de esta fila (el de «ya quedó») no espera.
            DB::table('platform_alerts')->where('key', $key)->update(['tried_at' => null]);
        }

        return $sent;
    }

    private function queued(): ?int
    {
        $queues = $this->probe->queues();

        return $queues === null ? null : array_sum($queues);
    }

    private static function maxBacklog(): int
    {
        return max(1, (int) config('igr-monitor.max_queue_backlog', 10000));
    }

    /** @return array{title: string, detail: string, tab: string} qué pasó, qué hacer y la pestaña de Plataforma que lo muestra */
    private static function text(string $key, string $reason, ?CarbonImmutable $lastGood): array
    {
        return match ($key) {
            self::BACKUPS => self::backups($reason, $lastGood),
            self::HORIZON => ['tab' => 'doctor', 'title' => $reason === 'paused' ? __('Las colas están en pausa') : __('Las colas se detuvieron'),
                'detail' => __('No salen mensajes, no avanzan las automatizaciones y no se envían conversiones. En el servidor corre: sudo systemctl restart growth-horizon.')],
            default => ['tab' => 'doctor', 'title' => __('Las colas van atrasadas'),
                'detail' => __('Hay demasiados trabajos en espera y los mensajes salen tarde. Mira en Horizon qué cola crece y si un proveedor está fallando.')],
        };
    }

    /** @return array{title: string, detail: string, tab: string} */
    public static function backups(string $reason, ?CarbonImmutable $lastGood): array
    {
        return ['tab' => 'backups'] + match ($reason) {
            BackupHealth::MISSING => ['title' => __('Configura las copias de seguridad'),
                'detail' => __('Todavía no se guarda una copia fuera de este servidor. Elige dónde guardarla en Plataforma → Copias de seguridad: así, si el servidor falla, tienes de dónde recuperar los datos.')],
            BackupHealth::NEVER => ['title' => __('Todavía no hay una copia de seguridad buena'),
                'detail' => __('El destino está configurado, pero ninguna copia ha terminado bien. En Plataforma → Copias de seguridad toca «Hacer una copia ahora» y mira el resultado.')],
            default => ['title' => __('La última copia de seguridad buena es del :date', ['date' => $lastGood === null ? '—' : $lastGood->settings(['locale' => 'es'])->isoFormat('D [de] MMMM')]),
                'detail' => __('Las copias de los últimos días fallaron o no se hicieron. Revisa el motivo en Plataforma → Copias de seguridad.')],
        };
    }
}

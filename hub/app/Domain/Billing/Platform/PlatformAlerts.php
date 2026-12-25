<?php

declare(strict_types=1);

namespace App\Domain\Billing\Platform;

use App\Domain\Backups\Support\BackupHealth;
use App\Domain\Billing\Mail\PlatformAlertMail;
use App\Domain\Billing\Usage\BillingRecipients;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\MailSilence;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Sheets\Support\SheetsSetup;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Monitor\SystemProbe;
use App\Support\Monitor\TaskFailures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Lo que solo arregla quien administra la plataforma (0.77.0, docs/despliegue.md §6): copias de seguridad, Horizon y colas y, desde la
 * 0.84.0, las tareas programadas, la entrada de datos, las bases y las tareas que fallan vuelta tras vuelta. Pone el punto rojo
 * en «Instalación» y escribe una vez cuando aparece y otra cuando se resuelve (`platform_alerts`). Nunca les llega a los clientes.
 *
 * Lo revisa cada minuto `growth:monitor`, que corre aparte de Horizon y del programador, y el correo sale en el momento y sin
 * pasar por las colas: si lo que se detuvo son las colas, el aviso igual llega.
 */
final class PlatformAlerts
{
    public const BACKUPS = 'backups';

    public const HORIZON = 'horizon';

    public const QUEUES = 'queues';

    /** Las tareas programadas no corren: ni campañas, ni recordatorios, ni cobros. */
    public const SCHEDULER = 'scheduler';

    /** La base de los eventos (ClickHouse). */
    public const CLICKHOUSE = 'clickhouse';

    /** Lo que llega de los sitios se atrasa o ya casi no cabe. */
    public const INGEST = 'ingest';

    /** Una o más tareas fallan vuelta tras vuelta (`TaskFailures`). */
    public const TASKS = 'tasks';

    /** Falta activar la API de Google Sheets en el proyecto de Google de la plataforma (0.90.0): ningún negocio puede guardar en sus hojas. */
    public const SHEETS = 'sheets';

    /** A ningún negocio le entran los correos (0.96.0): a ellos no se les dice que revisen su reenvío (`MailSilence`). */
    public const MAIL = 'mail';

    /** MariaDB: no hay dónde guardar la alerta, así que va en la caché. */
    public const DATABASE = 'database';

    private const DOWN = 'igr:platform:database-down';

    /** A quién escribirle si la base no responde, cifrado. Se renueva cada hora. */
    private const RECIPIENTS = 'igr:platform:alert-recipients';

    /** Si se suma otra tarea que falla, no se escribe otra vez antes de esto. */
    private const TASKS_EVERY_HOURS = 6;

    /** Si el correo no sale, se vuelve a intentar a los 10 minutos. */
    private const RETRY_MINUTES = 10;

    public function __construct(private readonly SystemProbe $probe, private readonly BackupHealth $backups, private readonly TaskFailures $tasks) {}

    /**
     * Los problemas de este momento, con su texto.
     *
     * @return list<array{key: string, reason: string, title: string, detail: string, tab: string, section?: string}>
     */
    public function current(): array
    {
        return array_values(array_map(fn (string $key, string $reason): array => ['key' => $key, 'reason' => $reason] + $this->text($key, $reason),
            array_keys($problems = array_filter($this->state())), $problems));
    }

    /** Revisa y avisa lo que haga falta. No lanza: un correo que falla no detiene la vigilancia. */
    public function watch(): void
    {
        if (app()->isDownForMaintenance()) {
            return; // se está actualizando: las colas se detienen a propósito
        }
        $now = CarbonImmutable::now();
        if (! $this->probe->dependencies()['mariadb']) {
            $this->databaseDown($now);

            return;
        }
        $this->databaseUp($now);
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
                $this->tasksTold($key, $now);
            } elseif ($key === self::TASKS && $row !== null && $row->notified_at !== null && CarbonImmutable::parse((string) $row->notified_at)->lessThanOrEqualTo($now->subHours(self::TASKS_EVERY_HOURS))
                && $this->tasks->repeated()->contains(fn (\stdClass $f): bool => $f->notified_at === null) && $this->send($row, solved: false, now: $now)) {
                // Una falla vieja sin arreglar no tapa la nueva.
                DB::table('platform_alerts')->where('key', $key)->update(['notified_at' => $now]);
                $this->tasksTold($key, $now);
            }
        }
    }

    private function tasksTold(string $key, CarbonImmutable $now): void
    {
        if ($key === self::TASKS) {
            DB::table(TaskFailures::TABLE)->whereIn('id', $this->tasks->repeated()->pluck('id'))->whereNull('notified_at')->update(['notified_at' => $now]);
        }
    }

    /**
     * La base de datos no responde (0.84.0): ni el panel abre ni se puede guardar la alerta, así que el estado y a quién escribirle
     * salen de la caché. El correo usa los ajustes de envío que la app ya recordaba.
     */
    private function databaseDown(CarbonImmutable $now): void
    {
        $down = Cache::get(self::DOWN);
        $down = is_array($down) ? $down : ['since' => $now->getTimestamp(), 'tried' => 0, 'told' => false];
        if (! $down['told'] && $now->getTimestamp() - $down['since'] >= 60 * self::afterMinutes(self::DATABASE) && $now->getTimestamp() - $down['tried'] >= 60 * self::RETRY_MINUTES) {
            $down['tried'] = $now->getTimestamp();
            $down['told'] = $this->mail(self::DATABASE, false, $this->text(self::DATABASE, 'down'), self::remembered());
        }
        Cache::put(self::DOWN, $down, now()->addDays(7));
    }

    private function databaseUp(CarbonImmutable $now): void
    {
        if ($now->minute === 0 || ! Cache::has(self::RECIPIENTS)) {
            Cache::put(self::RECIPIENTS, Crypt::encryptString((string) json_encode(BillingRecipients::platform())), now()->addDays(30));
        }
        $down = Cache::pull(self::DOWN);
        if (is_array($down) && ($down['told'] ?? false) === true) {
            $this->mail(self::DATABASE, true, $this->text(self::DATABASE, 'down'), BillingRecipients::platform());
        }
    }

    /** @return list<string> */
    private static function remembered(): array
    {
        try {
            $emails = json_decode(Crypt::decryptString((string) Cache::get(self::RECIPIENTS)), true);
        } catch (Throwable) {
            return [];
        }

        return is_array($emails) ? array_values(array_filter($emails, is_string(...))) : [];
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
            // Sin señal de vida tampoco se sabe de ellas (recién reiniciado, un minuto): por eso el correo espera un poco más.
            self::SCHEDULER => ($this->probe->schedulerAge() ?? PHP_INT_MAX) >= 300 ? 'stopped' : null,
            self::CLICKHOUSE => $this->probe->dependencies()['clickhouse'] ? null : 'down',
            self::INGEST => $this->probe->ingest(),
            self::TASKS => $this->tasks->repeated()->isEmpty() ? null : 'failing',
            self::SHEETS => SheetsSetup::isMissing() ? 'off' : null,
            self::MAIL => self::noMail(),
        ];
    }

    /** `setup`: algo de lo que recibe los correos ya no está; `silent`: todo parece bien, pero a nadie le llega nada. */
    private static function noMail(): ?string
    {
        $why = match (true) {
            ! Reception::ready() => null,
            Reception::failing() => 'setup',
            default => MailSilence::forEveryone() !== null ? 'silent' : null,
        };

        return $why !== null && Mailboxes::inUse() > 0 ? $why : null;
    }

    /** Lo que baja y sube alrededor del tope no manda un correo cada vez: se resuelve al bajar a la mitad (la memoria, un poco). */
    private function stillHigh(string $key): bool
    {
        return match ($key) {
            self::QUEUES => ($this->queued() ?? PHP_INT_MAX) > intdiv(self::maxBacklog(), 2),
            self::INGEST => $this->probe->ingest(0.5) === 'late' || $this->probe->ingest(0.9) === 'full',
            default => false,
        };
    }

    /** ¿Ya lleva lo suficiente? Reiniciar Horizon o un pico de trabajo no es un problema, y un servidor recién instalado todavía no tiene copias. */
    private function due(string $key, CarbonImmutable $since, CarbonImmutable $now): bool
    {
        if ($key === self::BACKUPS) {
            return User::query()->where('created_at', '<=', $now->subHours(BackupHealth::maxAgeHours()))->exists();
        }

        return $since->lessThanOrEqualTo($now->subMinutes(self::afterMinutes($key)));
    }

    private static function afterMinutes(string $key): int
    {
        return (int) config("igr-monitor.alert_after_minutes.{$key}", 5);
    }

    private function send(object $row, bool $solved, CarbonImmutable $now): bool
    {
        $row = (array) $row;
        $key = (string) $row['key'];
        if ($row['tried_at'] !== null && CarbonImmutable::parse((string) $row['tried_at'])->greaterThan($now->subMinutes(self::RETRY_MINUTES))) {
            return false;
        }
        DB::table('platform_alerts')->where('key', $key)->update(['tried_at' => $now]);
        $sent = $this->mail($key, $solved, $this->text($key, (string) $row['reason']), BillingRecipients::platform());
        if ($sent) {
            // El siguiente correo de esta fila (el de «ya quedó») no espera.
            DB::table('platform_alerts')->where('key', $key)->update(['tried_at' => null]);
        }

        return $sent;
    }

    /**
     * @param  array{title: string, detail: string, tab: string, section?: string}  $text
     * @param  list<string>  $recipients
     */
    private function mail(string $key, bool $solved, array $text, array $recipients): bool
    {
        $sent = false;
        foreach ($recipients as $to) {
            try {
                Mail::to($to)->send(new PlatformAlertMail($key, $solved, $text['title'], $text['detail'], $text['tab'], $text['section'] ?? ''));
                $sent = true;
            } catch (Throwable $e) {
                Log::error('igr.platform.alert_mail_failed', ['alert' => $key, 'error' => $e::class]);
            }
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

    /** @return array{title: string, detail: string, tab: string, section?: string} qué pasó, qué hacer y la pestaña de Plataforma que lo muestra (y su sección, si va en Ajustes) */
    private function text(string $key, string $reason): array
    {
        return match ($key) {
            self::BACKUPS => self::backups($reason, $this->backups->lastGood()),
            self::HORIZON => ['tab' => 'doctor', 'title' => $reason === 'paused' ? __('Las colas están en pausa') : __('Las colas se detuvieron'),
                'detail' => __('No salen mensajes, no avanzan las automatizaciones y no se envían conversiones. En el servidor corre: sudo systemctl restart growth-horizon.')],
            self::SCHEDULER => ['tab' => 'doctor', 'title' => __('Las tareas programadas se detuvieron'),
                'detail' => __('No salen campañas, recordatorios, seguimientos ni cobros. En el servidor corre: sudo systemctl restart growth-scheduler.')],
            self::DATABASE => ['tab' => 'doctor', 'title' => __('La base de datos no responde'),
                'detail' => __('El panel no abre y no sale ni entra ningún mensaje. En el servidor corre: sudo systemctl restart mariadb. Si no vuelve, revisa que quede espacio en el disco con: df -h.')],
            self::CLICKHOUSE => ['tab' => 'doctor', 'title' => __('La base de los eventos no responde'),
                'detail' => __('Los resultados y los informes no cargan. Los mensajes siguen saliendo, y lo que pasa en los sitios espera y entra cuando vuelva. En el servidor corre: sudo systemctl restart clickhouse-server.')],
            self::INGEST => $reason === 'full'
                ? ['tab' => 'doctor', 'title' => __('Queda poco espacio para lo que llega de los sitios'),
                    'detail' => __('La memoria de las colas está casi llena. Si se llena, dejan de entrar datos y de salir mensajes. Mira en Horizon qué cola crece; si ninguna, el servidor necesita más memoria.')]
                : ['tab' => 'doctor', 'title' => __('Los datos de los sitios llegan tarde'),
                    'detail' => __('Lo que pasa en las tiendas y los sitios tarda en verse, y las automatizaciones salen tarde. En el servidor corre: sudo systemctl restart "growth-ingest@*".')],
            self::TASKS => ['tab' => 'doctor', 'title' => __('Una tarea está fallando en cada vuelta'), 'detail' => $this->failing()],
            self::SHEETS => ['tab' => 'ajustes', 'section' => 'google', 'title' => __('Falta activar Google Sheets en Google Cloud'),
                'detail' => __('Los negocios no pueden guardar en sus hojas de Google. Entra a Google Cloud con el proyecto de la plataforma y activa «Google Sheets API». Los pasos están en Plataforma → Ajustes → Google. Lo que falta por guardar no se pierde: sale solo cuando la actives.')],
            self::MAIL => ['tab' => 'ajustes', 'section' => 'inbound', 'title' => __('A los negocios no les están entrando correos'),
                'detail' => $reason === 'silent' ? self::silence() : __('Hay direcciones conectadas y la plataforma no puede recibir lo que les llega. Lo que falta está en Plataforma → Ajustes → Correo que entra.')],
            default => ['tab' => 'doctor', 'title' => __('Las colas van atrasadas'),
                'detail' => __('Hay demasiados trabajos en espera y los mensajes salen tarde. Mira en Horizon qué cola crece y si un proveedor está fallando.')],
        };
    }

    /** Las direcciones de varios negocios se callaron a la vez. Lo dice también Plataforma → Instalación. */
    public static function silence(): string
    {
        $since = MailSilence::forEveryone()?->setTimezone('America/Bogota')->settings(['locale' => 'es'])->isoFormat('dddd D [de] MMMM') ?? '—';

        return (string) __('Desde el :date no le llega nada a nadie, y hay direcciones que recibían casi todos los días. Revisa en Plataforma → Ajustes → Correo que entra que el registro MX y lo que recibe los correos sigan como estaban, y manda uno de prueba. A los negocios no se les avisó.',
            ['date' => $since]);
    }

    /** Cuáles tareas fallan, en qué negocio y desde cuándo, para el correo y el punto rojo. */
    private function failing(): string
    {
        $rows = $this->tasks->repeated();
        $names = Workspace::query()->whereIn('id', $rows->pluck('workspace_id')->filter()->unique())->pluck('name', 'id');
        $lines = $rows->take(5)->map(function (\stdClass $row) use ($names): string {
            $since = CarbonImmutable::parse((string) $row->since)->setTimezone('America/Bogota')->settings(['locale' => 'es'])->isoFormat('D [de] MMMM, h:mm a');
            $task = (string) __($row->label);

            return $row->workspace_id === ''
                ? (string) __('«:task», desde el :since.', ['task' => $task, 'since' => $since])
                : (string) __('«:task» en :business, desde el :since.', ['task' => $task, 'business' => $names[$row->workspace_id] ?? '—', 'since' => $since]);
        });

        return $lines->implode(' ').' '.($rows->contains('workspace_id', '')
            ? __('El detalle para soporte está en Plataforma → Instalación.')
            : __('Los demás negocios siguen bien. El detalle para soporte está en Plataforma → Instalación.'));
    }

    /** @return array{title: string, detail: string, tab: string} */
    public static function backups(string $reason, ?CarbonImmutable $lastGood): array
    {
        return ['tab' => 'backups'] + match ($reason) {
            BackupHealth::MISSING => ['title' => __('Configura las copias de seguridad'),
                'detail' => __('Todavía no se guarda una copia fuera de este servidor. Elige dónde guardarla en Plataforma → Copias de seguridad: así, si el servidor falla, tienes de dónde recuperar los datos.')],
            BackupHealth::UNREADABLE => ['title' => __('Las copias de seguridad no se podrían leer'),
                'detail' => __('La prueba de esta semana bajó la copia y sus llaves no abrieron los datos. Casi siempre es porque alguien cambió las llaves del servidor. Mira qué hacer en Plataforma → Copias de seguridad.')],
            BackupHealth::NEVER => ['title' => __('Todavía no hay una copia de seguridad buena'),
                'detail' => __('El destino está configurado, pero ninguna copia ha terminado bien. En Plataforma → Copias de seguridad toca «Hacer una copia ahora» y mira el resultado.')],
            default => ['title' => __('La última copia de seguridad buena es del :date', ['date' => $lastGood === null ? '—' : $lastGood->settings(['locale' => 'es'])->isoFormat('D [de] MMMM')]),
                'detail' => __('Las copias de los últimos días fallaron o no se hicieron. Revisa el motivo en Plataforma → Copias de seguridad.')],
        };
    }
}

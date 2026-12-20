<?php

declare(strict_types=1);

namespace App\Domain\Billing\Usage;

use App\Analytics\Ch;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Uso de un espacio de trabajo en un periodo (mes calendario en su zona horaria),
 * calculado desde las tablas de origen (M21):
 * - `orders`: pedidos creados en el mes.
 * - `contacts`: contactos activos (vistos en el sitio, con un pedido o con un mensaje
 *   entrante o saliente en el mes; sin borrados ni fusionados). Sin correo ni teléfono,
 *   solo con un pedido o un mensaje de un canal que identifica a la persona (B16).
 * - `events`: eventos de ClickHouse del mes.
 * - `emails`, `wa_marketing`, `wa_utility` (utilidad y autenticación), `wa_service`
 *   (servicio y transaccional) y `sms`: mensajes salientes enviados en el mes.
 * - `ai_tokens`: tokens de entrada y salida de `ai_usage` que pagó la plataforma (`source = platform`; la clave propia del negocio no cuenta, 0.70.0).
 * `api_requests` no se calcula aquí: lo suma el medidor de la API (`ApiMeter`) y lo agrega ComputeUsage.
 */
final class UsageCalculator
{
    public const METRICS = ['contacts', 'orders', 'events', 'emails', 'wa_marketing', 'wa_utility', 'wa_service', 'sms', 'ai_tokens'];

    /** Canales que no identifican a la persona: un mensaje por ellos no hace facturable a un contacto sin correo ni teléfono. */
    private const ANONYMOUS_CHANNELS = ['web', 'push'];

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} inicio y fin (UTC) del mes del periodo */
    public static function bounds(Workspace $workspace, string $period): array
    {
        $tz = $workspace->timezone ?: 'America/Bogota';
        $start = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $period.'-01 00:00:00', $tz);
        assert($start instanceof CarbonImmutable);

        return [$start->utc(), $start->addMonth()->utc()];
    }

    public static function currentPeriod(Workspace $workspace, ?CarbonImmutable $at = null): string
    {
        return ($at ?? CarbonImmutable::now())->setTimezone($workspace->timezone ?: 'America/Bogota')->format('Y-m');
    }

    /**
     * @param  int|null  $contacts  los contactos activos ya contados en este periodo: con un valor, no se vuelven a contar
     *                              (la consulta más cara; `igr:billing:usage --changed` la deja para la vuelta de cada hora)
     * @return array<string, int>
     */
    public function compute(Workspace $workspace, string $period, ?int $contacts = null): array
    {
        [$from, $to] = self::bounds($workspace, $period);
        $ws = $workspace->id;
        $orders = DB::table('orders')->where('workspace_id', $ws)->where('created_at', '>=', $from)->where('created_at', '<', $to)->count();
        $contacts ??= $this->contacts($ws, $from, $to);

        $messages = DB::table('messages')->where('workspace_id', $ws)->where('direction', 'out')->whereNotNull('sent_at')
            ->where('sent_at', '>=', $from)->where('sent_at', '<', $to)
            ->selectRaw('channel, kind, COUNT(*) AS n')->groupBy('channel', 'kind')->get();
        $out = ['emails' => 0, 'wa_marketing' => 0, 'wa_utility' => 0, 'wa_service' => 0, 'sms' => 0];
        foreach ($messages as $row) {
            $n = (int) $row->n;
            $key = match ((string) $row->channel) {
                'email' => 'emails',
                'sms' => 'sms',
                'whatsapp' => match ((string) $row->kind) {
                    'marketing' => 'wa_marketing',
                    'utility', 'authentication' => 'wa_utility',
                    default => 'wa_service',
                },
                default => null,
            };
            if ($key !== null) {
                $out[$key] += $n;
            }
        }

        $tokens = (int) DB::table('ai_usage')->where('workspace_id', $ws)->where('source', 'platform')
            ->where('date', '>=', $from->setTimezone($workspace->timezone ?: 'America/Bogota')->toDateString())
            ->where('date', '<', $to->setTimezone($workspace->timezone ?: 'America/Bogota')->toDateString())
            ->sum(DB::raw('tokens_in + tokens_out'));

        return ['contacts' => $contacts, 'orders' => $orders, 'events' => $this->events($workspace, $from, $to)] + $out + ['ai_tokens' => $tokens];
    }

    /**
     * Contactos activos del periodo: vistos en el sitio, con un pedido o con un mensaje; sin borrados ni fusionados.
     *
     * Desde la 0.67.0 (auditoría B16) un contacto sin correo ni teléfono solo cuenta con un pedido o un mensaje de un canal
     * que identifica a la persona (WhatsApp, Instagram, Messenger, SMS, correo): un robot que abre el chat de la web o se
     * suscribe a las notificaciones del navegador no sube la factura del negocio.
     */
    public function contacts(string $ws, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $order = fn ($s) => $s->selectRaw('1')->from('orders as o')->whereColumn('o.contact_id', 'c.id')->where('o.workspace_id', $ws)->where('o.created_at', '>=', $from)->where('o.created_at', '<', $to);
        $message = fn ($s) => $s->selectRaw('1')->from('messages as m')->whereColumn('m.contact_id', 'c.id')->where('m.workspace_id', $ws)->where('m.created_at', '>=', $from)->where('m.created_at', '<', $to);

        return DB::table('contacts as c')->where('c.workspace_id', $ws)->whereNull('c.deleted_at')->whereNull('c.merged_into_id')
            ->where(function ($q) use ($from, $to, $order, $message): void {
                $q->where(fn ($known) => $known
                    ->where(fn ($id) => $id->whereNotNull('c.email_bidx')->orWhereNotNull('c.phone_bidx'))
                    ->where(fn ($active) => $active->whereBetween('c.last_seen_at', [$from, $to])->orWhereExists($message)))
                    ->orWhereExists($order)
                    ->orWhereExists(fn ($s) => $message($s)->whereNotIn('m.channel', self::ANONYMOUS_CHANNELS));
            })->count();
    }

    private function events(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): int
    {
        try {
            return (int) Ch::forWorkspace($workspace)->value(
                'SELECT count() FROM events WHERE workspace_id = {workspace_id:UInt32} AND occurred_at >= parseDateTime64BestEffort({from:String}, 3) AND occurred_at < parseDateTime64BestEffort({to:String}, 3)',
                ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
            );
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentFrictions;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * «9 personas pidieron cita y no había espacio» (0.89.0, docs/diseno/se-mantiene-solo.md §6): sale de lo que devolvió la herramienta de horarios,
 * no de lo que escribió la IA. El turno queda con el servicio en `friction_id`. Si después le encontró una hora o la persona agendó, deja de
 * contar: se revisa cada noche.
 */
final class FrictionSlots
{
    private const TOOL = 'offer_appointment_slots';

    /**
     * Volvió sin horarios. No es falta de espacio que ya lo haya agendado las veces que se puede o no le toque (`reason`), ni que venza su paquete.
     *
     * @param  array<string, mixed>  $out
     */
    public static function full(array $out): bool
    {
        return ($out['available'] ?? true) === false && ! isset($out['reason']) && ! isset($out['package_limit']) && ! isset($out['package_expires']);
    }

    /** Marca los turnos nuevos sin espacio y suelta los de quien ya encontró hora. */
    public static function mark(string $workspaceId, CarbonInterface $since): void
    {
        $services = BookingService::query()->where('workspace_id', $workspaceId)->pluck('name', 'id');
        if ($services->isEmpty()) {
            return;
        }
        $full = [];
        AgentTurn::query()->where('workspace_id', $workspaceId)->whereNull('friction_id')->where('created_at', '>=', $since)->where('is_test', false)->whereNotNull('conversation_id')
            ->whereRaw('LOCATE(?, tool_calls) > 0', [self::TOOL])->whereRaw('LOCATE(?, tool_calls) > 0', ['available\":false'])
            ->select(['id', 'tool_calls'])->chunkById(200, function ($turns) use (&$full, $services): void {
                foreach ($turns as $turn) {
                    // La última búsqueda del turno manda: el sábado no había y el lunes sí.
                    $last = null;
                    foreach (FrictionSignals::calls($turn) as [$tool, $in, $out]) {
                        $last = $tool === self::TOOL ? [$in, $out] : $last;
                    }
                    if ($last === null || ! self::full($last[1])) {
                        continue;
                    }
                    $id = PrefixedId::decode(BookingService::ID_PREFIX, (string) ($last[0]['service_id'] ?? '')) ?? $services->search((string) ($last[1]['service'] ?? ''), true);
                    if (is_string($id) && $services->has($id)) {
                        $full[$id][] = $turn->id;
                    }
                }
            });
        foreach ($full as $service => $turns) {
            FrictionSignals::link($turns, (string) $service);
        }
        self::release($workspaceId, array_values(array_map('strval', $services->keys()->all())));
    }

    /**
     * Quien después encontró una hora en el chat o agendó por cualquier lado ya no está sin espacio.
     *
     * @param  list<string>  $services
     */
    private static function release(string $workspaceId, array $services): void
    {
        $floor = now()->subDays(AgentFrictions::DAYS);
        $turns = AgentTurn::query()->where('workspace_id', $workspaceId)->whereIn('friction_id', $services)->where('created_at', '>=', $floor)->get(['id', 'conversation_id', 'created_at']);
        if ($turns->isEmpty()) {
            return;
        }
        $done = [];
        foreach ($turns->groupBy('conversation_id')->chunk(300) as $chats) {
            $ids = array_map('strval', $chats->keys()->all());
            $contacts = Conversation::query()->whereIn('id', $ids)->pluck('contact_id', 'id');
            $booked = Appointment::query()->where('workspace_id', $workspaceId)->whereIn('contact_id', $contacts->unique()->values())->where('created_at', '>=', $floor)
                ->selectRaw('contact_id, MAX(created_at) AS at')->groupBy('contact_id')->toBase()->pluck('at', 'contact_id');
            $offered = AgentTurn::query()->where('workspace_id', $workspaceId)->whereIn('conversation_id', $ids)->where('created_at', '>=', $floor)->where('is_test', false)
                ->whereRaw('LOCATE(?, tool_calls) > 0', [self::TOOL])->whereRaw('LOCATE(?, tool_calls) > 0', ['available\":true'])
                ->selectRaw('conversation_id, MAX(created_at) AS at')->groupBy('conversation_id')->toBase()->pluck('at', 'conversation_id');
            foreach ($chats as $chat => $rows) {
                $after = array_filter([$booked[$contacts[$chat] ?? ''] ?? null, $offered[$chat] ?? null]);
                $last = $after === [] ? null : Carbon::parse((string) max($after));
                foreach ($rows as $turn) {
                    if ($last !== null && $turn->created_at?->lte($last) === true) {
                        $done[] = $turn->id;
                    }
                }
            }
        }
        FrictionSignals::link($done, FrictionSignals::NOTHING);
    }
}

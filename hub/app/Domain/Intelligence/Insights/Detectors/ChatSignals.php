<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Detectors;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Lo que comparten los detectores de los chats (#25 a #28, 0.29.0, revisión de módulos R7): cuándo escribió cada persona
 * y cuándo le respondieron, las ventas desde conversaciones (las de `MoneyGenerated`, la misma cifra del Inicio), si la
 * IA atiende todo y el estimado redondo. Sin datos personales: solo IDs internos, horas y montos.
 */
final class ChatSignals
{
    /** Estados de un saliente que no llegó a la persona: no cuentan como respuesta. */
    private const NOT_SENT = ['failed', 'denied', 'skipped', 'deferred'];

    public function __construct(private readonly MoneyGenerated $money, private readonly AiAvailability $ai) {}

    /**
     * Por cada chat con un entrante en el periodo (solo personas que son clientes o posibles clientes), cuándo escribió
     * primero y cuándo salió la primera respuesta después (del equipo, la IA o la app de WhatsApp Business; null si no la
     * hubo). Dos consultas, nunca una por chat.
     *
     * @return list<array{conversation_id: string, contact_id: string, asked_at: CarbonImmutable, replied_at: CarbonImmutable|null}>
     */
    public function firstReplies(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $asked = DB::table('messages')->where('workspace_id', $workspace->id)->where('direction', 'in')->whereNotNull('conversation_id')
            ->where('created_at', '>=', $from->utc())->where('created_at', '<', $to->utc());
        ContactRelationship::onlyBusiness($asked);
        $rows = $asked->groupBy('conversation_id', 'contact_id')->selectRaw('conversation_id, contact_id, MIN(created_at) AS asked_at')->get();

        return $this->withReplies($workspace, array_values(array_map(fn ($r) => ['conversation_id' => (string) $r->conversation_id, 'contact_id' => (string) $r->contact_id,
            'asked_at' => CarbonImmutable::parse((string) $r->asked_at, 'UTC')], $rows->all())));
    }

    /**
     * La primera respuesta de cada chat después de una hora dada (la llegada desde un anuncio, por ejemplo).
     *
     * @param  list<array{conversation_id: string, contact_id: string, asked_at: CarbonImmutable}>  $items
     * @return list<array{conversation_id: string, contact_id: string, asked_at: CarbonImmutable, replied_at: CarbonImmutable|null}>
     */
    public function withReplies(Workspace $workspace, array $items): array
    {
        if ($items === []) {
            return [];
        }
        $since = min(array_map(fn (array $i) => $i['asked_at'], $items));
        $outs = [];
        foreach (array_chunk(array_values(array_unique(array_column($items, 'conversation_id'))), 500) as $chunk) {
            DB::table('messages')->where('workspace_id', $workspace->id)->where('direction', 'out')->whereIn('conversation_id', $chunk)
                ->where('created_at', '>=', $since->utc())->whereNotIn('status', self::NOT_SENT)
                ->where(fn ($q) => $q->whereNull('source_type')->orWhere('source_type', '!=', 'history'))
                ->orderBy('created_at')->get(['conversation_id', 'created_at'])
                ->each(function ($r) use (&$outs): void {
                    $outs[(string) $r->conversation_id][] = CarbonImmutable::parse((string) $r->created_at, 'UTC');
                });
        }

        return array_map(function (array $i) use ($outs): array {
            $reply = null;
            foreach ($outs[$i['conversation_id']] ?? [] as $at) {
                if ($at->greaterThanOrEqualTo($i['asked_at'])) {
                    $reply = $at;
                    break;
                }
            }

            return $i + ['replied_at' => $reply];
        }, $items);
    }

    /**
     * Las ventas desde conversaciones del periodo por persona (`MoneyGenerated::listSales`, alcance `conversations`):
     * la misma regla que el Inicio y «Chats y ventas».
     *
     * @return array<string, list<array{at: CarbonImmutable, amount: float}>> por contacto, de la más vieja a la más nueva
     */
    public function salesByContact(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        foreach ($this->money->listSales($workspace, $from, $to, 'conversations', PHP_INT_MAX)['rows'] as $row) {
            if ($row['contact_id'] === null || $row['at'] === null) {
                continue;
            }
            $out[$row['contact_id']][] = ['at' => CarbonImmutable::parse($row['at']), 'amount' => (float) $row['amount']];
        }
        foreach ($out as &$list) {
            usort($list, fn (array $a, array $b) => $a['at'] <=> $b['at']);
        }

        return $out;
    }

    /**
     * El monto de la primera venta de la persona desde una hora y dentro de `days` días; null si no compró.
     *
     * @param  array<string, list<array{at: CarbonImmutable, amount: float}>>  $sales
     */
    public static function boughtAfter(array $sales, string $contactId, CarbonImmutable $at, int $days): ?float
    {
        $until = $at->addDays($days);
        foreach ($sales[$contactId] ?? [] as $sale) {
            if ($sale['at']->greaterThanOrEqualTo($at) && $sale['at']->lessThanOrEqualTo($until)) {
                return $sale['amount'];
            }
        }

        return null;
    }

    /** Si la IA atiende todos los chats a toda hora (encendida, con IA disponible, «siempre» y a todos). */
    public function aiAttendsEverything(Workspace $workspace): bool
    {
        $settings = AgentConfig::published($workspace->id)->settings;
        if (! $settings->enabled || $this->ai->reason($workspace->id) !== null) {
            return false;
        }
        $rules = $settings->attentionRules();

        return $rules['when'] === 'always' && $rules['who'] === 'everyone';
    }

    /**
     * La acción de los chats que esperan: «Prende la atención automática» si la IA no atiende todo, o «Ver los que
     * esperan» en la bandeja si ya lo hace (entonces lo que falta es el equipo).
     *
     * @return array{label: string, to: string, kind: string}
     */
    public function waitingAction(Workspace $workspace, string $seeLabel): array
    {
        return $this->aiAttendsEverything($workspace)
            ? ['label' => $seeLabel, 'to' => 'bandeja', 'kind' => 'link']
            : ['label' => __('Prende la atención automática'), 'to' => 'bandeja/agente?seccion=atiende&parte=horario', 'kind' => 'link'];
    }

    /** Un estimado redondo (dos cifras significativas: 187.432 → 190.000): es una estimación, no una cuenta exacta. */
    public static function round(float $amount): float
    {
        if ($amount <= 0) {
            return 0.0;
        }
        $digits = (int) floor(log10($amount)) - 1;

        return round($amount / 10 ** $digits) * 10 ** $digits;
    }
}

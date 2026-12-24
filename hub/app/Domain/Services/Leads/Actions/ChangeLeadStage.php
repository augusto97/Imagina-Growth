<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Actions;

use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Close\StageFill;
use App\Domain\Services\Leads\Close\StageGate;
use App\Domain\Services\Leads\Jobs\SendLeadConversion;
use App\Domain\Services\Leads\Jobs\SendQualifiedLead;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\LeadDefaults;
use App\Domain\Services\Leads\Support\LeadEvents;
use App\Domain\Services\Leads\Support\LeadScorer;
use App\Domain\Services\Leads\Support\PastSale;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Services\Leads\Support\StageRules;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mueve un lead de etapa (M18). Ganado guarda `won_at` (y el valor si viene),
 * emite `lead.won` y encola la conversión offline a Meta y Google; perdido
 * guarda `lost_at` y el motivo y emite `lead.lost`; volver a una etapa abierta
 * limpia ambos. Salir de la primera etapa a mano marca la primera respuesta.
 * Entrar a una etapa de cotización (propuesta, cotizado u oferta) emite
 * `quote.sent` (v8). Corre con el espacio de trabajo activo.
 *
 * Con `$order` (0.41.0, `WinLeadFromOrder`): el lead lo ganó un pedido pagado. Guarda `won_order_id` y el número en la
 * actividad y no encola la conversión offline: la compra ya salió a Meta y Google como pedido, y en «Dinero generado»
 * cuenta como pedido, no como lead. Salir de ganado borra el pedido.
 *
 * Sacarlo de ganado y devolverlo es la misma venta (0.84.0, `PastSale`): conserva su fecha y su pedido, y no repite `lead.won` ni
 * la conversión. `$sameOrder` es lo que dijo la persona sobre ese pedido (null: se deduce). Pasar de una etapa ganada a otra tampoco
 * es otra venta. Un lead ganado sin pedido vale como mínimo lo que pagó por sus enlaces.
 *
 * `won_by_payment` (0.85.0) queda marcado si al ganarse ya había pagado algo: en las ventas cuenta cada pago en su fecha y no su
 * valor (`LeadMoney`). Al que gana el equipo sin ningún pago se le cuenta el valor.
 *
 * El lead se vuelve a leer con su fila bloqueada (0.84.0): si su pago entra a la vez, no queda abierto y ganado. Lo que mueve una
 * persona guarda cómo estaba (`before` en la actividad) para «Deshacer» (`UndoLeadMove`); por eso los avisos a los anuncios
 * esperan `UNDO_SECONDS`.
 *
 * Lead calificado (0.46.0): entrar por primera vez a la etapa calificada del embudo (`StageRules::qualifiedStage`) o a
 * una abierta que viene después encola `Jobs\SendQualifiedLead` (`QualifiedLead` a Meta, una vez por lead). Con `$why`
 * (la IA lo movió con `move_lead_stage`) el motivo queda en la actividad.
 *
 * Con `$into` (0.78.0) el lead abierto pasa a otro embudo, a una de sus etapas abiertas. La actividad guarda `funnel` con
 * los dos nombres, y desde ahí cuentan los indicadores del embudo nuevo.
 *
 * Los datos que pide cada etapa (0.92.0, `Close\StageGate`) solo frenan a las personas (`by: user`): si a la etapa le falta uno, sale
 * `StageNeedsData` con lo que falta. `$fill` trae lo que la persona confirmó o que la mueve sin eso. Los demás la mueven igual.
 *
 * Al perderlo (0.92.0, `Close\LostReasons`) quedan el motivo de la lista del negocio (`lost_reason_key`) y, aparte, lo que se escribió.
 */
final class ChangeLeadStage
{
    /** Lo que esperan los avisos a los anuncios, por si quien lo movió lo deshace. */
    public const UNDO_SECONDS = 60;

    /** Lo que cambia en un lead al moverlo: con esto se deja como estaba. */
    public const STATE = ['pipeline_id', 'stage', 'stage_changed_at', 'value_ws', 'won_at', 'won_order_id', 'won_by_payment', 'last_win', 'lost_at', 'lost_reason', 'lost_reason_key', 'lost_reason_batch', 'first_response_at'];

    public function __construct(private readonly LeadEvents $events) {}

    /**
     * @param  'user'|'system'|'ai'|'api'  $by
     * @param  array{id: string, number: string|null}|null  $order  el pedido pagado que lo gana (solo hacia una etapa ganada)
     * @param  string|null  $why  por qué lo movió la IA (en la actividad)
     * @param  bool|null  $sameOrder  si vuelve a ganado: ¿es la venta del pedido con el que ya se había ganado?
     * @param  StageFill|null  $fill  lo que contestó la persona sobre los datos que pide la etapa
     * @param  string|null  $lostKey  el motivo de la lista del negocio, si se pierde
     */
    public function handle(Workspace $workspace, Lead $lead, string $to, string $by = 'user', ?string $actor = null, ?string $value = null, ?string $lostReason = null, ?array $order = null, ?string $why = null, ?LeadPipeline $into = null, ?bool $sameOrder = null, ?StageFill $fill = null, ?string $lostKey = null): Lead
    {
        return DB::transaction(function () use ($workspace, $lead, $to, $by, $actor, $value, $lostReason, $order, $why, $into, $sameOrder, $fill, $lostKey): Lead {
            self::reread($lead);

            return $this->move($workspace, $lead, $to, $by, $actor, $value, $lostReason, $order, $why, $into, $sameOrder, $fill, $lostKey);
        });
    }

    /** Lo último que se guardó del lead, con su fila bloqueada hasta que termine la transacción. Lo que traía sin guardar se conserva. */
    public static function reread(Lead $lead): void
    {
        $row = Lead::query()->lockForUpdate()->find($lead->id);
        if ($row === null) {
            throw ValidationException::withMessages(['stage' => __('Este lead ya no está en el embudo.')]);
        }
        $unsaved = $lead->getDirty();
        $lead->setRawAttributes($row->getAttributes(), true);
        $lead->setRawAttributes(array_merge($row->getAttributes(), $unsaved));
    }

    /**
     * @param  'user'|'system'|'ai'|'api'  $by
     * @param  array{id: string, number: string|null}|null  $order
     */
    private function move(Workspace $workspace, Lead $lead, string $to, string $by, ?string $actor, ?string $value, ?string $lostReason, ?array $order, ?string $why, ?LeadPipeline $into, ?bool $sameOrder, ?StageFill $fill, ?string $lostKey): Lead
    {
        $current = Pipelines::for($lead);
        $pipeline = $into ?? $current;
        $moved = $pipeline->id !== $current->id;
        $stage = $pipeline->stage($to);
        if ($stage === null) {
            throw ValidationException::withMessages(['stage' => __('Esa etapa no existe en el pipeline.')]);
        }
        if ($moved && (! $lead->isOpen() || $stage['kind'] !== 'open')) {
            throw ValidationException::withMessages(['pipeline' => __('Solo un lead abierto puede pasar a otro embudo, y a una de sus etapas abiertas.')]);
        }
        $before = array_intersect_key($lead->getAttributes(), array_flip(self::STATE));
        $from = $lead->stage;
        $wonAt = $lead->won_at;
        $won = $stage['kind'] === 'won';
        $value = $value !== null && is_numeric($value) && (float) $value >= 0 ? number_format((float) $value, 2, '.', '') : null;
        // La venta de antes, si vuelve a ganado por ella.
        $back = $won && $wonAt === null && $order === null ? PastSale::back($lead, $value, $sameOrder) : null;
        if ($won && $wonAt === null && $back === null && $value === null && $sameOrder === false && PastSale::valueIsOfItsOrder($lead)) {
            $lead->value_ws = null; // es otra venta y todavía no se sabe de cuánto
        }
        if ($value !== null) {
            $lead->value_ws = $value;
        }
        // Lo que pide la etapa: solo a las personas.
        $asked = $by === 'user' ? StageGate::pass($workspace, $lead, $pipeline, $stage, $actor ?? $by, $moved, isset($back['order']), $fill) : null;
        if ($from === $to && ! $moved) {
            $lead->value_ws = $won ? self::worth($lead) : $lead->value_ws;
            $lead->save();
            if (($asked['filled'] ?? []) !== []) {
                LeadActivity::log($lead, 'filled', $actor ?? $by, ['fields' => $asked['filled']]);
            }

            return $lead;
        }
        if (($asked['undo'] ?? []) !== []) {
            $before['fill'] = encrypt($asked['undo']); // son datos de la persona: la historia no los guarda en claro
        }
        $now = now();
        $lead->pipeline_id = $moved ? $pipeline->id : $lead->pipeline_id;
        $lead->stage = $to;
        $lead->stage_changed_at = $now;
        $lead->last_activity_at = $now;
        $order = $won ? $order : null;
        if ($won) {
            if ($wonAt === null) {
                $lead->won_at = $back !== null ? Carbon::instance($back['at']) : $now;
                $lead->won_order_id = $order['id'] ?? ($back['order'] ?? null)?->id;
                $lead->won_by_payment = $lead->won_order_id === null && ($back !== null ? $back['by_payment'] : PastSale::paidByLinks($lead) !== null);
                $lead->last_win = null;
            }
            if ($order !== null) {
                PastSale::setApart($lead); // el lead vale lo del pedido: lo que pagó por enlaces cuenta aparte
            }
            if (isset($back['order'])) {
                $lead->value_ws = Decimal::of((string) ($back['order']->total_ws ?? '0'));
                $order = ['id' => $back['order']->id, 'number' => $back['order']->number !== null ? (string) $back['order']->number : null];
            }
            $lead->value_ws = self::worth($lead);
            $lead->lost_at = null;
            $lead->lost_reason = null;
            $lead->lost_reason_key = null;
        } else {
            if ($wonAt !== null) {
                PastSale::remember($lead, $wonAt);
            }
            $lost = $stage['kind'] === 'lost';
            $lead->won_at = null;
            $lead->won_order_id = null;
            $lead->won_by_payment = false;
            $lead->lost_at = $lost ? $now : null;
            [$lead->lost_reason_key, $lead->lost_reason] = $lost ? ($reasons = LostReasons::for($workspace->id))->read($lostKey, $lostReason) : [null, null];
        }
        $lead->lost_reason_batch = null;
        if ($lead->first_response_at === null && $by === 'user' && ! $moved && $stage['kind'] !== 'lost' && $from === Pipelines::firstOpen($pipeline)) {
            $lead->first_response_at = $now;
        }
        $lead->save();
        if ($lead->isOpen()) {
            LeadScorer::mirror($lead);
        }
        $seq = LeadActivity::query()->where('lead_id', $lead->id)->whereIn('kind', LeadActivity::MOVES)->count() + 1;
        LeadActivity::log($lead, 'stage', $actor ?? $by, array_filter(['from' => $from, 'to' => $to, 'reason' => $lead->lost_reason, 'reason_key' => $lead->lost_reason_key, 'reason_label' => isset($reasons) ? $reasons->label($lead->lost_reason_key) : null, 'value' => $won ? $lead->value_ws : null,
            'funnel' => $moved ? ['from' => $current->name, 'to' => $pipeline->name] : null,
            'filled' => ($asked['filled'] ?? []) ?: null, 'without' => ($asked['without'] ?? []) ?: null,
            'order' => $order !== null ? ($order['number'] ?? '') : null, 'why' => $why !== null && trim($why) !== '' ? mb_substr(trim($why), 0, 200) : null,
            'before' => $by === 'user' ? $before : null], fn ($v) => $v !== null));

        $this->events->stageChanged($workspace, $lead, $from, $to, $by, $seq);
        if (in_array($to, LeadDefaults::QUOTE_STAGES, true) && ! in_array($from, LeadDefaults::QUOTE_STAGES, true)) {
            $this->events->quoteSent($workspace, $lead, $to, $seq);
        }
        if ($won) {
            if ($wonAt === null && $back === null) {
                $this->events->won($workspace, $lead);
            }
            if ($wonAt === null && $lead->won_order_id === null) {
                SendLeadConversion::dispatch($workspace->id, $lead->id)->afterCommit()->delay(self::UNDO_SECONDS);
            }
        } elseif ($stage['kind'] === 'lost') {
            $this->events->lost($workspace, $lead);
        } elseif ($lead->getAttribute('qualified_conversion_at') === null && self::reachesQualified($pipeline, $to)) {
            SendQualifiedLead::dispatch($workspace->id, $lead->id)->afterCommit()->delay(self::UNDO_SECONDS);
        }

        return $lead;
    }

    /** El valor de un lead ganado: sin pedido, como mínimo lo que ya pagó por sus enlaces. */
    private static function worth(Lead $lead): ?string
    {
        $paid = $lead->won_order_id === null ? PastSale::paidByLinks($lead) : null;

        return $paid !== null && (float) $paid > (float) ($lead->value_ws ?? 0) ? $paid : $lead->value_ws;
    }

    /** ¿La etapa abierta `$to` es la calificada o una que viene después en el embudo? */
    public static function reachesQualified(LeadPipeline $pipeline, string $to): bool
    {
        $qualified = StageRules::qualifiedStage($pipeline);
        if ($qualified === null) {
            return false;
        }
        $keys = array_column($pipeline->stages, 'key');
        $at = array_search($to, $keys, true);
        $from = array_search($qualified, $keys, true);

        return $at !== false && $from !== false && $at >= $from && $pipeline->kindOf($to) === 'open';
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Actions;

use App\Domain\Services\Leads\Close\StageFill;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\LeadViewer;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Una persona pasa un lead de etapa, desde el panel o desde Claude y ChatGPT (0.90.0): `ChangeLeadStage` con lo que se le pregunta a una
 * persona. Sacar uno ganado pide `$leaveWon` (0.84.0): su venta deja de contar, y puede que lo haya ganado un pago que acaba de entrar y
 * que quien lo mueve todavía no ha visto. Si a la etapa le falta un dato (0.92.0), sale `Close\StageNeedsData`: se repite con lo que
 * confirmó o con que la mueve sin eso (`$fill`).
 */
final class MoveLead
{
    public function __construct(private readonly ChangeLeadStage $change) {}

    /**
     * @param  bool|null  $sameOrder  si vuelve a ganado: ¿es la venta del pedido con el que ya se había ganado? (null: se deduce)
     * @param  StageFill|null  $fill  lo que contestó sobre los datos que pide la etapa (0.92.0)
     * @param  string|null  $lostKey  el motivo de la lista del negocio, si se pierde (0.92.0)
     */
    public function handle(Workspace $workspace, LeadViewer $who, Lead $lead, string $to, ?string $value = null, ?string $lostReason = null, ?LeadPipeline $into = null, ?bool $sameOrder = null, bool $leaveWon = false, ?StageFill $fill = null, ?string $lostKey = null): Lead
    {
        return DB::transaction(function () use ($workspace, $who, $lead, $to, $value, $lostReason, $into, $sameOrder, $leaveWon, $fill, $lostKey): Lead {
            ChangeLeadStage::reread($lead);
            $stages = Pipelines::for($lead);
            if ($lead->won_at !== null && ! $leaveWon && ($into ?? $stages)->kindOf($to) !== 'won') {
                throw ValidationException::withMessages(['leave_won' => __('Este lead ya está en «:stage»: puede que acabe de pagar. Si lo quieres sacar de ahí, confírmalo.', ['stage' => $stages->stage($lead->stage)['label'] ?? $lead->stage])]);
            }

            return $this->change->handle($workspace, $lead, $to, $who->by(), $who->actor(), $value, $lostReason, into: $into, sameOrder: $sameOrder, fill: $fill, lostKey: $lostKey);
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Tools;

use App\Domain\Mcp\Leads\LeadCards;
use App\Domain\Mcp\Leads\McpLeads;
use App\Domain\Mcp\Support\McpContext;
use App\Domain\Services\Leads\Actions\EditLead;
use App\Domain\Services\Leads\Actions\MoveLead;
use App\Domain\Services\Leads\Actions\UndoLeadMove;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Close\StageAsks;
use App\Domain\Services\Leads\Close\StageFill;
use App\Domain\Services\Leads\Close\StageNeedsData;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\LeadViewer;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Cambiar un lead, con las mismas reglas del panel (`EditLead` y `MoveLead`): todo o nada, y mover deja historia, corre lo mismo y se
 * puede deshacer. Si a la etapa le falta un dato (0.92.0), lo dice con cómo mandarlo, como la pantalla.
 */
#[Title('Cambiar un lead')]
#[Description('Pasa un lead de etapa (también a ganado o perdido) o cambia su valor, el servicio, quién lo lleva o el próximo paso; solo lo que se mande, y si algo no se puede no cambia nada. Mover uno hace lo mismo que en el panel: queda en su historia y corren las automatizaciones y los avisos a los anuncios que el negocio tenga, que pueden escribirle al cliente. Con undo=true, quien lo movió lo deja como estaba durante 10 minutos.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsOpenWorld]
final class UpdateLeadTool extends Tool
{
    protected string $name = 'update_lead';

    /** Lo que se compara para decir qué cambió. */
    private const FIELDS = ['stage', 'funnel', 'value', 'service', 'owner', 'next_step', 'next_step_at', 'lost_reason'];

    public function handle(Request $request, EditLead $edit, MoveLead $move, UndoLeadMove $undo): Response
    {
        if (($denied = McpContext::deny('leads:write')) !== null) {
            return $denied;
        }
        $who = McpLeads::viewer();
        $lead = McpLeads::lead($who, $request->get('lead_id'));
        $data = $request->validate([
            'stage' => ['nullable', 'string', 'max:80'],
            'funnel' => ['nullable', 'string', 'max:120'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'service' => ['nullable', 'string', 'max:160'],
            'owner' => ['nullable', 'string', 'max:120'],
            'next_step' => ['nullable', 'string', 'max:255'],
            'next_step_at' => ['nullable', 'string', 'max:40'],
            'lost_reason' => ['nullable', 'string', 'max:120'],
            'leave_won' => ['nullable', 'boolean'],
            'details' => ['nullable', 'array', 'max:'.StageAsks::MAX],
            'anyway' => ['nullable', 'boolean'],
            'undo' => ['nullable', 'boolean'],
        ]);
        $workspace = McpContext::workspace();
        $before = LeadCards::rows($who, [$lead])[0];
        if ((bool) ($data['undo'] ?? false)) {
            return $this->answer($who, $undo->handle($workspace, $lead, $who->userId ?? '-'), $before);
        }

        $into = filled($data['funnel'] ?? null) ? McpLeads::funnel($data['funnel']) : null;
        $funnel = Pipelines::for($lead);
        $into = $into?->id === $funnel->id ? null : $into;
        $to = filled($data['stage'] ?? null) ? McpLeads::stage($into ?? $funnel, $data['stage']) : ($into !== null ? Pipelines::firstOpen($into) : null);
        $value = isset($data['value']) ? (string) $data['value'] : null;
        $wins = $to !== null && ($into ?? $funnel)->kindOf($to) === 'won';
        $changes = $this->changes($data, $who, $lead) + ($value !== null && ! $wins ? ['value' => $value] : []);
        if ($changes === [] && $to === null) {
            McpLeads::fail('lead_id', __('Di qué cambiar: la etapa, el valor, el servicio, quién lo lleva, el próximo paso o, si ya se perdió, el motivo.'));
        }
        DB::transaction(function () use ($workspace, $who, &$lead, $changes, $to, $into, $wins, $value, $data, $edit, $move): void {
            if ($changes !== []) {
                $edit->handle($workspace, $who, $lead, $changes);
            }
            if ($to !== null && ($into !== null || $to !== $lead->stage || $wins)) {
                $lead = $this->move($move, $workspace, $who, $lead, $to, $wins ? $value : null, $data, $into);
            }
        });

        return $this->answer($who, $lead, $before, moved: $to !== null);
    }

    /**
     * Lo que cambia sin moverlo de etapa. Un texto vacío lo deja en blanco.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function changes(array $data, LeadViewer $who, Lead $lead): array
    {
        $changes = array_filter(['service' => $data['service'] ?? null, 'next_step' => $data['next_step'] ?? null], fn ($v) => $v !== null);
        if (isset($data['next_step_at'])) {
            $changes['next_step_at'] = $data['next_step_at'] === '' ? null : McpLeads::when($data['next_step_at'], 'next_step_at')->toIso8601String();
        }
        if (filled($data['owner'] ?? null)) {
            $owner = strtolower(trim($data['owner'])) === 'none' ? null : McpLeads::member($who, $data['owner']);
            if (! $who->seesAll && $owner?->id !== $lead->owner_id) {
                McpLeads::fail('owner', __('Solo un dueño, administrador o mercadeo puede reasignar leads.'));
            }
            $changes += $who->seesAll ? ['owner_id' => $owner?->publicId()] : [];
        }

        return $changes + (isset($data['lost_reason']) && $lead->lost_at !== null ? ['lost_reason' => $data['lost_reason']] : []);
    }

    /** @param array<string, mixed> $data */
    private function move(MoveLead $move, Workspace $workspace, LeadViewer $who, Lead $lead, string $to, ?string $value, array $data, ?LeadPipeline $into): Lead
    {
        try {
            return $move->handle($workspace, $who, $lead, $to, $value, $data['lost_reason'] ?? null, into: $into, leaveWon: (bool) ($data['leave_won'] ?? false),
                fill: new StageFill(self::details($data['details'] ?? null), (bool) ($data['anyway'] ?? false)));
        } catch (StageNeedsData $e) {
            McpLeads::fail('stage', self::asked($e));
        } catch (ValidationException $e) {
            if (! isset($e->errors()['leave_won'])) {
                throw $e;
            }
            McpLeads::fail('leave_won', $e->getMessage().' '.__('Si la persona lo confirma, repite el cambio con leave_won=true.'));
        }
    }

    /**
     * Lo que manda el asistente sobre los datos que pide la etapa, como lo manda la pantalla. Vacío es «ya se le preguntó»: frena solo lo
     * obligatorio que nadie sabe, no lo opcional ni lo que la IA ya leyó en el chat.
     *
     * @return array<string, mixed>
     */
    private static function details(mixed $details): array
    {
        $out = [];
        foreach (is_array($details) ? $details : [] as $key => $value) {
            $custom = StageAsks::customKey((string) $key);
            if ($custom !== null) {
                $out['custom'][$custom] = $value;
            } elseif (in_array($key, StageAsks::BASIC, true)) {
                $out[(string) $key] = $value;
            }
        }

        return Validator::make(['fill' => $out], StageFill::rules())->validate()['fill'] ?? [];
    }

    /** Qué falta y con qué parámetro se manda cada cosa. */
    private static function asked(StageNeedsData $e): string
    {
        $own = array_intersect(array_column($e->fields, 'key'), ['value', 'service', 'next_step']);
        $rest = array_diff(array_column($e->fields, 'key'), $own);
        $how = [...array_values($own), ...($rest === [] ? [] : [__('details con :keys', ['keys' => implode(', ', $rest)])])];

        return $e->getMessage().' '.__('Pregúntaselo a la persona y repite el cambio con lo que diga (:how). Si quiere moverlo sin eso, repítelo con anyway=true.', ['how' => implode('; ', $how)]);
    }

    /** @param array<string, mixed> $before */
    private function answer(LeadViewer $who, Lead $lead, array $before, bool $moved = false): Response
    {
        $after = LeadCards::rows($who, [$lead->refresh()])[0];
        $reasons = LostReasons::for($lead->workspace_id);
        $changed = [];
        foreach (self::FIELDS as $field) {
            if ($before[$field] !== $after[$field]) {
                $changed[$field] = ['from' => $before[$field]['name'] ?? $before[$field], 'to' => $after[$field]['name'] ?? $after[$field]];
            }
        }

        return McpLeads::json([
            'changed' => (object) $changed,
            // Lo que falta preguntar: sin el valor, la venta cuenta en cero.
            'ask' => match (true) {
                $moved && $after['status'] === 'won' && $after['value'] === null => __('Quedó ganado sin valor. Falta saber de cuánto fue la venta (value).'),
                $moved && $lead->lost_at !== null && $lead->lost_reason_key === null && $reasons->on => __('Quedó perdido sin un motivo de la lista del negocio. Son: :reasons. Falta saber cuál (lost_reason).', ['reasons' => implode(', ', $reasons->live())]),
                $moved && $after['status'] === 'lost' && $after['lost_reason'] === null => __('Quedó perdido sin motivo. Falta saber por qué (lost_reason).'),
                default => null,
            },
            'lead' => $after,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'lead_id' => $schema->string()->description('El id del lead (ld_…), de list_leads.')->required(),
            'stage' => $schema->string()->description('La etapa nueva, por su nombre («Propuesta») o su clave; won y lost son la de ganado y la de perdido.'),
            'value' => $schema->number()->description('De cuánto es la venta, en la moneda del negocio. Uno ganado no puede valer menos de lo que ya pagó.'),
            'service' => $schema->string()->max(160)->description('Lo que le interesa.'),
            'owner' => $schema->string()->description('Quién lo lleva: me, su nombre, su id (usr_…) o none para dejarlo sin nadie.'),
            'next_step' => $schema->string()->max(255)->description('El próximo paso, en pocas palabras.'),
            'next_step_at' => $schema->string()->description('Cuándo: AAAA-MM-DD (a las 9 a. m. del negocio) o con hora, 2026-12-28T15:00.'),
            'lost_reason' => $schema->string()->max(120)->description('Por qué se perdió, al pasarlo a perdido o después. Si el negocio tiene su lista de motivos, uno de ella tal como se llama.'),
            'details' => $schema->object()->description('Solo lo que pidió la etapa en la respuesta anterior, con las claves que dijo: need (qué necesita), city, timing (para cuándo), budget (presupuesto) o custom.… (un campo del negocio). Nunca lo inventes: es lo que diga la persona.'),
            'anyway' => $schema->boolean()->description('Mueve el lead aunque falte lo que pide la etapa. Solo si la persona lo dijo.'),
            'funnel' => $schema->string()->description('Pasarlo a otro embudo, por su nombre o su id. Solo uno abierto.'),
            'leave_won' => $schema->boolean()->description('Confirma sacar de ganado uno que ya se ganó: su venta deja de contar.'),
            'undo' => $schema->boolean()->description('Deshace el último cambio de etapa, si lo hizo esta misma persona hace menos de 10 minutos.'),
        ];
    }
}

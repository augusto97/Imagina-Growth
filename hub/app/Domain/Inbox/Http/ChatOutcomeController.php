<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Inbox\Outcomes\OutcomeReader;
use App\Domain\Inbox\Outcomes\OutcomeStats;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Cerrar un chat con un resultado (0.88.0, docs/diseno/equipo-en-orden.md §4): qué propone la app, la lista del negocio y «Cómo terminaron
 * los chats». Cerrar sigue siendo el `PATCH inbox/conversations/{id}` de siempre, con `outcome`.
 */
final class ChatOutcomeController
{
    /** Lo más largo que puede ser un periodo elegido, como el resto de Métricas. */
    private const MAX_DAYS = 400;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET inbox/conversations/{id}/outcome: lo que se marca al abrir «¿Cómo terminó?». Sale de los datos: no llama a la IA. */
    public function show(Request $request, string $conversation, InboxAccess $access, OutcomeReader $reader): JsonResponse
    {
        return response()->json($reader->ready($this->current->get(), $access->find($request, $conversation)));
    }

    /** POST inbox/conversations/{id}/outcome/ai: que la IA lea el chat, si los datos no lo dicen. Nadie espera esta respuesta. */
    public function ask(Request $request, string $conversation, InboxAccess $access, OutcomeReader $reader): JsonResponse
    {
        return response()->json($reader->read($this->current->get(), $access->find($request, $conversation)));
    }

    /** GET inbox/outcomes: los ajustes «Al cerrar un chat». */
    public function settings(): JsonResponse
    {
        Gate::authorize('ws.manageInbox');

        return response()->json(CloseOutcomes::data($this->current->get()));
    }

    /** PUT inbox/outcomes {mode, outcomes?}: sin la lista, solo cambia si se pregunta («No preguntar más» desde el chat). */
    public function save(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate([
            'mode' => ['required', Rule::in(CloseOutcomes::MODES)],
            'outcomes' => ['sometimes', 'array', 'max:'.CloseOutcomes::KEEP],
            'outcomes.*' => ['array'],
            'outcomes.*.key' => ['nullable', 'string', 'max:24'],
            'outcomes.*.name' => ['nullable', 'string', 'max:80'],
            'outcomes.*.color' => ['nullable', 'string', 'max:12'],
            'outcomes.*.archived' => ['sometimes', 'boolean'],
        ]);
        $workspace = $this->current->get();
        // Lo validado llega agrupado por campo: sin ordenarlo, uno nuevo (sin clave) pasaba al final.
        $list = $data['outcomes'] ?? null;
        if ($list !== null) {
            ksort($list);
        }
        $value = CloseOutcomes::normalize($workspace, ['mode' => (string) $data['mode']] + ($list !== null ? ['outcomes' => array_values($list)] : []));
        $settings = (array) ($workspace->settings ?? []);
        $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), ['close' => $value]);
        $workspace->forceFill(['settings' => $settings])->save();
        $audit->handle('inbox.outcomes_saved', $workspace, ['on_close' => $value['mode'], 'outcomes' => implode(', ', array_column(CloseOutcomes::active($workspace), 'name'))],
            $workspace->id, null, InboxAccess::userId($request));

        return response()->json(CloseOutcomes::data($workspace));
    }

    /** GET inbox/outcomes/stats?days= o ?from=&to= (los de Métricas): «Cómo terminaron los chats», de lo que quien mira puede abrir. */
    public function stats(Request $request, OutcomeStats $stats): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_DAYS],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
        ]);
        $workspace = $this->current->get();
        [$from, $to] = self::days($workspace, (int) ($data['days'] ?? 30), $data['from'] ?? null, $data['to'] ?? null);

        return response()->json($stats->handle($workspace, InboxAccess::userId($request), InboxAccess::seesAll(), $from, $to));
    }

    /** @return array{0: string, 1: string} el primer y el último día, en la hora del negocio */
    public static function days(Workspace $workspace, int $days, ?string $from, ?string $to): array
    {
        if ($from === null || $to === null) {
            $today = CarbonImmutable::now((string) ($workspace->timezone ?: 'America/Bogota'));

            return [$today->subDays($days)->toDateString(), $today->toDateString()];
        }
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) >= self::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => __('El periodo puede ser de hasta :days días.', ['days' => self::MAX_DAYS])]);
        }

        return [$from, $to];
    }
}

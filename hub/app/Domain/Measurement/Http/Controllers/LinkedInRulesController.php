<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Http\Controllers;

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Measurement\AdSpend\ImportAdSpend;
use App\Domain\Measurement\Conversions\LinkedInConversionRules;
use App\Domain\Measurement\Conversions\TargetRegistry;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Reglas de conversión de LinkedIn del destino (0.66.0): las de la Conversions API de la cuenta publicitaria, para
 * elegir una por evento, y «Crear» la de un evento desde aquí (método Conversions API, asociada a las campañas). Elegir
 * una existente es un PATCH normal del destino (`credentials.conversion_rule_{clave}`). Solo dueño y administración.
 */
final class LinkedInRulesController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET /api/w/{ws}/measurement/destinations/{destination}/linkedin-rules */
    public function index(string $destination, LinkedInConversionRules $rules): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = $this->find($destination);
        [$connection, $account] = $this->context($model);
        try {
            $list = $rules->list($connection, $account);
        } catch (ConnectionError $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 422);
        }

        return response()->json(['data' => $list, 'slots' => self::slots($model)]);
    }

    /** POST /api/w/{ws}/measurement/destinations/{destination}/linkedin-rules {slot} — crea la regla y la elige. */
    public function store(Request $request, string $destination, LinkedInConversionRules $rules, TargetRegistry $targets, ImportAdSpend $spend): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = $this->find($destination);
        $data = $request->validate(['slot' => ['required', Rule::in(array_keys(LinkedInConversionRules::TYPES))]]);
        [$connection, $account] = $this->context($model);
        $slot = (string) $data['slot'];
        try {
            $rule = $rules->create($connection, $account, $slot, 'Imagina Growth · '.self::label($slot));
        } catch (ConnectionError $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 422);
        }
        $model->config = array_replace($model->config ?? [], ['conversion_rule_'.$slot => $rule['id']]);
        $model->save();
        $this->audit->handle('measurement.linkedin_rule_created', $model, ['slot' => $slot, 'rule' => $rule['id']], $this->current->id());

        return response()->json(['rule' => $rule, 'destination' => DestinationController::present($model, $targets, $spend)], 201);
    }

    /**
     * Los eventos de LinkedIn con su tipo, los eventos de Imagina Growth que mandan y la regla elegida.
     *
     * @return list<array{key: string, type: string, label: string, events: list<string>, rule: string|null}>
     */
    public static function slots(AdDestination $destination): array
    {
        $events = [];
        foreach ((array) config('igr-measurement.events') as $event => $map) {
            if (is_string($map['linkedin'] ?? null)) {
                $events[$map['linkedin']][] = (string) $event;
            }
        }
        $out = [];
        foreach (LinkedInConversionRules::TYPES as $key => $type) {
            $rule = (string) preg_replace('/\D/', '', (string) $destination->credential('conversion_rule_'.$key));
            $out[] = ['key' => $key, 'type' => $type, 'label' => self::label($key), 'events' => $events[$key] ?? [], 'rule' => $rule !== '' ? $rule : null];
        }

        return $out;
    }

    private static function label(string $slot): string
    {
        return match ($slot) {
            'purchase' => __('Compra'),
            'lead' => __('Lead'),
            'sign_up' => __('Registro'),
            'add_to_cart' => __('Agregar al carrito'),
            'start_checkout' => __('Inicio de pago'),
            'view_content' => __('Vista de producto'),
            'contact' => __('Contacto'),
            'lead_qualified' => __('Lead calificado'),
            'lead_won' => __('Lead ganado'),
            default => $slot,
        };
    }

    /** @return array{0: OAuthConnection, 1: string} */
    private function context(AdDestination $destination): array
    {
        $connection = $destination->linkedConnection();
        $account = $destination->credential('ad_account_id');
        abort_if($connection === null || ! $connection->isActive() || $account === null, 422, __('Conecta LinkedIn en Conexiones y elige la cuenta publicitaria.'));

        return [$connection, $account];
    }

    private function find(string $publicId): AdDestination
    {
        $model = AdDestination::findByPublicId($publicId);
        abort_if($model === null || $model->platform !== Platform::LinkedIn, 404);

        return $model;
    }
}

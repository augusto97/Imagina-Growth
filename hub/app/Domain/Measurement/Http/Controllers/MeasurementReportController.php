<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Http\Controllers;

use App\Domain\Measurement\Queries\AdChatsReport;
use App\Domain\Measurement\Queries\AdVisitsReport;
use App\Domain\Measurement\Queries\DeliveryLogQuery;
use App\Domain\Measurement\Queries\SignalQualityQuery;
use App\Domain\Measurement\Queries\SpendSummaryQuery;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Throwable;

final class MeasurementReportController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET /api/w/{ws}/measurement/deliveries */
    public function deliveries(Request $request, DeliveryLogQuery $query): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate([
            'destination' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', 'in:delivered,processing,not_counted,retrying,failed,skipped'],
            'platform' => ['nullable', 'in:meta,google,tiktok,linkedin'],
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        try {
            return response()->json($query->handle($this->current->get(), [
                'destination_id' => isset($data['destination']) ? PrefixedId::decode('dst', $data['destination']) ?? '-' : null,
                'status' => $data['status'] ?? null,
                'platform' => $data['platform'] ?? null,
                'days' => (int) ($data['days'] ?? 7),
                'page' => (int) ($data['page'] ?? 1),
            ]));
        } catch (Throwable) {
            return response()->json(['message' => __('La bitácora de entregas no está disponible en este momento.')], 503);
        }
    }

    /** GET /api/w/{ws}/measurement/quality?days=7 */
    public function quality(Request $request, SignalQualityQuery $query): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $days = (int) ($request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:90']])['days'] ?? 7);
        try {
            return response()->json(['days' => $days, 'destinations' => (object) $query->handle($this->current->get(), $days)]);
        } catch (Throwable) {
            return response()->json(['message' => __('La calidad de la señal no está disponible en este momento.')], 503);
        }
    }

    /** GET /api/w/{ws}/measurement/spend?from=&to= */
    public function spend(Request $request, SpendSummaryQuery $query): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        // Por defecto, los mismos 30 días de «Chats y ventas» (`adChats`): hasta hoy en la zona del negocio (0.44.1).
        $tz = (string) ($this->current->get()->timezone ?: 'America/Bogota');
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to']) : CarbonImmutable::now($tz)->startOfDay();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from']) : $to->subDays(29);

        return response()->json($query->handle($this->current->get(), $from, $to));
    }

    /**
     * GET /api/w/{ws}/measurement/ad-chats?from=&to= (0.29.0, R4): del anuncio al chat y a la venta. Las fechas son días
     * en la zona del negocio; por defecto, los últimos 30 días hasta hoy.
     */
    public function adChats(Request $request, AdChatsReport $report): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        [$from, $to] = $this->days($request);

        return response()->json($report->handle($this->current->get(), $from, $to->addDay()));
    }

    /**
     * GET /api/w/{ws}/measurement/ad-visits?from=&to= (0.94.0): del anuncio a la persona que llegó, para un negocio con agenda. Sin agenda
     * responde `enabled: false` y la pantalla sigue siendo la de los chats y las ventas.
     */
    public function adVisits(Request $request, AdVisitsReport $report): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        [$from, $to] = $this->days($request);
        $workspace = $this->current->get();

        return response()->json(AdVisitsReport::applies($workspace) ? ['enabled' => true] + $report->handle($workspace, $from, $to->addDay()) : ['enabled' => false]);
    }

    /**
     * Los días pedidos, en la zona del negocio y como mucho un año.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function days(Request $request): array
    {
        $data = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $tz = (string) ($this->current->get()->timezone ?: 'America/Bogota');
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'], $tz)->startOfDay() : CarbonImmutable::now($tz)->startOfDay();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'], $tz)->startOfDay() : $to->subDays(29);

        return [$from->diffInDays($to) > 366 ? $to->subDays(366) : $from, $to];
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Agency\Http;

use App\Domain\Agency\Earnings\AgencyEarnings;
use App\Domain\Agency\Earnings\ClientPrices;
use App\Domain\Agency\Earnings\EarningsDoor;
use App\Domain\Agency\Http\Concerns\ResolvesAgency;
use App\Domain\Agency\Models\AgencyClientPrice;
use App\Domain\Agency\Support\AgencyHome;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Cuánto gana la agencia (0.94.0): solo para quien es dueño de ella (`EarningsDoor`). Todo responde con la cuenta completa, para que la pantalla quede
 * al día sin volver a preguntar.
 */
final class AgencyEarningsController
{
    use ResolvesAgency;

    public function __construct(private readonly AgencyEarnings $earnings, private readonly ClientPrices $prices) {}

    /** GET agency/earnings */
    public function index(Request $request): JsonResponse
    {
        return $this->present($this->agencyUser($request));
    }

    /**
     * PUT agency/clients/{client}/price {amount, currency, every, day, month?, this_month?} — «Lo que le cobras». Vale desde hoy; con `this_month`,
     * también el cobro de este mes que ya pasó.
     */
    public function price(Request $request, string $client): JsonResponse
    {
        [$user, $workspace] = $this->mine($request, $client);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999999'],
            'currency' => ['required', Rule::in(self::CURRENCIES)],
            'every' => ['required', Rule::in(array_keys(AgencyClientPrice::EVERY))],
            'day' => ['required', 'integer', 'between:1,31'],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'this_month' => ['sometimes', 'boolean'],
        ], ['amount.required' => __('Escribe cuánto le cobras.')]);
        if ($workspace->closed_at !== null) {
            throw ValidationException::withMessages(['amount' => __('Ese cliente ya cerró su negocio.')]);
        }
        $this->prices->set((string) $workspace->account_id, $workspace, ['amount' => Decimal::of((string) $data['amount']), 'currency' => (string) $data['currency'], 'every' => (string) $data['every'],
            'day' => (int) $data['day'], 'month' => isset($data['month']) ? (int) $data['month'] : null], $request->boolean('this_month'), $user);

        return $this->present($user);
    }

    /** DELETE agency/clients/{client}/price — deja de cobrarle desde hoy. */
    public function pause(Request $request, string $client): JsonResponse
    {
        [$user, $workspace] = $this->mine($request, $client);
        $this->prices->pause((string) $workspace->account_id, $workspace, $user);

        return $this->present($user);
    }

    /** POST agency/earnings/charged {clients: [{id, on}], charged} — «Ya le cobré», de uno o de varios, y deshacerlo. */
    public function charged(Request $request): JsonResponse
    {
        $user = $this->agencyUser($request);
        $data = $request->validate([
            'clients' => ['required', 'array', 'min:1', 'max:200'],
            'clients.*.id' => ['required', 'string', 'max:40'],
            'clients.*.on' => ['required', 'date_format:Y-m-d'],
            'charged' => ['required', 'boolean'],
        ]);
        foreach ($data['clients'] as $item) {
            [, $workspace] = $this->mine($request, (string) $item['id']);
            $this->prices->charged((string) $workspace->account_id, $workspace, (string) $item['on'], (bool) $data['charged']);
        }

        return $this->present($user);
    }

    /** Las monedas en que una agencia puede cobrar: las mismas en que puede estar un negocio (`AgencyController::createClient`). */
    private const CURRENCIES = ['COP', 'MXN', 'USD', 'PEN', 'CLP', 'ARS', 'EUR', 'VES'];

    private function present(User $user): JsonResponse
    {
        $ids = EarningsDoor::accountIds($user);
        if ($ids === []) {
            abort(403, __('Lo que gana la agencia solo lo ve quien es su dueño.'));
        }

        return response()->json(['accounts' => array_values(Account::query()->whereIn('id', $ids)->orderBy('name')->get()->map(fn (Account $a): array => $this->earnings->forAccount($a))->all())]);
    }

    /**
     * El cliente, si quien pide es dueño de su agencia.
     *
     * @return array{User, Workspace}
     */
    private function mine(Request $request, string $client): array
    {
        $user = $this->agencyUser($request);
        $workspace = $this->clientWorkspace($user, $client);
        if (! EarningsDoor::opens($user, (string) $workspace->account_id)) {
            abort(403, __('Lo que gana la agencia solo lo ve quien es su dueño.'));
        }
        if (AgencyHome::own((string) $workspace->account_id)?->id === $workspace->id) {
            throw ValidationException::withMessages(['amount' => __('Es el negocio de tu agencia: el precio va en tus clientes.')]);
        }

        return [$user, $workspace];
    }
}

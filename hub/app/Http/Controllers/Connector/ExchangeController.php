<?php

declare(strict_types=1);

namespace App\Http\Controllers\Connector;

use App\Domain\Sites\Actions\ExchangeConnectCode;
use App\Domain\Sites\Exceptions\ConnectException;
use App\Support\Net\SafeUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /api/connect/exchange (api-connector.md §3.3). */
final class ExchangeController
{
    public function __invoke(Request $request, ExchangeConnectCode $exchange): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'nonce' => ['nullable', 'string', 'max:64'],
            'site_url' => ['required', 'url', 'max:2048'],
            'rest_url' => ['nullable', 'url', 'max:2048'],
            'platform' => ['nullable', 'in:woocommerce,wordpress'],
            'name' => ['nullable', 'string', 'max:255'],
            'plugin_version' => ['nullable', 'string', 'max:20'],
            'wp_version' => ['nullable', 'string', 'max:20'],
            'wc_version' => ['nullable', 'string', 'max:20'],
            'php_version' => ['nullable', 'string', 'max:20'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'currency' => ['nullable', 'string', 'size:3'],
            'locale' => ['nullable', 'string', 'max:10'],
            'capabilities' => ['nullable', 'array'],
        ]);

        // El hub le enviará comandos a `rest_url`: solo direcciones públicas (S5). En local y pruebas se permite todo.
        foreach (['site_url', 'rest_url'] as $field) {
            if (isset($data[$field]) && ($problem = SafeUrl::problem((string) $data[$field], httpsOnly: false)) !== null) {
                return response()->json(['error' => 'url_not_public', 'message' => $problem, 'field' => $field], 422);
            }
        }
        // Y por HTTPS (0.42.0): los comandos llevan datos de clientes y el secreto cuando rota. El dominio lo revisa el canje.
        if (isset($data['rest_url']) && ($problem = SafeUrl::problem((string) $data['rest_url'])) !== null) {
            return response()->json(['error' => 'rest_url_invalid', 'message' => $problem, 'field' => 'rest_url'], 422);
        }

        // Versiones viejas del plugin podían mandar un desfase («-05:00») en lugar de un ID IANA.
        if (isset($data['timezone']) && ! in_array($data['timezone'], timezone_identifiers_list(), true)) {
            $data['timezone'] = null;
        }

        try {
            return response()->json($exchange->handle($data));
        } catch (ConnectException $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], 422);
        }
    }
}

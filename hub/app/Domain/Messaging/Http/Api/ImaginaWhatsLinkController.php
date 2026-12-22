<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsClient;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsError;
use App\Domain\Messaging\Jobs\CheckImaginaWhatsNumber;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Volver a vincular el celular de un número de Imagina Whats sin salir de aquí (0.77.0, modulos.md M07): se pide el código QR o el
 * de ocho letras (permiso `wa.accounts.manage`) y la ventana pregunta cada tres segundos hasta que queda conectado. Sin ese
 * permiso se dice qué hacer en Imagina Whats. El QR y el código nunca se guardan ni van a los registros.
 */
final class ImaginaWhatsLinkController
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** POST /api/w/{ws}/channels/{id}/relink {method: qr|code} */
    public function start(Request $request, string $channel): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate(['method' => ['required', Rule::in(['qr', 'code'])]]);
        [$account, $client, $number] = $this->account($channel);
        if ($data['method'] === 'code' && $account->identity === null) {
            throw ValidationException::withMessages(['method' => __('No sabemos el teléfono de este número. Usa el código QR.')]);
        }
        try {
            $client->repair($number, $data['method'] === 'code' ? $account->identity : null);
        } catch (ImaginaWhatsError $e) {
            if ($e->errorCode === 'missing_ability') {
                return response()->json(['data' => ['state' => 'no_permission', 'url' => (string) config('igr-messaging.imagina_whats.url')]]);
            }
            throw ValidationException::withMessages(['method' => $e->human()]);
        }
        $this->audit->handle('channel.relink_started', $account, ['method' => $data['method']], $account->workspace_id);

        return response()->json(['data' => ['state' => 'waiting']]);
    }

    /** GET /api/w/{ws}/channels/{id}/relink — cómo va: el QR o el código, o si ya quedó conectado. */
    public function show(string $channel): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        [$account, $client, $number] = $this->account($channel);
        try {
            $info = $client->waAccount($number);
        } catch (ImaginaWhatsError $e) {
            if ($e->retryable()) {
                return response()->json(['data' => ['state' => 'waiting']]); // un tropiezo: la ventana vuelve a preguntar
            }
            throw ValidationException::withMessages(['method' => $e->human()]);
        }
        if (($info['status'] ?? null) === 'connected') {
            if (CheckImaginaWhatsNumber::note($account, CheckImaginaWhatsNumber::fault($account, $info))) {
                // Enciende el aviso de entrantes si estaba apagado y trae lo que escribieron mientras tanto.
                CheckImaginaWhatsNumber::dispatch($account->workspace_id, $account->id);
            }

            return response()->json(['data' => ['state' => 'connected']]);
        }
        $meta = is_array($info['meta'] ?? null) ? $info['meta'] : [];
        $text = fn (string $key, int $max): ?string => is_string($meta[$key] ?? null) && $meta[$key] !== '' ? mb_substr($meta[$key], 0, $max) : null;

        return response()->json(['data' => [
            'state' => 'waiting',
            'qr' => self::image($meta['last_qr_image_base64'] ?? null),
            'code' => $text('pairing_code', 20),
            'code_expires_at' => $text('pairing_code_expires_at', 40),
            'failed' => $text('pairing_error', 200) !== null,
        ]]);
    }

    /** La imagen del QR para mostrarla, solo si de verdad es una imagen en base64. */
    private static function image(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 200_000 || preg_match('#^(?:data:image/(png|jpeg|svg\+xml|webp);base64,)?([A-Za-z0-9+/=\s]+)$#', $value, $m) !== 1) {
            return null;
        }

        return 'data:image/'.($m[1] !== '' ? $m[1] : 'png').';base64,'.(string) preg_replace('/\s+/', '', $m[2]);
    }

    /** @return array{0: ChannelAccount, 1: ImaginaWhatsClient, 2: int} */
    private function account(string $publicId): array
    {
        $account = ChannelAccount::findByPublicId($publicId);
        abort_if($account === null || $account->provider !== ChannelAccount::IMAGINA_WHATS || $account->status === 'disconnected', 404);
        $client = ImaginaWhatsClient::for($account);
        $number = $account->credential('wa_account_id');
        if ($client === null || $number === null || ! ctype_digit($number)) {
            throw ValidationException::withMessages(['method' => __('Faltan los datos de Imagina Whats en la cuenta.')]);
        }

        return [$account, $client, (int) $number];
    }
}

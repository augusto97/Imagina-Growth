<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * La cuenta de Twilio de cada cliente (0.80.0, modulos.md M07): se prueba al conectar y se lee su saldo, sin enviar nada.
 *
 * - La cuenta, `GET /2010-04-01/Accounts/{Sid}.json`: `status` es `active`, `suspended` o `closed`, y solo una activa envía
 *   (https://www.twilio.com/docs/iam/api/account).
 * - El saldo, `GET /2010-04-01/Accounts/{Sid}/Balance.json` → `{balance: "12.50", currency}`: Twilio suspende la cuenta al
 *   llegar a cero (https://www.twilio.com/docs/api/errors/20005). Es opcional: sin él la cuenta se conecta igual.
 * - Las credenciales de prueba no abren la cuenta, Twilio responde «Forbidden» (https://www.twilio.com/docs/api/errors/20008).
 */
final class TwilioApi
{
    /**
     * @return array{amount: float|null, currency: string|null}
     *
     * @throws SmsSetupFailed
     */
    public static function check(string $sid, string $token): array
    {
        try {
            $account = self::get($sid, $token, '.json');
        } catch (ConnectionException) {
            throw new SmsSetupFailed('auth_token', __('No pudimos conectar con Twilio. Vuelve a intentarlo en unos minutos.'));
        }
        $status = $account->status();
        if ($status === 401 || $status === 404) {
            throw new SmsSetupFailed('auth_token', __('Twilio no reconoce ese Account SID con ese Auth Token. Cópialos juntos del inicio de tu cuenta de Twilio.'));
        }
        if ($status === 403) {
            throw new SmsSetupFailed('auth_token', __('Twilio no da acceso con esas credenciales. Usa las de tu cuenta, no las de prueba («Test credentials»).'));
        }
        if (! $account->successful()) {
            throw new SmsSetupFailed('auth_token', __('Twilio no respondió bien (:status). Vuelve a intentarlo en unos minutos.', ['status' => $status]));
        }
        if (in_array($account->json('status'), ['suspended', 'closed'], true)) {
            throw new SmsSetupFailed('account_sid', $account->json('status') === 'closed'
                ? __('Esa cuenta de Twilio está cerrada: usa otra.')
                : __('Tu cuenta de Twilio está suspendida. Casi siempre es por falta de saldo: recárgala en Twilio y vuelve a intentarlo en unos minutos.'));
        }

        return self::balance($sid, $token);
    }

    /**
     * El saldo de la cuenta; sin respuesta, null (no es un error).
     *
     * @return array{amount: float|null, currency: string|null}
     */
    public static function balance(string $sid, string $token): array
    {
        try {
            $response = self::get($sid, $token, '/Balance.json');
        } catch (ConnectionException) {
            return ['amount' => null, 'currency' => null];
        }
        $amount = $response->successful() ? $response->json('balance') : null;
        $currency = $response->successful() ? $response->json('currency') : null;

        return ['amount' => is_numeric($amount) ? (float) $amount : null, 'currency' => is_string($currency) && $currency !== '' ? mb_substr(strtoupper($currency), 0, 10) : null];
    }

    private static function get(string $sid, string $token, string $path): Response
    {
        return Http::withBasicAuth($sid, $token)->timeout(15)->acceptJson()->withoutRedirecting()
            ->get(rtrim((string) config('igr-messaging.twilio.api_url'), '/').'/2010-04-01/Accounts/'.rawurlencode($sid).$path);
    }
}

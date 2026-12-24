<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Login;

use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Mcp\Deadline;
use App\Support\Net\ResponseTooLarge;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Illuminate\Http\Client\Response;
use SensitiveParameter;
use Throwable;

/**
 * Lo que se le pide al lugar donde se entra con la cuenta (0.90.0): sus datos, nuestro registro y el canje. Las direcciones las dice la app, así que
 * van por `SafeHttp` como todo lo ajeno. Nunca sale una excepción con la dirección o el cuerpo: llevan códigos y claves.
 */
final class LoginHttp
{
    private const MAX_BYTES = 256 * 1024;

    /** @return array<string, mixed>|null null: ahí no hay nada que se entienda */
    public static function get(string $url, Deadline $deadline): ?array
    {
        try {
            $response = SafeHttp::for($url, maxBytes: self::MAX_BYTES)->withHeaders(['User-Agent' => 'ImaginaGrowth-Agent'])->acceptJson()
                ->connectTimeout(5)->timeout($deadline->left())->get($url);
        } catch (AppError $e) {
            throw $e;
        } catch (Throwable) {
            return null;
        }
        $json = $response->successful() ? $response->json() : null;

        return is_array($json) && ! array_is_list($json) ? $json : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{0: string, 1: string}|null  $basic
     * @return array{status: int, json: array<string, mixed>}
     */
    public static function post(string $url, #[SensitiveParameter] array $data, Deadline $deadline, bool $json = false, #[SensitiveParameter] ?array $basic = null): array
    {
        try {
            $request = SafeHttp::for($url, maxBytes: self::MAX_BYTES)->withHeaders(['User-Agent' => 'ImaginaGrowth-Agent'])->acceptJson()->connectTimeout(5)->timeout($deadline->left());
            if ($basic !== null) {
                $request = $request->withBasicAuth(rawurlencode($basic[0]), rawurlencode($basic[1]));
            }
            /** @var Response $response */
            $response = $json ? $request->asJson()->post($url, $data) : $request->asForm()->post($url, $data);
        } catch (AppError $e) {
            throw $e;
        } catch (UnsafeUrl) {
            throw new AppError('unsafe_url');
        } catch (Throwable $e) {
            throw new AppError(ResponseTooLarge::in($e) ? 'too_large' : (str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'connection'));
        }
        $body = $response->json();

        return ['status' => $response->status(), 'json' => is_array($body) ? $body : []];
    }
}

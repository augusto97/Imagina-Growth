<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Login;

use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Mcp\Deadline;
use App\Support\Net\SafeUrl;
use Laravel\Mcp\Client\OAuth\WwwAuthenticateChallenge;
use SensitiveParameter;

/**
 * Averigua dónde se entra con la cuenta de una app (0.90.0, docs/diseno/conexiones-abiertas.md §4.2): el documento de la app dice en qué servidor
 * (RFC 9728) y el de ese servidor, a dónde ir (RFC 8414 u OpenID). Los dos tienen que hablar de quien preguntamos: si dicen ser de otro, no se
 * usan. Una app sin nada de esto pide una clave.
 */
final class LoginDiscovery
{
    /** @throws AppError solo si se acabó el tiempo */
    public static function find(#[SensitiveParameter] string $url, ?WwwAuthenticateChallenge $challenge, Deadline $deadline): ?LoginServer
    {
        $origin = self::origin($url);
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
        if ($origin === null) {
            return null;
        }
        $about = null;
        foreach (array_unique(array_filter([$challenge?->resourceMetadataUrl, $origin.'/.well-known/oauth-protected-resource'.$path, $origin.'/.well-known/oauth-protected-resource'])) as $where) {
            $found = LoginHttp::get($where, $deadline);
            if ($found !== null && self::isAbout($found['resource'] ?? null, $url)) {
                $about = $found;
                break;
            }
        }
        $issuer = array_values(array_filter((array) ($about['authorization_servers'] ?? []), 'is_string'))[0] ?? $origin;
        $server = self::server($issuer, $deadline);
        if ($server === null) {
            return null;
        }
        $scopes = array_filter((array) ($about['scopes_supported'] ?? []), 'is_string');

        return new LoginServer(
            issuer: $issuer,
            authorizationEndpoint: (string) $server['authorization_endpoint'], tokenEndpoint: (string) $server['token_endpoint'],
            registrationEndpoint: self::link($server['registration_endpoint'] ?? null), revocationEndpoint: self::link($server['revocation_endpoint'] ?? null),
            authMethods: array_values(array_filter((array) ($server['token_endpoint_auth_methods_supported'] ?? []), 'is_string')),
            readsOurDocument: ($server['client_id_metadata_document_supported'] ?? false) === true,
            saysWho: ($server['authorization_response_iss_parameter_supported'] ?? false) === true,
            resource: is_string($about['resource'] ?? null) ? $about['resource'] : $origin.$path,
            // Solo lo que la app dice que hace falta: sin decirlo, la suya propia.
            scope: $challenge->scope ?? ($scopes !== [] ? implode(' ', $scopes) : null),
        );
    }

    /** @return array<string, mixed>|null */
    private static function server(string $issuer, Deadline $deadline): ?array
    {
        $origin = self::origin($issuer);
        if ($origin === null) {
            return null;
        }
        $path = rtrim((string) parse_url($issuer, PHP_URL_PATH), '/');
        foreach (array_unique([$origin.'/.well-known/oauth-authorization-server'.$path, $origin.'/.well-known/openid-configuration'.$path, $origin.$path.'/.well-known/openid-configuration']) as $where) {
            $found = LoginHttp::get($where, $deadline);
            if ($found !== null && is_string($found['issuer'] ?? null) && rtrim($found['issuer'], '/') === rtrim($issuer, '/')
                && self::link($found['authorization_endpoint'] ?? null) !== null && self::link($found['token_endpoint'] ?? null) !== null) {
                return $found;
            }
        }

        return null;
    }

    /** El documento tiene que hablar de esta app: del mismo sitio y de esta dirección o una de más arriba. */
    private static function isAbout(mixed $resource, #[SensitiveParameter] string $url): bool
    {
        if (! is_string($resource) || self::origin($resource) !== self::origin($url)) {
            return false;
        }
        $theirs = rtrim((string) parse_url($resource, PHP_URL_PATH), '/');
        $ours = rtrim((string) parse_url($url, PHP_URL_PATH), '/');

        return $theirs === $ours || str_starts_with($ours.'/', $theirs.'/');
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host'], $parts['scheme']) || isset($parts['user']) || ! self::secure($parts['scheme'])) {
            return null;
        }

        return strtolower($parts['scheme']).'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /** Una dirección https a la que se puede mandar a una persona o una clave. */
    private static function link(mixed $url): ?string
    {
        return is_string($url) && strlen($url) <= 2000 && self::origin($url) !== null ? $url : null;
    }

    private static function secure(string $scheme): bool
    {
        return strtolower($scheme) === 'https' || (strtolower($scheme) === 'http' && SafeUrl::allowsPrivate());
    }
}

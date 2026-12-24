<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Login;

/** Dónde se entra con la cuenta de una app y qué acepta (0.90.0, `LoginDiscovery`). */
final class LoginServer
{
    /** @param  list<string>  $authMethods  cómo recibe nuestra identificación en el canje; vacía: no lo dice */
    public function __construct(
        public readonly string $issuer,
        public readonly string $authorizationEndpoint,
        public readonly string $tokenEndpoint,
        public readonly ?string $registrationEndpoint,
        public readonly ?string $revocationEndpoint,
        public readonly array $authMethods,
        public readonly bool $readsOurDocument,
        public readonly bool $saysWho,
        public readonly string $resource,
        public readonly ?string $scope,
    ) {}
}

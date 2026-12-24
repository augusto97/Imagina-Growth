<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

/**
 * Las apps que un negocio pega más seguido (0.90.0, docs/diseno/conexiones-abiertas.md §4): para llamarlas por su nombre y decir bien de dónde se
 * saca el enlace en cada una. Cualquier otra sirve igual.
 */
final class AppServices
{
    /** El servicio por el dominio del enlace. */
    private const HOSTS = ['zapier.com' => 'zapier', 'make.com' => 'make', 'notion.com' => 'notion', 'notion.so' => 'notion', 'n8n.cloud' => 'n8n'];

    private const NAMES = ['zapier' => 'Zapier', 'make' => 'Make', 'n8n' => 'n8n', 'notion' => 'Notion'];

    /** El enlace de las que tienen uno solo para todos: lo que cambia es la clave o la cuenta con la que se entra. */
    private const LINKS = ['zapier' => 'https://mcp.zapier.com/api/v1/connect', 'make' => 'https://mcp.make.com/v2', 'notion' => 'https://mcp.notion.com/mcp'];

    public const ALL = ['zapier', 'make', 'n8n', 'notion', 'other'];

    /** `$chosen`: la que eligió la persona. Solo cuenta para n8n, que muchos tienen en su propio dominio. */
    public static function of(string $host, ?string $chosen = null): string
    {
        foreach (self::HOSTS as $domain => $service) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return $service;
            }
        }

        return $chosen === 'n8n' ? 'n8n' : 'other';
    }

    public static function link(string $service): ?string
    {
        return self::LINKS[$service] ?? null;
    }

    public static function name(string $service): ?string
    {
        return self::NAMES[$service] ?? null;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

/**
 * Consultas DNS en vivo del asistente de dominio (DKIM, SPF, DMARC) y, desde la 0.96.0, del correo que entra (MX). Las
 * pruebas la reemplazan en el contenedor.
 */
class DnsResolver
{
    /** @return list<string> destinos CNAME del nombre */
    public function cname(string $name): array
    {
        $records = @dns_get_record($name, DNS_CNAME);

        return is_array($records) ? array_values(array_map(fn ($r) => strtolower(rtrim((string) ($r['target'] ?? ''), '.')), $records)) : [];
    }

    /** @return list<string> registros TXT del nombre */
    public function txt(string $name): array
    {
        $records = @dns_get_record($name, DNS_TXT);

        return is_array($records) ? array_values(array_map(fn ($r) => (string) ($r['txt'] ?? implode('', (array) ($r['entries'] ?? []))), $records)) : [];
    }

    /**
     * Quién recibe el correo del dominio (0.96.0), del que manda al último.
     *
     * @return list<string>|null null si no se pudo mirar ahora; vacío si no recibe
     */
    public function mx(string $name): ?array
    {
        $records = @dns_get_record($name, DNS_MX);
        if (! is_array($records)) {
            return null;
        }
        usort($records, fn (array $a, array $b): int => (int) ($a['pri'] ?? 0) <=> (int) ($b['pri'] ?? 0));

        // «MX 0 .» dice que el dominio no recibe (RFC 7505).
        return array_values(array_filter(array_map(fn (array $r): string => strtolower(rtrim((string) ($r['target'] ?? ''), '.')), $records), fn (string $h): bool => $h !== ''));
    }
}

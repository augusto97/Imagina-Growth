<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Intelligence\Ai\Support\LinkGuard;

/**
 * A dónde salta directo un enlace rastreado `/c/…` (0.67.0, seguridad E12). El dominio de los enlaces es de todos los
 * clientes: si redirige sin más a cualquier dirección, un mensaje con phishing lo deja en las listas negras de los
 * navegadores y del correo, y los enlaces de todos dejan de abrir.
 *
 * Salta directo solo a un destino registrado: los dominios del negocio (`LinkGuard::ownHosts`: sus sitios conectados con
 * sus otros dominios, sus dominios propios verificados y los de la plataforma) y los servicios conocidos de
 * `igr-messaging.links_trusted_hosts` (WhatsApp, redes, pasarelas de pago…), con sus subdominios. A cualquier otro, el
 * clic cuenta igual pero antes se muestra a qué sitio lleva y se sigue con un toque (`messaging.link-leave`). Se revisa
 * al hacer clic, así vale también para los enlaces de mensajes viejos.
 */
final class LinkDestinations
{
    public static function registered(string $workspaceId, string $url): bool
    {
        $host = LinkGuard::host($url);
        if ($host === '') {
            return false;
        }
        $trusted = array_map(fn (mixed $h) => LinkGuard::host((string) $h), (array) config('igr-messaging.links_trusted_hosts', []));
        foreach ([...LinkGuard::ownHosts($workspaceId), ...$trusted] as $domain) {
            if ($domain !== '' && ($host === $domain || str_ends_with($host, '.'.$domain))) {
                return true;
            }
        }

        return false;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Flows\Library;

use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;

/**
 * Lo que una automatización de «Cuando algo no pasa» necesita para servir (0.93.0), y si el negocio ya lo tiene: un medio de pago para recordar
 * enlaces, un servicio en la agenda para pedir que confirmen. Se dice en la biblioteca, con su enlace, antes de crearla; sin eso se puede dejar
 * lista, pero nadie entra. Las demás no llevan nada aquí: lo suyo lo dicen su tarjeta y el aviso de los canales.
 */
final class LibraryNeeds
{
    public function __construct(private readonly WatchedMoments $moments) {}

    /**
     * @param  array<string, mixed>  $definition  la de `FlowLibrary`
     * @return list<array{text: string, ready: bool, action: string, path: string}>
     */
    public function for(Workspace $workspace, array $definition): array
    {
        $key = (string) ($definition['trigger']['moment'] ?? '');
        $moment = $this->moments->get($key);
        if ($moment === null) {
            return [];
        }
        $ready = fn (): bool => $moment->available($workspace);

        return match ($key) {
            'payment_link_unpaid' => [self::need(__('Un medio de pago conectado, para cobrar con enlaces.'), $ready(), __('Conectarlo'), 'conexiones?tarjeta=cobros')],
            'appointment_unconfirmed' => [self::need(__('Tu agenda, con al menos un servicio.'), $ready(), __('Crear un servicio'), 'agenda?pestana=servicios')],
            'order_not_shipped' => [self::need(__('Tu tienda conectada, con pedidos que se envían.'), $ready(), __('Conectar la tienda'), 'conexiones?tarjeta=web')],
            'subscription_renews' => [self::need(__('Tu tienda con WooCommerce Subscriptions y al menos una suscripción activa.'), $ready(), __('Revisar mi tienda'), 'conexiones?tarjeta=web')], // puede estar conectada y no vender suscripciones
            'chat_unanswered' => [
                self::need(__('Un canal conectado para chatear con tus clientes.'), $ready(), __('Conectar WhatsApp'), 'conexiones?tarjeta=whatsapp'),
                self::need(__('Al menos dos personas que atiendan chats, para pasarlo de una a otra.'), count(AssignConversation::agents($workspace->id)) > 1, __('Invitar a alguien'), 'equipo'),
                self::need(__('Tu horario de atención, para contar solo esas horas.'), BusinessHours::of($workspace) !== null, __('Ponerlo'), 'ajustes#horario'),
            ],
            default => [],
        };
    }

    /** @return array{text: string, ready: bool, action: string, path: string} */
    private static function need(string $text, bool $ready, string $action, string $path): array
    {
        return ['text' => $text, 'ready' => $ready, 'action' => $action, 'path' => $path];
    }
}

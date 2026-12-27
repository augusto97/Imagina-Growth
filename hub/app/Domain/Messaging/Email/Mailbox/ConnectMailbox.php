<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Conectar una dirección del negocio (0.96.0, docs/diseno/correo-que-entra.md §2): «ventas@tienda.co» y a dónde se reenvía. La que ya se tuvo
 * recupera la suya, con sus chats: así el reenvío que quedó puesto vuelve a funcionar sin tocar nada.
 */
final class ConnectMailbox
{
    public const MAX = 10;

    /**
     * @param  string|null  $provider  lo que eligió la persona; sin eso, lo que diga su dominio
     * @return array{0: InboundMailbox, 1: bool} el buzón y si ya se había tenido
     *
     * @throws ValidationException
     */
    public function handle(Workspace $workspace, string $public, string $name, ?string $provider = null): array
    {
        $public = BlindIndex::normalizeEmail($public);
        $provider ??= MailHost::of($public)->provider;

        // Dos clics no conectan la misma dos veces.
        return Cache::lock(RedisKey::for($workspace->id, 'mailbox:connect'), 20)->block(10, function () use ($workspace, $public, $name, $provider): array {
            $problem = Mailboxes::ready() ? self::problem($public) : __('La plataforma todavía no puede recibir correos. Quien la administra lo deja listo en Plataforma → Ajustes → Correo que entra.');
            if ($problem === null && ChannelAccount::query()->where('provider', ChannelAccount::MAILBOX)->where('status', '!=', 'disconnected')->count() >= self::MAX) {
                $problem = __('Puedes conectar hasta :max direcciones. Quita una que ya no uses para agregar otra.', ['max' => self::MAX]);
            }
            if ($problem !== null) {
                throw ValidationException::withMessages(['public_address' => $problem]);
            }
            $before = InboundMailbox::query()->where('public_address', $public)->orderByDesc('created_at')->orderByDesc('id')->first();
            if ($before === null) {
                return [Mailboxes::create($workspace, $name, $public, $provider), false];
            }
            $before->forceFill(['provider' => $provider ?? $before->provider])->save();
            Mailboxes::account($before)?->forceFill(['status' => 'active', 'display_name' => $name, 'identity' => $public])->save();
            Mailboxes::startOver($before);

            return [$before, true];
        });
    }

    /** Por qué esa dirección no se puede conectar, o null. `$except`: el buzón que se está cambiando. */
    public static function problem(string $public, ?InboundMailbox $except = null): ?string
    {
        if (str_ends_with($public, '@'.Mailboxes::domain())) {
            return __('Esa es la dirección a la que reenvías. Escribe la de tu negocio, la que conocen tus clientes.');
        }
        foreach (InboundMailbox::query()->where('public_address', $public)->get() as $box) {
            $account = $box->id !== $except?->id ? Mailboxes::account($box) : null;
            if ($account !== null && $account->status !== 'disconnected') {
                return __('Ya recibes lo de :email en «:name».', ['email' => $public, 'name' => $account->display_name]);
            }
        }

        return null;
    }
}

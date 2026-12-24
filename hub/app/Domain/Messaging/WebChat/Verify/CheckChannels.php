<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Billing\Support\PlatformSending;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Workspaces\Models\Workspace;

/** Por dónde puede mandar el código este negocio, ahora. */
final class CheckChannels
{
    /** @return list<string> email | whatsapp, en el orden en que se ofrecen */
    public static function via(Workspace $workspace): array
    {
        return array_values(array_filter([
            self::email($workspace) ? WebChatCheck::EMAIL : null,
            CheckTemplate::ready($workspace) !== null ? WebChatCheck::WHATSAPP : null,
        ]));
    }

    /** Por el correo del negocio o, si no tiene, por el de la plataforma con su nombre (`PlatformMail`). */
    public static function email(Workspace $workspace): bool
    {
        $account = ChannelAccount::defaultFor(Channel::Email);
        if ($account === null) {
            return PlatformMail::covers($workspace, Channel::Email, MessageKind::Authentication);
        }

        return $account->provider !== 'ses' || PlatformSending::emailAllowed($workspace);
    }
}

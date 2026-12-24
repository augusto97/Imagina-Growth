<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;

/** El enlace de un chat en el panel, para dejarlo en una hoja o en otra app (0.90.0). Lo abre quien tenga usuario en el negocio. */
final class ChatLink
{
    /** Sin chat (una prueba), la bandeja. */
    public static function to(Workspace $workspace, ?Conversation $conversation): string
    {
        return rtrim((string) (app(Branding::class)->for($workspace)->panelUrl ?: config('app.url')), '/').'/w/'.$workspace->publicId().'/bandeja'.($conversation === null ? '' : '/'.$conversation->publicId());
    }
}

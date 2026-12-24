<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\Intelligence\Ai\Support\UntrustedText;

/** Cómo se llama una app conectada (0.90.0): como la conocen todos; si no es de las conocidas, como se llama ella misma, o su dominio. */
final class AppName
{
    public static function for(string $workspaceId, string $service, ?string $saysItself, string $host): string
    {
        $own = $saysItself !== null ? UntrustedText::line($saysItself, AgentApp::NAME_MAX) : '';

        return self::free($workspaceId, AppServices::name($service) ?? ($own !== '' ? $own : $host));
    }

    /** «Notion», «Notion 2»…: dos con el mismo nombre no se distinguen en un aviso. */
    public static function free(string $workspaceId, string $name, ?string $exceptId = null): string
    {
        $name = mb_substr(trim($name), 0, AgentApp::NAME_MAX);
        for ($n = 1, $free = $name; self::taken($workspaceId, $free, $exceptId); $free = mb_substr($name, 0, AgentApp::NAME_MAX - 4).' '.(++$n)) {
        }

        return $free;
    }

    private static function taken(string $workspaceId, string $name, ?string $exceptId): bool
    {
        return AgentApp::query()->where('workspace_id', $workspaceId)->where('name', $name)->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
    }
}

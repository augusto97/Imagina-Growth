<?php

declare(strict_types=1);

namespace App\Http\Controllers\Spa\Concerns;

use App\Domain\Agency\Support\AgencyAccess;
use App\Domain\Billing\Support\AccountBilling;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Platform\Legal\Support\LegalPages;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Queries\WorkspaceFeatures;
use App\Domain\Workspaces\Support\BrandKit;
use App\Domain\Workspaces\Support\NavTools;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Illuminate\Support\Arr;

/** Formas JSON compartidas por los controladores de la SPA (IDs con prefijo). */
final class Presenters
{
    /**
     * @param  array{modules: list<string>, capabilities: array{store: bool|null, services: bool|null}, connections: array{site: string, channels: list<string>}, upgrade_plans: array<string, string>, business_type: string|null, in_use: list<string>}|null  $features  ya calculados en lote (WorkspaceFeatures::forMany)
     * @param  array{status: string, reason: string|null, grace_ends_at: string|null, trial_ends_at: string|null, stands_in: bool}|null  $billing  ya leído en lote (billingFor)
     * @param  list<string>|null  $pins  lo que la persona fijó en el menú, ya leído en lote (NavTools::pins)
     * @param  array{enabled: bool}|false|null  $calls  las llamadas de WhatsApp ya leídas en lote (CallingAccount::forWorkspaces); false = leerlas aquí
     * @return array<string, mixed>
     */
    public static function workspace(Workspace $ws, ?WorkspaceRole $role = null, ?array $features = null, ?array $billing = null, ?array $pins = null, array|false|null $calls = false): array
    {
        $features ??= app(WorkspaceFeatures::class)->for($ws);
        $user = self::user();
        $billing ??= self::billingFor([$ws])[(string) $ws->id];
        $pins ??= $user !== null ? (NavTools::pins((string) $user->getKey(), [$ws->id])[$ws->id] ?? []) : [];

        return [
            'id' => $ws->publicId(),
            'name' => $ws->name,
            'slug' => $ws->slug,
            'account_id' => 'acc_'.$ws->account_id,
            'country' => $ws->country,
            'timezone' => $ws->timezone,
            'currency' => $ws->currency,
            'locale' => $ws->locale,
            'industry' => $ws->getAttribute('industry'),
            'vertical' => $ws->getAttribute('vertical'),
            'legal_name' => $ws->getAttribute('legal_name'),
            'privacy_policy_url' => $ws->getAttribute('privacy_policy_url'),
            'settings' => $ws->settings ?? [],
            'status' => $ws->status,
            // 0.34.0 (A14): «Cerrar este negocio»: cuándo se cerró, hasta cuándo se descarga o se vuelve a abrir y cuándo se borra.
            'closure' => WorkspaceClosure::present($ws),
            'role' => $role?->value,
            // M22: `viewAgency` llega por la cuenta de agencia, no por el rol.
            'abilities' => $role === null ? [] : array_values(array_unique([
                ...$role->grantedAbilities(), ...AgencyAccess::extraAbilities(self::user(), $ws),
                // M21: el panel interno de la plataforma, solo para el equipo de Imagina.
                ...((bool) (self::user()?->getAttributes()['is_platform_admin'] ?? false) ? ['platformAdmin'] : []),
                // 0.81.0: sin un dueño en la cuenta, un administrador ve las facturas y paga.
                ...($role === WorkspaceRole::Admin && $billing['stands_in'] ? ['manageBilling'] : []),
            ])),
            // M21: el estado de cobro que rige en este negocio y por qué, para el aviso de gracia o suspensión en todo el panel.
            'billing' => Arr::except($billing, 'stands_in'),
            'branding' => self::branding($ws),
            // 0.30.0 (A10): el color del kit de marca del negocio (el editor de correo lo ofrece primero).
            'brand_kit' => ['color' => BrandKit::color($ws)],
            'requires_two_factor' => $role?->requiresTwoFactor() ?? false,
            // U2: el menú oculta los módulos fuera del plan y lo que no aplica al tipo de negocio.
            'modules' => $features['modules'],
            'capabilities' => $features['capabilities'],
            // Rediseño v2 §3: «bloqueos que enseñan» (web y canales conectados, plan que incluye cada módulo que falta).
            'connections' => $features['connections'],
            'upgrade_plans' => (object) $features['upgrade_plans'],
            // Rediseño v2 §11.1: store, services o both (null sin señales) para ocultar lo que no aplica al negocio.
            'business_type' => $features['business_type'],
            // 0.15.0 (enfoque-v3.md §3): las herramientas de Estrategias en uso y las que la persona fijó en el menú.
            'in_use' => $features['in_use'],
            'nav_pins' => $pins,
            // 0.35.0: llamadas de WhatsApp (null si no se ofrecen; `enabled` si algún número ya las tiene activadas).
            'calls' => $calls === false ? CallingAccount::forWorkspace($ws->id) : $calls,
            // Dónde están los servidores (LegalPages::hosting), para la guía de la política de privacidad del negocio.
            'hosting' => LegalPages::hosting(),
        ];
    }

    /**
     * El estado de cobro de varios negocios y si la persona hace las veces del dueño, en una consulta cada cosa (`/api/me` con
     * todos los espacios de una agencia).
     *
     * @param  iterable<Workspace>  $workspaces
     * @return array<string, array{status: string, reason: string|null, grace_ends_at: string|null, trial_ends_at: string|null, stands_in: bool}> por id de negocio
     */
    public static function billingFor(iterable $workspaces): array
    {
        $accounts = [];
        foreach ($workspaces as $ws) {
            $accounts[(string) $ws->id] = (string) $ws->account_id;
        }
        $user = self::user();
        $standsIn = $user !== null ? AccountBilling::standInFor($user, array_values(array_unique($accounts))) : [];
        $out = [];
        foreach (BillingStatus::forWorkspaces(array_map('strval', array_keys($accounts))) as $id => $status) {
            $out[$id] = $status + ['stands_in' => in_array($accounts[$id], $standsIn, true)];
        }

        return $out;
    }

    private static function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * La marca que ve el panel en este espacio de trabajo (M22, marca blanca).
     *
     * @return array{name: string, logo_url: string|null, primary_color: string, white_label: bool, agency: bool, panel_color: string|null}
     */
    public static function branding(Workspace $ws): array
    {
        $b = app(Branding::class)->for($ws);

        return [
            'name' => $b->name, 'logo_url' => $b->logoUrl, 'primary_color' => $b->primaryColor, 'white_label' => $b->whiteLabel,
            // `agency`: la marca es de la agencia (si no, la de la plataforma, que ya trae el HTML); `panel_color`: el color
            // de la agencia que pinta el panel con marca blanca (la SPA deriva los tokens con lib/brandPalette.ts).
            'agency' => $b->fromAgency, 'panel_color' => $b->panelColor,
        ];
    }

    /** @return array<string, mixed> */
    public static function site(Site $site, bool $detail = false): array
    {
        $data = [
            'id' => $site->publicId(),
            'name' => $site->name,
            'url' => $site->url,
            'host' => $site->host,
            'platform' => $site->platform,
            // Cómo se conectó y qué puede (0.95.0): el panel pregunta por `can`, no por la plataforma.
            'install' => $site->install,
            'can' => SiteCapabilities::of($site),
            'status' => $site->status,
            'plugin_version' => $site->getAttribute('plugin_version'),
            'wp_version' => $site->getAttribute('wp_version'),
            'wc_version' => $site->getAttribute('wc_version'),
            'connected_at' => $site->connected_at?->toIso8601String(),
            'last_seen_at' => $site->last_seen_at?->toIso8601String(),
            'last_event_at' => $site->last_event_at?->toIso8601String(),
            'script_seen_at' => $site->script_seen_at?->toIso8601String(),
            'backfill' => self::backfill($site->backfill_state),
        ];
        if ($detail) {
            $data += [
                'public_key' => $site->public_key,
                'rest_url' => $site->rest_url,
                'timezone' => $site->timezone,
                'currency' => $site->currency,
                'php_version' => $site->getAttribute('php_version'),
                'capabilities' => $site->capabilities ?? [],
                'settings' => $site->effectiveSettings(),
                'health' => $site->health ?? [],
                'secret_rotated_at' => $site->getAttribute('secret_rotated_at')?->toIso8601String(),
            ];
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>|null  $state
     * @return array<string, mixed>|null
     */
    public static function backfill(?array $state): ?array
    {
        if ($state === null) {
            return null;
        }
        $entities = is_array($state['entities'] ?? null) ? $state['entities'] : [];
        $total = 0;
        $sent = 0;
        foreach ($entities as $e) {
            $total += (int) ($e['total'] ?? 0);
            $sent += (int) ($e['sent'] ?? 0);
        }

        return [
            'status' => $state['status'] ?? null,
            'phase' => $state['phase'] ?? null,
            'from' => $state['from'] ?? null,
            'started_at' => $state['started_at'] ?? null,
            'finished_at' => $state['finished_at'] ?? null,
            'entities' => $entities,
            'progress' => $total > 0 ? round($sent / $total, 4) : null,
            'error' => $state['error'] ?? null,
            'reported_at' => $state['reported_at'] ?? null,
        ];
    }
}

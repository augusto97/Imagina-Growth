<?php

declare(strict_types=1);

namespace App\Domain\Platform\Settings;

use App\Domain\Billing\Gateways\BillingGateway;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Gateways\BillingUrls;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Platform\InstallationDoctor;
use App\Domain\Bookings\Google\GoogleCalendar;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Providers\ProviderRegistry;
use App\Domain\Inbox\Push\WebPushNotifier;
use App\Domain\Intelligence\Ai\Support\AiModels;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\MailSilence;
use App\Domain\Messaging\Email\Reception\MailDoor;
use App\Domain\Messaging\Email\Reception\ReceivingSetup;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\SesClientFactory;
use App\Domain\Messaging\Support\SesEventSetup;
use App\Domain\Platform\Legal\Support\LegalPages;
use App\Domain\Sheets\Support\SheetsPicker;
use App\Domain\Sheets\Support\SheetsSetup;
use App\Domain\Sites\Support\SiteSignatures;
use App\Support\Hmac\RequestSignature;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Lo que ve la SPA de Plataforma → Ajustes (F17). De un secreto solo dice si está configurado, de dónde sale (el panel
 * o el servidor) y, si es largo, sus últimos 4 caracteres: nunca el valor.
 */
final class PlatformSettingsPresenter
{
    public function __construct(
        private readonly PlatformSettings $store,
        private readonly PlatformSettingsRuntime $runtime,
        private readonly SesClientFactory $ses,
        private readonly InstallationDoctor $doctor,
        private readonly ProviderRegistry $providers,
        private readonly SetupGuideValues $guide,
    ) {}

    /** @return array{sections: list<array<string, mixed>>} */
    public function present(): array
    {
        $values = $this->store->values();
        $sections = [];
        foreach (PlatformSettingsRegistry::SECTIONS as $section) {
            $fields = [];
            foreach (PlatformSettingsRegistry::section($section) as $definition) {
                $fields[] = $this->field($definition, $values[$definition->key] ?? null);
            }
            $info = $this->info($section);
            // Lo que la guía paso a paso muestra para copiar en la consola de cada proveedor.
            $guide = $this->guide->for($section);
            if ($guide !== []) {
                $info['guide'] = $guide;
            }
            $sections[] = ['key' => $section, 'fields' => $fields, 'info' => $info];
        }

        return ['sections' => $sections];
    }

    /** @return array<string, mixed> */
    private function field(SettingDefinition $definition, mixed $stored): array
    {
        $fallback = $this->runtime->fallback($definition);
        $effective = SettingDefinition::filled($stored) ? $stored : $fallback;
        $secret = $definition->secret();

        return [
            'key' => $definition->name(),
            'type' => $definition->type,
            'options' => $definition->key === 'security.default_plan' ? $this->planOptions($effective) : ($definition->options === [] ? null : $definition->options),
            'min' => $definition->min,
            'max' => $definition->max,
            'generate' => $definition->generate,
            'value' => $secret ? null : $stored,
            'fallback' => $secret ? null : $fallback,
            'source' => SettingDefinition::filled($stored) ? 'panel' : (SettingDefinition::filled($fallback) ? 'server' : null),
            'configured' => SettingDefinition::filled($effective),
            'hint' => $secret && is_string($effective) ? self::hint($effective) : null,
        ];
    }

    /** Los últimos 4 caracteres de un secreto largo (los cortos no se insinúan). */
    public static function hint(string $secret): ?string
    {
        return mb_strlen($secret) >= 16 ? '…'.mb_substr($secret, -4) : null;
    }

    /** @return list<string> */
    private function planOptions(mixed $current): array
    {
        try {
            $ids = Plan::query()->whereNull('archived_at')->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all();
        } catch (Throwable) {
            $ids = [];
        }
        if (is_string($current) && $current !== '' && ! in_array($current, $ids, true)) {
            $ids[] = $current;
        }

        return array_values($ids);
    }

    /** @return array<string, mixed> */
    private function info(string $section): array
    {
        $panel = rtrim((string) config('app.url'), '/');

        return match ($section) {
            'mail' => [
                'configured' => ! in_array((string) config('mail.default'), ['log', 'array'], true),
                'mailer' => (string) config('mail.default'),
            ],
            'ses' => [
                'configured' => $this->ses->configured(),
                'webhook_url' => $panel.'/webhooks/ses',
                'configuration_set' => SesEventSetup::configurationSet(),
                'last_setup' => SesEventSetup::lastResult(),
            ],
            // El correo que entra (0.96.0): cómo va la preparación, y de la otra puerta, cuándo llegó el último (nunca su clave ni su secreto).
            'inbound' => [
                'configured' => Reception::ready(),
                'via' => Reception::via(),
                'region' => Reception::region(),
                'suggested_domain' => Reception::suggestedDomain(),
                'setup' => ReceivingSetup::lastResult(),
                'door' => ['configured' => MailDoor::configured()] + MailDoor::state(),
                'addresses' => $this->count(fn () => Mailboxes::inUse()),
                'silent_since' => MailSilence::forEveryone()?->toIso8601String(), // todo parece bien y a nadie le llega nada
            ],
            'meta' => [
                'configured' => $this->providers->configured(ConnectionProvider::Meta) && $this->providers->configured(ConnectionProvider::MetaWhatsApp),
                'webhook_url' => $panel.'/webhooks/meta',
                'callback_url' => ConnectionProvider::Meta->callbackUrl(),
                'domain' => (string) parse_url($panel, PHP_URL_HOST),
                'connected_accounts' => $this->count(fn () => ChannelAccount::withoutWorkspaceScope()->whereIn('provider', ['meta_cloud', 'meta_messenger', 'meta_instagram'])->where('status', '!=', 'disconnected')->count()),
            ],
            'google' => [
                'configured' => $this->providers->configured(ConnectionProvider::Google),
                'callback_url' => ConnectionProvider::Google->callbackUrl(),
                'calendar_legacy' => GoogleCalendar::legacyConfigured(),
                // Google Sheets (0.90.0): si los negocios pueden elegir una hoja que ya tienen, el número de proyecto que rige y si Google
                // dijo que la API de Sheets no está activada.
                'picker' => ['ready' => SheetsPicker::ready(), 'project' => SheetsPicker::project()],
                'sheets_off' => SheetsSetup::isMissing(),
            ],
            'tiktok' => ['configured' => $this->providers->configured(ConnectionProvider::TikTok), 'callback_url' => ConnectionProvider::TikTok->callbackUrl()],
            'linkedin' => ['configured' => $this->providers->configured(ConnectionProvider::LinkedIn), 'callback_url' => ConnectionProvider::LinkedIn->callbackUrl(), 'webhook_url' => $panel.'/webhooks/linkedin/leads'],
            'microsoft' => ['configured' => $this->providers->configured(ConnectionProvider::Microsoft), 'callback_url' => ConnectionProvider::Microsoft->callbackUrl()],
            'ai' => ['configured' => (bool) config('igr-ai.enabled') && (string) config('igr-ai.api_key') !== ''] + self::aiInfo(),
            'payments' => self::payments(),
            'security' => [
                'plans' => $this->plans(),
                'signature_v1_accepted' => SiteSignatures::acceptsV1(),
                'signature_v1_sites' => $this->doctor->legacySignatureSites(),
                'signature_v2_min_plugin' => RequestSignature::V2_MIN_PLUGIN_VERSION,
                'health_url' => $panel.'/health',
            ],
            'push' => ['configured' => WebPushNotifier::configured()],
            // Las páginas legales (0.42.0): las direcciones para Meta y Google, y si ya hay un correo para los derechos.
            'legal' => ['configured' => LegalPages::ready(), 'email' => LegalPages::contactEmail()] + LegalPages::urls() + [
                'pages' => ['privacy' => LegalPages::privacyPage(), 'terms' => LegalPages::termsPage(), 'deletion' => LegalPages::deletionPage()],
            ],
            default => [],
        };
    }

    /**
     * Lo que el formulario de la IA necesita para explicar cada opción: los modelos con su precio y sus esfuerzos, y
     * cada función con su grupo, lo de fábrica y lo que rige ahora (AiModels).
     *
     * @return array{models: list<array<string, mixed>>, features: list<array<string, mixed>>}
     */
    private static function aiInfo(): array
    {
        $models = [];
        foreach (AiModels::catalog() as $id => $entry) {
            $price = (array) config("igr-ai.pricing.{$id}", []);
            $models[] = ['id' => $id, 'efforts' => $entry['efforts'], 'default_effort' => $entry['default_effort'],
                'input_usd' => (float) ($price['input'] ?? 0), 'output_usd' => (float) ($price['output'] ?? 0)];
        }
        $features = [];
        foreach (AiModels::features() as $feature => $tier) {
            $defaults = (array) config("igr-ai.features.{$feature}", []);
            $features[] = ['key' => $feature, 'tier' => $tier, 'default_model' => (string) ($defaults['model'] ?? ''),
                'default_effort' => isset($defaults['effort']) ? (string) $defaults['effort'] : null, 'effective' => AiModels::resolve($feature)];
        }

        return ['models' => $models, 'features' => $features];
    }

    /** @return list<array{id: string, name: string}> */
    private function plans(): array
    {
        try {
            $out = [];
            foreach (Plan::query()->whereNull('archived_at')->orderBy('price_usd')->get(['id', 'name']) as $plan) {
                $out[] = ['id' => (string) $plan->id, 'name' => (string) $plan->name];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<string, mixed> cómo está cada pasarela y cuándo llegó su último aviso */
    private static function payments(): array
    {
        $gateways = app(BillingGateways::class);
        $rows = [];
        foreach (BillingGateway::ALL as $name) {
            $gateway = $gateways->get($name);
            $at = Cache::get('igr:billing:webhook:'.$name);
            $rows[$name] = [
                'configured' => $gateway->configured(), 'test' => $gateway->test(), 'webhook_url' => BillingUrls::webhook($name),
                'last_webhook_at' => is_int($at) ? CarbonImmutable::createFromTimestamp($at)->toIso8601String() : null,
            ];
        }

        return ['configured' => $gateways->configured() !== [], 'gateways' => $rows];
    }

    /** @param callable(): int $query */
    private function count(callable $query): int
    {
        try {
            return (int) $query();
        } catch (Throwable) {
            return 0;
        }
    }
}

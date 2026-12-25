<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Capture\Support\WhatsAppNumber;
use App\Domain\Cases\Support\CaseForm;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\PublicWidgetConfig;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\WorkspaceLocale;

/**
 * Las direcciones de la página de ayuda y por dónde seguir si algo no sirvió (0.91.0): el WhatsApp del negocio, el chat de su web o el formulario
 * de peticiones, quejas y reclamos, el que tenga. Corre dentro del contexto del espacio de trabajo.
 *
 * @phpstan-import-type Topic from HelpTopics
 *
 * @phpstan-type Way array{key: string, label: string, url: string}
 */
final class HelpLinks
{
    /** Con esto al final de la dirección del sitio, el chat de la web se abre solo (plugin 0.1.32). */
    public const OPEN_CHAT = '#igr-chat';

    /** La dirección de la página, sin nada después: la que se comparte y la que ve Google. */
    public static function page(Workspace $workspace): string
    {
        return BookingSettings::origin($workspace).'/p/'.BookingSettings::publicKey($workspace).'/ayuda';
    }

    /** La misma dirección mientras abra; null si la página no está publicada: el panel no ofrece un enlace que no lleva a nada. */
    public static function open(Workspace $workspace): ?string
    {
        return HelpSettings::on($workspace) ? self::page($workspace) : null;
    }

    /**
     * Por dónde escribirle al negocio, primero lo que contesta más rápido. `$about`: lo que buscaba, para que no lo repita.
     *
     * @return list<Way>
     */
    public static function ways(Workspace $workspace, ?string $about = null): array
    {
        $ways = [];
        $digits = WhatsAppNumber::digits($workspace, WhatsAppNumber::account(null));
        if ($digits !== null) {
            $about = trim((string) $about);
            $text = $about !== '' ? __('Hola, tengo una pregunta: :about', ['about' => mb_substr($about, 0, HelpSearch::QUERY_MAX)]) : __('Hola, tengo una pregunta.');
            $ways[] = ['key' => 'whatsapp', 'label' => (string) __('Escribir por WhatsApp'), 'url' => 'https://wa.me/'.$digits.'?text='.rawurlencode((string) $text)];
        }
        $chat = self::chat($workspace);
        if ($chat !== null) {
            $ways[] = ['key' => 'chat', 'label' => (string) __('Abrir el chat de nuestra web'), 'url' => $chat];
        }
        $form = self::caseForm($workspace);
        if ($form !== null) {
            $ways[] = ['key' => 'form', 'label' => $form['name'], 'url' => $form['url']];
        }

        return $ways;
    }

    /**
     * Lo que el plugin necesita para poner la ayuda y el formulario en la tienda (`/v1/s/config`, api-connector.md §5.1): la dirección la arma él.
     * null lo que no abre nada, también una página prendida que todavía no muestra ninguna respuesta. Sale igual mientras nadie cambie nada.
     *
     * @return array{page: array{title: string, topics: list<Topic>}|null, form: array{name: string}|null}
     */
    public static function forStore(Workspace $workspace): array
    {
        // En el idioma del negocio, lo pida quien lo pida: si no, la comparación con lo que ya leyó la tienda cambiaría sola.
        return WorkspaceLocale::run($workspace, function () use ($workspace): array {
            $settings = HelpSettings::for($workspace);
            $rows = $settings['on'] ? HelpCache::rows($workspace) : [];
            $used = array_flip(array_filter(array_column($rows, 'topic')));
            $form = self::caseForm($workspace);

            return [
                'page' => $rows === [] ? null : ['title' => $settings['title'] ?? HelpPagePreview::title($workspace),
                    'topics' => array_values(array_filter($settings['topics'], fn (array $topic): bool => isset($used[$topic['key']])))],
                'form' => $form === null ? null : ['name' => $form['name']],
            ];
        });
    }

    /**
     * Cómo está la web del negocio para poner en ella la ayuda y el formulario: el bloque, el widget y el código llegan con el plugin 0.1.32. En una web
     * sin plugin (0.95.0, `plugin_site` falso) se pone un enlace en su menú. Con varias manda la tienda.
     *
     * @return array{url: string, plugin: string|null, plugin_site: bool, ready: bool, needs: string}|null
     */
    public static function inStore(Workspace $workspace): ?array
    {
        $site = self::site($workspace);

        return $site === null ? null : ['url' => $site->url, 'plugin' => $site->getAttribute('plugin_version'), 'plugin_site' => $site->can(SiteCapabilities::COMMANDS),
            'ready' => ! PluginRelease::behind($site, PluginRelease::HELP_PAGE), 'needs' => PluginRelease::HELP_PAGE];
    }

    /** La web del negocio: la tienda, o la más antigua que ya contesta. */
    private static function site(Workspace $workspace): ?Site
    {
        return Site::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->storeFirst()->first();
    }

    /** Sin nada conectado: cómo contactarlo, como lo escribió en sus datos. */
    public static function contact(Workspace $workspace): ?string
    {
        return trim(BusinessProfile::for($workspace)['contact']) ?: null;
    }

    /** El chat vive en el sitio del negocio: se abre allá, si su plugin ya sabe abrirlo y sale en la página de inicio. */
    private static function chat(Workspace $workspace): ?string
    {
        $site = self::site($workspace);
        if ($site === null || ! str_starts_with($site->url, 'https://') || PluginRelease::behind($site, PluginRelease::HELP_PAGE)) {
            return null;
        }
        $live = app(PublicWidgetConfig::class)->live($site, 'home', '/')->contains(fn (OnsiteWidget $widget): bool => $widget->kind === 'web_chat');

        return $live ? rtrim($site->url, '/').'/'.self::OPEN_CHAT : null;
    }

    /**
     * El formulario de peticiones, quejas y reclamos, si el negocio lo tiene prendido: su nombre en su país y su dirección.
     *
     * @return array{name: string, url: string}|null
     */
    public static function caseForm(Workspace $workspace): ?array
    {
        return CaseForm::isOpen($workspace) ? ['url' => CaseForm::url($workspace), 'name' => CaseForm::name($workspace)] : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Capture\Support\WhatsAppNumber;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\PublicWidgetConfig;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Las direcciones de la página de ayuda y por dónde seguir si algo no sirvió (0.91.0): el WhatsApp del negocio, el chat de su web o el formulario
 * de peticiones, quejas y reclamos, el que tenga. Corre dentro del contexto del espacio de trabajo.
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

    /** Sin nada conectado: cómo contactarlo, como lo escribió en sus datos. */
    public static function contact(Workspace $workspace): ?string
    {
        return trim(BusinessProfile::for($workspace)['contact']) ?: null;
    }

    /** El chat vive en el sitio del negocio: se abre allá, si su plugin ya sabe abrirlo y sale en la página de inicio. */
    private static function chat(Workspace $workspace): ?string
    {
        $site = BookingSettings::site($workspace);
        if ($site === null || ! str_starts_with($site->url, 'https://') || PluginRelease::older($site->getAttribute('plugin_version'), PluginRelease::HELP_PAGE)) {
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
        $form = (array) (((array) (($workspace->settings ?? [])['cases'] ?? []))['form'] ?? []);
        if (! (bool) ($form['on'] ?? false)) {
            return null;
        }
        $name = is_string($form['title'] ?? null) ? trim($form['title']) : '';

        return ['url' => BookingSettings::origin($workspace).'/p/'.BookingSettings::publicKey($workspace).'/pqr', 'name' => $name !== '' ? $name : (string) match (strtoupper((string) ($workspace->country ?: 'CO'))) {
            'CO' => __('Peticiones, quejas y reclamos'),
            'MX' => __('Quejas y aclaraciones'),
            default => __('Solicitudes y reclamos'),
        }];
    }
}

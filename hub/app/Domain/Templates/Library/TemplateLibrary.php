<?php

declare(strict_types=1);

namespace App\Domain\Templates\Library;

use App\Domain\Services\Verticals\VerticalCatalog;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\SampleTexts;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use App\Support\Html\EmailHtmlSanitizer;
use App\Support\Tenancy\CurrentWorkspace;
use InvalidArgumentException;

/**
 * Biblioteca de plantillas en español por industria (modulos.md M08). Fuente:
 * library.json + email/<clave>.mjml|html compilados con build.mjs. Los textos van
 * como `[[token]]` y aquí se reemplazan por la copia de la industria (o la
 * general).
 *
 * Los flujos de la biblioteca (M09) las piden por clave con install(): es
 * idempotente (si el espacio de trabajo ya tiene esa plantilla, la devuelve).
 *
 * Las de WhatsApp (`channel: whatsapp`, flujos 21–35 y galería) traen el texto
 * propuesto para Meta: al instalarse quedan en borrador con el texto y el mapeo
 * de variables (WhatsAppLibrary) hasta enlazarse con la plantilla aprobada
 * (InstallLibraryTemplate las envía a revisión si hay un número oficial).
 *
 * La **galería** (rediseño v2 §11.5) es la misma biblioteca filtrada por
 * objetivo (`goal`) y vertical (`verticals`, `all` = todos).
 *
 * Las `wa_date_*` (0.85.0) son el WhatsApp propio de cada fecha comercial grande: nombran la fecha (`mention`, con su artículo) y se
 * aprueban una vez para todos los años, así que su texto no lleva año, cifras ni promesas. Son de unos países (`countries`) y, si la
 * fecha es de tiendas y de servicios, traen además el texto para servicios (`copy.services`, `forServices`).
 *
 * El texto de una plantilla que usa una automatización sale tal cual a los clientes de quien la prende con un clic: tiene que estar
 * listo para enviar, sin guías («Escribe aquí…») ni promesas que el negocio no hizo (0.84.0). Solo la galería puede traer guías.
 */
final class TemplateLibrary
{
    /** Dónde va el color de la marca en los correos (los mismos valores de build.mjs). */
    private const BUTTON = '#111828';

    private const BUTTON_TEXT = '#fffffe';

    /** @var array<string, mixed>|null */
    private static ?array $manifest = null;

    /** @return array{version: int, industries: list<string>, templates: list<array<string, mixed>>} */
    public static function manifest(): array
    {
        if (self::$manifest === null) {
            $decoded = json_decode((string) file_get_contents(__DIR__.'/library.json'), true, 512, JSON_THROW_ON_ERROR);
            self::$manifest = is_array($decoded) ? $decoded : [];
        }

        /** @var array{version: int, industries: list<string>, templates: list<array<string, mixed>>} */
        return self::$manifest;
    }

    /** @return list<string> */
    public static function industries(): array
    {
        return self::manifest()['industries'];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_values(array_map(fn (array $e) => (string) $e['key'], self::manifest()['templates']));
    }

    /** @return array<string, mixed>|null */
    public static function entry(string $key): ?array
    {
        foreach (self::manifest()['templates'] as $entry) {
            if ($entry['key'] === $key) {
                return $entry;
            }
        }

        return null;
    }

    /** Las que nombran una fecha comercial grande (0.85.0): el prefijo es el contrato con el calendario y con la SPA. */
    public const DATE_PREFIX = 'wa_date_';

    public static function isDate(string $key): bool
    {
        return str_starts_with($key, self::DATE_PREFIX);
    }

    /** Objetivos de la galería (rediseño v2 §11.5) y el de los flujos de seguimiento. */
    public const GOALS = ['welcome', 'promotion', 'news', 'reminder', 'event_invite', 'seasonal', 'survey', 'review', 'follow_up'];

    /**
     * Catálogo para la SPA, con la copia de la industria.
     *
     * @return list<array<string, mixed>>
     */
    public static function catalog(?string $industry = null): array
    {
        return array_map(fn (array $entry): array => self::present($entry, $industry), self::manifest()['templates']);
    }

    /**
     * La galería: las plantillas con objetivo, filtradas por objetivo, vertical, canal y país (solo las de una fecha son de unos
     * países). `$for` es el negocio que mira: con él, el texto de tienda o de servicios es el que se le instala.
     *
     * @param  array{business_type: string, vertical: string|null, ...}|null  $for
     * @return list<array<string, mixed>>
     */
    public static function gallery(?string $goal = null, ?string $vertical = null, ?string $channel = null, ?string $industry = null, ?string $country = null, ?array $for = null): array
    {
        $out = [];
        foreach (self::manifest()['templates'] as $entry) {
            $verticals = array_values(array_map('strval', (array) ($entry['verticals'] ?? [])));
            if (! is_string($entry['goal'] ?? null) || ($goal !== null && $entry['goal'] !== $goal) || ($channel !== null && $entry['channel'] !== $channel)) {
                continue;
            }
            if ($vertical !== null && ! in_array('all', $verticals, true) && ! in_array($vertical, $verticals, true)) {
                continue;
            }
            if ($country !== null && is_array($entry['countries'] ?? null) && ! in_array($country, $entry['countries'], true)) {
                continue;
            }
            $out[] = self::present($entry, $industry, $for !== null && self::forServices($entry, $for['business_type'], $for['vertical']));
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function present(array $entry, ?string $industry, bool $services = false): array
    {
        $copy = self::copy($entry, $industry, $services);
        $wa = $entry['channel'] === 'whatsapp' ? WhatsAppLibrary::compile($entry, (string) ($copy['text'] ?? '')) : null;

        return [
            'key' => $entry['key'],
            'name' => $entry['name'],
            'flow' => $entry['flow'],
            'channel' => $entry['channel'],
            'category' => $entry['category'],
            'description' => $entry['description'] ?? '',
            'goal' => $entry['goal'] ?? null,
            'verticals' => array_values(array_map('strval', (array) ($entry['verticals'] ?? []))),
            'subject' => $copy['subject'] ?? null,
            'preheader' => $copy['preheader'] ?? null,
            'text' => $copy['text'] ?? null,
            'whatsapp' => $wa === null ? null : ['name' => $wa['name'], 'category' => strtolower($wa['category']), 'body' => $wa['body'], 'footer' => $wa['footer'], 'buttons' => $wa['buttons']],
            'has_industry_copy' => $industry !== null && isset($entry['copy'][$industry]),
        ];
    }

    /**
     * Atributos de la plantilla ya con la copia de la industria (sin guardar).
     * `$copyOverride` reemplaza textos de la copia (asunto, titular, introducción…;
     * lo usa el copiloto de la Fase 4); los vacíos se ignoran. `$brandColor` (`#RRGGBB`, el del kit de marca,
     * `BrandKit::color`) pinta el botón de los correos; sin color, el botón es casi negro como siempre. Con `$services`
     * (`servicesFor`), el texto para un negocio de servicios si la plantilla lo trae.
     *
     * @param  array<string, string|null>  $copyOverride
     * @return array<string, mixed>
     */
    public static function attributes(string $key, ?string $industry = null, array $copyOverride = [], ?string $brandColor = null, bool $services = false): array
    {
        $entry = self::entry($key) ?? throw new InvalidArgumentException(__('La plantilla «:key» no existe en la biblioteca.', ['key' => $key]));
        $copy = array_replace(self::copy($entry, $industry, $services), array_map('strval', array_filter($copyOverride, fn ($v) => is_string($v) && trim($v) !== '')));
        $attributes = [
            'channel' => $entry['channel'],
            'name' => $entry['name'],
            'category' => $entry['category'],
            'library_key' => $key,
            'status' => 'ready',
        ];
        if ($entry['channel'] === 'email') {
            $attributes['subject'] = $copy['subject'] ?? '';
            $attributes['preheader'] = $copy['preheader'] ?? '';
            // El texto y el color que se llenan pasan por el mismo limpiador que lo que se guarda (0.67.0, seguridad E1).
            $attributes['body_mjml'] = EmailHtmlSanitizer::clean(self::brand(self::fill((string) file_get_contents(__DIR__.'/email/'.$key.'.mjml'), $copy), $brandColor));
            $attributes['body_html'] = EmailHtmlSanitizer::clean(self::brand(self::fill((string) file_get_contents(__DIR__.'/email/'.$key.'.html'), $copy), $brandColor));
            // Un diseño de la galería dice qué escribir («Escribe aquí la promoción…»): hasta que alguien lo escriba no está listo.
            if (array_filter($copy, SampleTexts::isGuide(...)) !== []) {
                $attributes['status'] = 'draft';
            }
        } elseif ($entry['channel'] === 'whatsapp') {
            // Borrador hasta enlazarla con la aprobada en Meta: el texto es el propuesto y el mapeo llena sus parámetros.
            $attributes['body_text'] = $copy['text'] ?? '';
            $attributes['variables'] = WhatsAppLibrary::compile($entry, (string) ($copy['text'] ?? ''))['variables'];
            $attributes['status'] = 'draft';
        } else {
            $attributes['body_text'] = $copy['text'] ?? '';
        }

        return $attributes;
    }

    /**
     * Instala la plantilla en el espacio de trabajo actual. Idempotente salvo con
     * `copy` (el usuario pidió otra copia desde la biblioteca).
     */
    /**
     * @param  array<string, string|null>  $copyOverride  textos propios (p. ej. los de un momento del calendario); con ellos siempre es una copia nueva
     * @param  string|null  $name  nombre de la copia
     */
    public static function install(Workspace $workspace, string $key, ?string $industry = null, ?string $createdBy = null, bool $copy = false, array $copyOverride = [], ?string $name = null): Template
    {
        return app(CurrentWorkspace::class)->run($workspace, function () use ($workspace, $key, $industry, $createdBy, $copy, $copyOverride, $name): Template {
            if (! $copy && $copyOverride === []) {
                $existing = Template::query()->inLibrary()->where('library_key', $key)->where('status', '!=', 'archived')->orderBy('created_at')->orderBy('id')->first();
                if ($existing !== null) {
                    return $existing;
                }
            }
            $industry ??= is_string($workspace->getAttribute('industry')) ? $workspace->getAttribute('industry') : null;
            $attributes = self::attributes($key, $industry, $copyOverride, BrandKit::color($workspace), self::servicesFor($workspace, $key));
            if ($name !== null && trim($name) !== '') {
                $attributes['name'] = mb_substr(trim($name), 0, 160);
            }

            return Template::query()->create(['workspace_id' => $workspace->id, 'created_by' => $createdBy] + $attributes);
        });
    }

    /**
     * ¿A este negocio le va el texto para servicios (`copy.services`) de la plantilla? Es la misma elección del calendario comercial
     * (`CommercialCalendar::campaignFor`): a uno de servicios, siempre; a una tienda, nunca; y a uno que hace las dos cosas, solo si la
     * plantilla también es para sus servicios.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function forServices(array $entry, string $businessType, ?string $vertical): bool
    {
        if (! is_array($entry['copy']['services'] ?? null) || $businessType === 'store') {
            return false;
        }
        $verticals = (array) ($entry['verticals'] ?? []);

        return $businessType === 'services' || in_array('all', $verticals, true) || ($vertical !== null && $vertical !== 'store' && in_array($vertical, $verticals, true));
    }

    /** Lo mismo para un espacio de trabajo: solo mira a qué se dedica si la plantilla trae los dos textos. */
    public static function servicesFor(Workspace $workspace, string $key): bool
    {
        $entry = self::entry($key);
        if ($entry === null || ! is_array($entry['copy']['services'] ?? null)) {
            return false;
        }
        $profile = VerticalCatalog::forWorkspace($workspace);

        return self::forServices($entry, $profile['business_type'], $profile['vertical']);
    }

    /**
     * Los textos: los de siempre, encima los de servicios si aplican y encima los de la industria.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, string>
     */
    public static function copy(array $entry, ?string $industry, bool $services = false): array
    {
        $copy = (array) ($entry['copy']['default'] ?? []);
        if ($services && is_array($entry['copy']['services'] ?? null)) {
            $copy = array_replace($copy, $entry['copy']['services']);
        }
        if ($industry !== null && is_array($entry['copy'][$industry] ?? null)) {
            $copy = array_replace($copy, $entry['copy'][$industry]);
        }

        return array_map(fn ($v) => (string) $v, $copy);
    }

    /**
     * El color del botón (build.mjs marca su fondo con `BUTTON` y su texto con `BUTTON_TEXT`): la marca con su texto
     * legible (`ReadableColor`, 4,5:1) o el casi negro de siempre con blanco.
     */
    private static function brand(string $source, ?string $color): string
    {
        $color = BrandKit::hex($color);

        return str_ireplace([self::BUTTON, self::BUTTON_TEXT], $color === null ? ['#111827', '#ffffff'] : [$color, BrandKit::textOn($color)], $source);
    }

    /** @param  array<string, string>  $copy */
    private static function fill(string $source, array $copy): string
    {
        return (string) preg_replace_callback('/\[\[([a-z_]+)\]\]/', fn (array $m) => htmlspecialchars($copy[$m[1]] ?? '', ENT_NOQUOTES, 'UTF-8', false), $source);
    }
}

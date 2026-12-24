<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * El formulario público de peticiones, quejas y reclamos (0.91.0, docs/diseno/casos-pqr-ayuda.md §5): **la** lectura de sus ajustes
 * (`workspaces.settings.cases.form`), su nombre en cada país, los tipos que ofrece y su dirección. Está apagado hasta que el negocio lo
 * prende. Lo que se dice de la ley está en docs/cumplimiento.md: ayuda a cumplirla, no la promete.
 *
 * @phpstan-type Settings array{on: bool, title: string|null, intro: string|null, index: bool, chat: bool}
 */
final class CaseForm
{
    public const MAX_TITLE = 80;

    public const MAX_INTRO = 500;

    /**
     * La autoridad de protección al consumidor que la página enlaza. Colombia: Ley 1480 de 2011, art. 50, parágrafo (docs/cumplimiento.md). La
     * tienda también la enlaza en su página principal: eso lo hace el negocio en su sitio, y los ajustes se lo recuerdan.
     */
    private const AUTHORITY = ['CO' => ['name' => 'Superintendencia de Industria y Comercio', 'url' => 'https://www.sic.gov.co/']];

    /** @return Settings */
    public static function defaults(): array
    {
        return [
            'on' => false,
            'title' => null,    // por defecto, el nombre que se usa en su país
            'intro' => null,
            'index' => false,   // que salga en Google
            'chat' => false,    // un enlace al pie del chat de la web
        ];
    }

    /** @return Settings */
    public static function for(Workspace $workspace): array
    {
        $saved = (array) (((array) (($workspace->settings ?? [])['cases'] ?? []))['form'] ?? []);
        $text = fn (string $key): ?string => is_string($saved[$key] ?? null) && trim($saved[$key]) !== '' ? trim($saved[$key]) : null;

        return ['on' => (bool) ($saved['on'] ?? false), 'title' => $text('title'), 'intro' => $text('intro'), 'index' => (bool) ($saved['index'] ?? false), 'chat' => (bool) ($saved['chat'] ?? false)];
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'on' => ['sometimes', 'boolean'],
            'title' => ['sometimes', 'nullable', 'string', 'max:'.self::MAX_TITLE],
            'intro' => ['sometimes', 'nullable', 'string', 'max:'.self::MAX_INTRO],
            'index' => ['sometimes', 'boolean'],
            'chat' => ['sometimes', 'boolean'],
        ];
    }

    /** @param  array<string, mixed>  $values  solo lo que cambia */
    public static function save(Workspace $workspace, array $values): void
    {
        DB::transaction(function () use ($workspace, $values): void {
            $locked = Workspace::query()->lockForUpdate()->findOrFail($workspace->id); // otros módulos escriben en el mismo JSON
            self::put($locked, $values);
            $locked->save();
            $workspace->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Los pone en el modelo, sin guardarlo: así pinta la vista previa.
     *
     * @param  array<string, mixed>  $values
     */
    public static function put(Workspace $workspace, array $values): void
    {
        $settings = (array) ($workspace->settings ?? []);
        $cases = (array) ($settings['cases'] ?? []);
        $cases['form'] = array_replace((array) ($cases['form'] ?? []), array_intersect_key($values, self::defaults()));
        $settings['cases'] = $cases;
        $workspace->forceFill(['settings' => $settings]);
    }

    /** Cómo se llama en la página: lo que escribió el negocio o el nombre que se usa en su país. */
    public static function name(Workspace $workspace): string
    {
        return self::for($workspace)['title'] ?? self::countryName($workspace);
    }

    public static function countryName(Workspace $workspace): string
    {
        return (string) match (self::country($workspace)) {
            'CO' => __('Peticiones, quejas y reclamos'),
            'MX' => __('Quejas y aclaraciones'),
            default => __('Solicitudes y reclamos'),
        };
    }

    /** El tipo como lo lee el cliente. En Colombia una solicitud se llama petición. */
    public static function label(Workspace $workspace, string $kind): string
    {
        return $kind === 'request' && self::country($workspace) === 'CO' ? (string) __('Petición') : mb_ucfirst(CaseTexts::kind($kind));
    }

    /**
     * Los tipos que ofrece, con una frase que ayuda a elegir.
     *
     * @return list<array{value: string, label: string, help: string}>
     */
    public static function kinds(Workspace $workspace): array
    {
        return array_map(fn (string $kind): array => ['value' => $kind, 'label' => self::label($workspace, $kind), 'help' => (string) match ($kind) {
            'complaint' => __('No te gustó cómo te atendieron.'),
            'claim' => __('Un producto o un servicio salió mal, o un cobro no era.'),
            'return' => __('Quieres devolver algo que compraste.'),
            'warranty' => __('Algo se dañó o dejó de funcionar.'),
            'suggestion' => __('Tienes una idea para mejorar.'),
            default => __('Quieres pedir o preguntar algo.'),
        }], CaseSettings::kinds($workspace));
    }

    /** @return array{name: string, url: string}|null */
    public static function authority(Workspace $workspace): ?array
    {
        return self::AUTHORITY[self::country($workspace)] ?? null;
    }

    public static function url(Workspace $workspace): string
    {
        return BookingSettings::origin($workspace).'/p/'.BookingSettings::publicKey($workspace).'/pqr';
    }

    /** «¿Ya tienes un caso?»: para pedir el enlace que se perdió. Abre aunque el formulario esté apagado: el equipo y el agente también abren casos. */
    public static function lostUrl(Workspace $workspace): string
    {
        return self::url($workspace).'/mi-caso';
    }

    /**
     * El enlace al pie del chat de la web, si el negocio lo prendió.
     *
     * @return array{url: string, label: string}|null
     */
    public static function chatLink(Workspace $workspace): ?array
    {
        return self::for($workspace)['chat'] && self::isOpen($workspace) ? ['url' => self::url($workspace), 'label' => self::name($workspace)] : null;
    }

    /** Prendido, y con algún tipo que se pueda elegir. */
    public static function isOpen(Workspace $workspace): bool
    {
        return self::for($workspace)['on'] && CaseSettings::kinds($workspace) !== [];
    }

    /** Un tipo que sigue en uso: el que se pide o el primero que haya. */
    public static function usable(Workspace $workspace, string $kind): ?string
    {
        $kinds = CaseSettings::kinds($workspace);

        return in_array($kind, $kinds, true) ? $kind : ($kinds[0] ?? null);
    }

    private static function country(Workspace $workspace): string
    {
        return strtoupper((string) ($workspace->country ?: 'CO'));
    }
}

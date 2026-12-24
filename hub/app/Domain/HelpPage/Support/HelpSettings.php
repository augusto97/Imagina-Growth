<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Los ajustes de la página de ayuda, en `workspaces.settings.help_page` (0.91.0, docs/diseno/casos-pqr-ayuda.md §6): si está publicada, su título y
 * su saludo, si puede salir en Google y los temas en su orden. **Apagada de fábrica.** Qué respuestas se muestran no va aquí: va con cada una.
 *
 * @phpstan-import-type Topic from HelpTopics
 *
 * @phpstan-type Settings array{on: bool, title: string|null, intro: string|null, index: bool, topics: list<Topic>}
 */
final class HelpSettings
{
    public const TITLE_MAX = 80;

    public const INTRO_MAX = 240;

    /** @return Settings */
    public static function defaults(): array
    {
        return ['on' => false, 'title' => null, 'intro' => null, 'index' => false, 'topics' => HelpTopics::defaults()];
    }

    /**
     * ¿Está publicada? Sin mirar qué muestra: lo pregunta el agente en cada respuesta. Sin el agente en el plan (M21) no se ve, porque nadie podría
     * corregirla ni quitarla; lo elegido no se toca y vuelve con él.
     */
    public static function on(Workspace $workspace): bool
    {
        return (bool) (((array) (($workspace->settings ?? [])['help_page'] ?? []))['on'] ?? false) && app(Entitlements::class)->allows($workspace, 'ai_agent');
    }

    /** @return Settings */
    public static function for(Workspace $workspace): array
    {
        $saved = (array) (($workspace->settings ?? [])['help_page'] ?? []);
        $topics = [];
        foreach (is_array($saved['topics'] ?? null) ? $saved['topics'] : HelpTopics::defaults(HelpAudience::services($workspace)) as $topic) {
            if (is_array($topic) && is_string($topic['key'] ?? null) && is_string($topic['name'] ?? null)) {
                $topics[] = ['key' => $topic['key'], 'name' => $topic['name']];
            }
        }
        $text = fn (string $key): ?string => is_string($saved[$key] ?? null) && trim($saved[$key]) !== '' ? trim($saved[$key]) : null;

        return ['on' => self::on($workspace), 'title' => $text('title'), 'intro' => $text('intro'), 'index' => (bool) ($saved['index'] ?? false), 'topics' => $topics];
    }

    /** @return array<string, string> la clave y el nombre de cada tema, en su orden */
    public static function topics(Workspace $workspace): array
    {
        return array_column(self::for($workspace)['topics'], 'name', 'key');
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'on' => ['sometimes', 'boolean'],
            'title' => ['sometimes', 'nullable', 'string', 'max:'.self::TITLE_MAX],
            'intro' => ['sometimes', 'nullable', 'string', 'max:'.self::INTRO_MAX],
            'index' => ['sometimes', 'boolean'],
            'topics' => ['sometimes', 'array', 'list', 'max:'.HelpTopics::MAX],
            'topics.*.key' => ['nullable', 'string', 'max:40'],
            'topics.*.name' => ['required', 'string', 'max:'.HelpTopics::NAME_MAX],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'title.max' => (string) __('El título puede tener hasta :max letras.', ['max' => self::TITLE_MAX]),
            'intro.max' => (string) __('El saludo puede tener hasta :max letras.', ['max' => self::INTRO_MAX]),
            'topics.max' => (string) __('Puedes tener hasta :max temas.', ['max' => HelpTopics::MAX]),
            'topics.*.name.required' => (string) __('Escribe el nombre del tema.'),
            'topics.*.name.max' => (string) __('El nombre del tema puede tener hasta :max letras.', ['max' => HelpTopics::NAME_MAX]),
        ];
    }

    /**
     * Guarda lo que cambió.
     *
     * @param  array<string, mixed>  $values
     */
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
        $saved = (array) ($settings['help_page'] ?? []);
        foreach (array_intersect_key($values, self::defaults()) as $key => $value) {
            $saved[$key] = match ($key) {
                'topics' => self::keyed((array) $value),
                'on', 'index' => (bool) $value,
                default => trim((string) $value) !== '' ? trim((string) $value) : null,
            };
        }
        $settings['help_page'] = $saved;
        $workspace->forceFill(['settings' => $settings]);
    }

    /**
     * Cada tema con su clave, que va en su dirección: el nuevo la toma de su nombre y no cambia más aunque le cambien el nombre.
     *
     * @param  array<int, mixed>  $topics
     * @return list<Topic>
     */
    private static function keyed(array $topics): array
    {
        $out = $used = [];
        foreach ($topics as $topic) {
            $key = is_array($topic) && is_string($topic['key'] ?? null) ? HelpSlug::clean($topic['key']) : '';
            if ($key !== '' && $key !== HelpTopics::OTHER && ! isset($used[$key])) {
                $used[$key] = true;
            }
        }
        $kept = [];
        foreach ($topics as $topic) {
            $name = trim((string) (is_array($topic) ? $topic['name'] ?? '' : ''));
            $key = is_array($topic) && is_string($topic['key'] ?? null) ? HelpSlug::clean($topic['key']) : '';
            if ($name === '') {
                continue;
            }
            if ($key === '' || $key === HelpTopics::OTHER || isset($kept[$key])) {
                $base = substr(HelpSlug::from($name), 0, 36);
                $key = $base = trim($base, '-');
                for ($n = 2; isset($used[$key]) || $key === HelpTopics::OTHER; $n++) {
                    $key = $base.'-'.$n;
                }
                $used[$key] = true;
            }
            $kept[$key] = true;
            $out[] = ['key' => $key, 'name' => mb_substr($name, 0, HelpTopics::NAME_MAX)];
        }

        return $out;
    }
}

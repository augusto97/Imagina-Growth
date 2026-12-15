<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Forms\Support;

use App\Domain\Quotes\Models\QuoteCalculator;
use App\Domain\Services\Leads\Models\LeadQualificationSet;

/**
 * El JSON de los formularios de WhatsApp (WhatsApp Flows, 0.52.0) sin servidor propio: una sola pantalla que termina con
 * `complete` y manda las respuestas en la respuesta `nfm_reply` del webhook (`ChatFormReplies`). Límites de Meta
 * (verificados el 15 de diciembre de 2026, https://developers.facebook.com/documentation/business-messaging/whatsapp/flows/guides/components):
 * versión 7.3; hasta 50 componentes por pantalla; etiqueta de 20 caracteres en `TextInput`, `TextArea` y `Dropdown` y
 * de 30 en `RadioButtonsGroup` y `CheckboxGroup`; título de cada opción de 30; de 1 a 20 opciones en los grupos y hasta
 * 200 en el desplegable; `TextSubheading` 80, `TextBody` 4.096 y el botón del pie 35.
 *
 * Una pregunta que no cabe en la etiqueta va completa en un `TextBody` y el campo lleva una etiqueta corta. Los nombres de
 * los campos son `f0`, `f1`… y el mapa nombre → clave se guarda con cada envío (`ChatFormSend::data`): si el cotizador o
 * las preguntas cambian, la respuesta de un formulario viejo se lee igual.
 *
 * Agendar es uno por número: el servicio y los horarios entran como datos al mandarlo (`flow_action_payload.data`).
 */
final class FlowJson
{
    public const VERSION = '7.3';

    public const SCREEN = 'FORM';

    public const LABEL = 20;

    public const CHOICE_LABEL = 30;

    public const OPTION_TITLE = 30;

    public const OPTION_DESCRIPTION = 300;

    public const SUBHEADING = 80;

    public const BODY = 4096;

    public const HELPER = 80;

    public const FOOTER = 35;

    public const SCREEN_TITLE = 30;

    public const CHOICES_MAX = 20;

    public const DROPDOWN_MAX = 200;

    public const COMPONENTS_MAX = 50;

    /** Lo que se escribe en un campo de texto (`TextArea`). */
    public const NOTE_MAX = 600;

    /**
     * Agendar: el servicio arriba, el día y la hora en un desplegable y un comentario opcional.
     *
     * @return array<string, mixed>
     */
    public static function booking(): array
    {
        $children = [
            ['type' => 'TextSubheading', 'text' => '${data.service}'],
            ['type' => 'Dropdown', 'name' => 'slot', 'label' => self::cut(__('Día y hora'), self::LABEL), 'required' => true, 'data-source' => '${data.slots}'],
            ['type' => 'TextArea', 'name' => 'note', 'label' => self::cut(__('Comentarios'), self::LABEL), 'required' => false, 'max-length' => 300],
            self::footer(__('Agendar'), ['slot' => '${form.slot}', 'note' => '${form.note}']),
        ];

        return self::document(__('Agendar cita'), $children, [
            'service' => ['type' => 'string', '__example__' => 'Corte de cabello'],
            'slots' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'title' => ['type' => 'string']]],
                '__example__' => [['id' => '1766000000', 'title' => 'mié 17 dic · 10:00 a. m.']]],
        ]);
    }

    /**
     * Los datos de agendar para un envío.
     *
     * @param  list<array{id: string, title: string}>  $slots
     * @return array<string, mixed>
     */
    public static function bookingData(string $service, array $slots): array
    {
        return [
            'service' => self::cut($service, self::SUBHEADING),
            'slots' => array_map(fn (array $s) => ['id' => $s['id'], 'title' => self::cut($s['title'], self::OPTION_TITLE)], array_slice($slots, 0, self::DROPDOWN_MAX)),
        ];
    }

    /**
     * Cotizar con un cotizador: sus preguntas y, si tiene, el paquete.
     *
     * @return array{json: array<string, mixed>, fields: array<string, array{key: string, type: string, label: string, options: array<string, string>}>}|null null si no cabe en una pantalla
     */
    public static function quote(QuoteCalculator $calculator): ?array
    {
        $def = (array) $calculator->definition;
        $children = [];
        $fields = [];
        $payload = [];
        $intro = trim((string) ($def['intro'] ?? ''));
        if ($intro !== '') {
            $children[] = ['type' => 'TextBody', 'text' => self::cut($intro, self::BODY)];
        }
        $packages = array_values((array) ($def['packages'] ?? []));
        if ($packages !== []) {
            $options = array_map(fn (array $p) => array_filter([
                'id' => (string) $p['key'],
                'title' => self::cut((string) $p['label'], self::OPTION_TITLE),
                'description' => is_string($p['description'] ?? null) && trim($p['description']) !== '' ? self::cut($p['description'], self::OPTION_DESCRIPTION) : null,
            ], fn ($v) => $v !== null), $packages);
            array_push($children, ...self::choice('package', __('Elige un paquete'), $options, $calculator->kind === 'package', false));
            $fields['package'] = ['key' => 'package', 'type' => 'package', 'label' => __('Paquete'), 'options' => self::titles($options)];
            $payload['package'] = '${form.package}';
        }
        foreach (array_values((array) ($def['fields'] ?? [])) as $i => $f) {
            $name = 'f'.$i;
            $label = (string) $f['label'];
            $required = (bool) ($f['required'] ?? false);
            if ($f['type'] === 'number') {
                $unit = trim((string) ($f['unit'] ?? ''));
                array_push($children, ...self::input($name, $label.($unit !== '' ? ' ('.$unit.')' : ''), 'number', $required, $f['help'] ?? null));
                $options = [];
            } else {
                $options = array_map(fn (array $o) => ['id' => (string) $o['value'], 'title' => self::cut((string) $o['label'], self::OPTION_TITLE)], array_values((array) ($f['options'] ?? [])));
                array_push($children, ...self::choice($name, $label, $options, $required, $f['type'] === 'checkbox'));
            }
            $fields[$name] = ['key' => (string) $f['key'], 'type' => (string) $f['type'], 'label' => self::cut($label, self::SUBHEADING), 'options' => self::titles($options)];
            $payload[$name] = '${form.'.$name.'}';
        }
        $note = trim((string) ($def['note'] ?? ''));
        if ($note !== '') {
            $children[] = ['type' => 'TextCaption', 'text' => self::cut($note, 409)];
        }
        $children[] = self::footer(__('Ver mi precio'), $payload);
        if (count($children) > self::COMPONENTS_MAX || $fields === []) {
            return null;
        }

        return ['json' => self::document($calculator->name, $children), 'fields' => $fields];
    }

    /**
     * Calificar con un juego de preguntas (hasta 8: siempre cabe).
     *
     * @return array{json: array<string, mixed>, fields: array<string, array{key: string, type: string, label: string, options: array<string, string>}>}|null
     */
    public static function qualify(LeadQualificationSet $set): ?array
    {
        $children = [];
        $fields = [];
        $payload = [];
        foreach (array_values($set->questions) as $i => $q) {
            $name = 'f'.$i;
            $label = (string) $q['text'];
            $required = (bool) ($q['required'] ?? true);
            $options = [];
            if ($q['type'] === 'number') {
                array_push($children, ...self::input($name, $label, 'number', $required, null));
            } elseif ($q['type'] === 'text') {
                array_push($children, ...self::input($name, $label, 'text', $required, null));
            } else {
                $options = array_map(fn (array $o) => ['id' => (string) $o['key'], 'title' => self::cut((string) $o['label'], self::OPTION_TITLE)], array_values((array) ($q['options'] ?? [])));
                array_push($children, ...self::choice($name, $label, $options, $required, false));
            }
            $fields[$name] = ['key' => (string) $q['key'], 'type' => (string) $q['type'], 'label' => self::cut($label, self::SUBHEADING), 'options' => self::titles($options)];
            $payload[$name] = '${form.'.$name.'}';
        }
        if ($fields === []) {
            return null;
        }
        $children[] = self::footer(__('Enviar'), $payload);

        return ['json' => self::document($set->name, $children), 'fields' => $fields];
    }

    /**
     * La huella de lo publicado: si cambia, se publica un formulario nuevo en Meta.
     *
     * @param  array<string, mixed>  $json
     */
    public static function fingerprint(array $json): string
    {
        return hash('sha256', (string) json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  list<array<string, mixed>>  $children
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function document(string $title, array $children, array $data = []): array
    {
        $screen = ['id' => self::SCREEN, 'title' => self::cut($title, self::SCREEN_TITLE), 'terminal' => true];
        if ($data !== []) {
            $screen['data'] = $data;
        }
        $screen['layout'] = ['type' => 'SingleColumnLayout', 'children' => $children];

        return ['version' => self::VERSION, 'screens' => [$screen]];
    }

    /**
     * Un campo de texto o de número. Si la pregunta no cabe en la etiqueta, va completa arriba.
     *
     * @return list<array<string, mixed>>
     */
    private static function input(string $name, string $question, string $kind, bool $required, mixed $help): array
    {
        [$intro, $label] = self::labelFor($question, self::LABEL, __('Tu respuesta'));
        $component = $kind === 'text'
            ? ['type' => 'TextArea', 'name' => $name, 'label' => $label, 'required' => $required, 'max-length' => 300]
            : ['type' => 'TextInput', 'name' => $name, 'label' => $label, 'input-type' => 'number', 'required' => $required];
        if (is_string($help) && trim($help) !== '') {
            $component['helper-text'] = self::cut($help, self::HELPER);
        }

        return [...$intro, $component];
    }

    /**
     * Elegir una opción (radio; con más de 20, desplegable) o varias (casillas, hasta 20).
     *
     * @param  list<array<string, string>>  $options
     * @return list<array<string, mixed>>
     */
    private static function choice(string $name, string $question, array $options, bool $required, bool $many): array
    {
        if ($many) {
            [$intro, $label] = self::labelFor($question, self::CHOICE_LABEL, __('Elige las que apliquen'));

            return [...$intro, ['type' => 'CheckboxGroup', 'name' => $name, 'label' => $label, 'required' => $required,
                'data-source' => array_slice($options, 0, self::CHOICES_MAX)]];
        }
        if (count($options) > self::CHOICES_MAX) {
            [$intro, $label] = self::labelFor($question, self::LABEL, __('Elige una opción'));

            return [...$intro, ['type' => 'Dropdown', 'name' => $name, 'label' => $label, 'required' => $required,
                'data-source' => array_slice($options, 0, self::DROPDOWN_MAX)]];
        }
        [$intro, $label] = self::labelFor($question, self::CHOICE_LABEL, __('Elige una opción'));

        return [...$intro, ['type' => 'RadioButtonsGroup', 'name' => $name, 'label' => $label, 'required' => $required, 'data-source' => $options]];
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: string}
     */
    private static function labelFor(string $question, int $max, string $short): array
    {
        $question = trim((string) preg_replace('/\s+/u', ' ', $question));
        if (mb_strlen($question) <= $max) {
            return [[], $question];
        }

        return [[['type' => 'TextBody', 'text' => self::cut($question, self::BODY)]], self::cut($short, $max)];
    }

    /**
     * @param  array<string, string>  $payload
     * @return array<string, mixed>
     */
    private static function footer(string $label, array $payload): array
    {
        return ['type' => 'Footer', 'label' => self::cut($label, self::FOOTER), 'on-click-action' => ['name' => 'complete', 'payload' => (object) $payload]];
    }

    /**
     * @param  list<array<string, string>>  $options
     * @return array<string, string> ID → lo que se mostró
     */
    private static function titles(array $options): array
    {
        $out = [];
        foreach ($options as $o) {
            $out[(string) $o['id']] = (string) $o['title'];
        }

        return $out;
    }

    public static function cut(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)).'…';
    }
}

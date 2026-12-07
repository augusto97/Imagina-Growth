<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Tools;

use App\Domain\Contacts\Models\ContactField;
use App\Domain\Contacts\Support\ContactFieldValues;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\ChatOrganizing;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;

/**
 * El agente ordena el chat (0.24.0, inteligencia.md §6.19): `add_label`, `save_contact_field`, `add_note` y
 * `close_conversation`, cada una solo si el dueño la prendió (`AgentSettings::organizeRules`) y solo cuando el agente
 * atiende solo o en «Pruébalo» (`AgentRun::$organizing`), nunca en una sugerencia ni en un seguimiento. Las herramientas
 * validan y dejan el pedido en el turno (`AgentRun::$organize`); lo aplica `Actions\ApplyChatOrganizing` cuando el turno
 * termina bien (la respuesta salió o pasó el chat). Usan solo lo que ya existe: las etiquetas de la lista del dueño y los
 * campos marcados para la IA; nunca crean otros.
 */
final class OrganizeTools
{
    public const LABEL = 'add_label';

    public const FIELD = 'save_contact_field';

    public const NOTE = 'add_note';

    public const CLOSE = 'close_conversation';

    public const NAMES = [self::LABEL, self::FIELD, self::NOTE, self::CLOSE];

    /** Lo que hace el agente al cerrar si el dueño no escribió cuándo. */
    private const CLOSE_WHEN = 'la persona ya tiene lo que necesitaba, no queda nada pendiente y se despide o da las gracias';

    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        if (! $run->organizing || ($run->conversation === null && ! $run->isTest)) {
            return [];
        }
        $rules = $run->settings->organizeRules();
        $tools = [];
        if ($rules['labels']['enabled'] && $rules['labels']['list'] !== []) {
            $tools[] = $this->label($run, $rules['labels']['list']);
        }
        if ($rules['fields']['enabled'] && ($run->contact !== null || $run->isTest)) {
            $fields = array_values(ContactField::query()->where('workspace_id', $run->workspace->id)->where('ai_fill', true)->where('is_sensitive', false)
                ->orderBy('position')->orderBy('label')->get()->all());
            if ($fields !== []) {
                $tools[] = $this->field($run, $fields);
            }
        }
        if ($rules['notes']['enabled']) {
            $tools[] = $this->note($run, $rules['notes']['when']);
        }
        if ($rules['close']['enabled']) {
            $tools[] = $this->close($run, $rules['close']['when']);
        }

        return $tools;
    }

    /** @param list<array{name: string, when: string}> $list */
    private function label(AgentRun $run, array $list): AiTool
    {
        $names = array_map(fn (array $l) => $l['name'], $list);
        $lines = implode("\n", array_map(fn (array $l) => '- «'.$l['name'].'»'.($l['when'] !== '' ? ': '.$l['when'] : ''), $list));

        return new AiTool(self::LABEL,
            "Pone una etiqueta a este chat para que el equipo lo encuentre y lo ordene. Solo las de esta lista y cuando se cumple lo que dice cada una:\n{$lines}\nNo le digas al cliente que pusiste una etiqueta.",
            self::schema(['label' => ['type' => 'string', 'enum' => $names, 'description' => 'La etiqueta, tal cual está en la lista']]),
            function (array $in) use ($run, $names): array {
                $label = (string) ($in['label'] ?? '');
                if (! in_array($label, $names, true)) {
                    return ['ok' => false, 'note' => 'Esa etiqueta no está en la lista.'];
                }
                $labels = array_values(array_unique([...array_column(array_filter($run->organize, fn (array $o) => $o['kind'] === 'label'), 'label'), $label]));
                if (count($labels) > ChatOrganizing::LABELS_PER_TURN) {
                    return ['ok' => false, 'note' => 'Ya pusiste suficientes etiquetas en este mensaje.'];
                }
                $run->organize = [...array_values(array_filter($run->organize, fn (array $o) => ! ($o['kind'] === 'label' && $o['label'] === $label))), ['kind' => 'label', 'label' => $label]];

                return ['ok' => true, 'next' => 'Listo. Sigue con tu respuesta sin mencionarlo.'];
            });
    }

    /** @param list<ContactField> $fields */
    private function field(AgentRun $run, array $fields): AiTool
    {
        $byKey = [];
        $lines = [];
        foreach ($fields as $f) {
            $byKey[$f->key] = $f;
            $type = match ($f->type) {
                'number' => 'un número',
                'date' => 'una fecha AAAA-MM-DD',
                'bool' => 'sí o no',
                'enum' => 'una de: '.implode(', ', $f->optionList()),
                default => 'texto corto',
            };
            $lines[] = '- '.$f->key.' («'.$f->label.'», '.$type.')'.(trim((string) $f->ai_hint) !== '' ? ': '.trim((string) $f->ai_hint) : '');
        }

        return new AiTool(self::FIELD,
            "Guarda en la ficha del cliente un dato que él mismo escribió en este chat: nunca lo deduzcas ni lo inventes. Campos:\n".implode("\n", $lines)
            ."\nPasa en quote sus palabras exactas. Sin correos ni teléfonos. No le digas al cliente que lo guardaste.",
            self::schema([
                'field' => ['type' => 'string', 'enum' => array_keys($byKey), 'description' => 'La clave del campo'],
                'value' => ['type' => 'string', 'description' => 'El valor, corto y con el formato del campo'],
                'quote' => ['type' => 'string', 'description' => 'Las palabras exactas del cliente que lo dicen'],
            ]),
            function (array $in) use ($run, $byKey): array {
                $field = $byKey[(string) ($in['field'] ?? '')] ?? null;
                if ($field === null) {
                    return ['ok' => false, 'note' => 'Ese campo no existe.'];
                }
                $check = ContactFieldValues::fromCustomer($field, (string) ($in['value'] ?? ''), (string) ($in['quote'] ?? ''), $run->customerTexts);
                if (! $check['ok']) {
                    return ['ok' => false, 'note' => $check['error']];
                }
                if ($run->contact !== null && ! ContactFieldValues::aiMayWrite($run->contact, $field->key)) {
                    return ['ok' => false, 'note' => 'Ese campo ya lo llenó alguien del equipo: no lo cambies. Si el cliente dio un dato distinto, sigue la conversación con normalidad.'];
                }
                $others = array_values(array_filter($run->organize, fn (array $o) => ! ($o['kind'] === 'field' && $o['key'] === $field->key)));
                if (count(array_filter($others, fn (array $o) => $o['kind'] === 'field')) >= ChatOrganizing::FIELDS_PER_TURN) {
                    return ['ok' => false, 'note' => 'Ya guardaste suficientes datos en este mensaje.'];
                }
                $run->organize = [...$others, ['kind' => 'field', 'key' => $field->key, 'label' => $field->label, 'value' => $check['value']]];

                return ['ok' => true, 'next' => 'Guardado. Sigue con tu respuesta sin mencionarlo.'];
            });
    }

    private function note(AgentRun $run, ?string $when): AiTool
    {
        return new AiTool(self::NOTE,
            'Deja una nota interna en este chat para el equipo (el cliente no la ve): algo que el equipo debe saber para seguir, en 1 a 3 frases.'
            .($when !== null ? ' Cuándo: '.$when.'.' : ' Úsala solo si hay algo útil para el equipo que no quede claro leyendo el chat.')
            .' Sin correos ni teléfonos. No le digas al cliente que dejaste una nota.',
            self::schema(['text' => ['type' => 'string', 'description' => 'La nota para el equipo, en 1 a 3 frases']]),
            function (array $in) use ($run): array {
                $text = mb_substr(trim((string) PiiScrubber::scrub((string) ($in['text'] ?? ''))), 0, ChatOrganizing::NOTE_MAX);
                if ($text === '') {
                    return ['ok' => false, 'note' => 'La nota está vacía.'];
                }
                if (count(array_filter($run->organize, fn (array $o) => $o['kind'] === 'note')) >= ChatOrganizing::NOTES_PER_TURN) {
                    return ['ok' => false, 'note' => 'Ya dejaste una nota en este mensaje.'];
                }
                $run->organize[] = ['kind' => 'note', 'text' => $text];

                return ['ok' => true, 'next' => 'Listo. Sigue con tu respuesta sin mencionarlo.'];
            });
    }

    private function close(AgentRun $run, ?string $when): AiTool
    {
        return new AiTool(self::CLOSE,
            'Cierra este chat después de tu respuesta porque cumplió su objetivo: '.rtrim($when ?? self::CLOSE_WHEN, '.').'. '
            .'No lo cierres si te preguntó algo que no le respondiste, si le ofreciste opciones o le pediste un dato, si queda un tema abierto o si pasas el chat a una persona. '
            .'Escribe igual tu respuesta (por ejemplo, la despedida) y no le digas que cierras el chat: si vuelve a escribir, se abre solo.',
            self::schema(['reason' => ['type' => 'string', 'description' => 'En una frase, por qué ya cumplió su objetivo']]),
            function (array $in) use ($run): array {
                $run->organize = [...array_values(array_filter($run->organize, fn (array $o) => $o['kind'] !== 'close')),
                    ['kind' => 'close', 'reason' => mb_substr(trim((string) PiiScrubber::scrub((string) ($in['reason'] ?? ''))), 0, 200)]];

                return ['ok' => true, 'next' => 'Se cierra después de tu respuesta. Escríbela como siempre.'];
            });
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private static function schema(array $properties): array
    {
        return ['type' => 'object', 'properties' => (object) $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }
}

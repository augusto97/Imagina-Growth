<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

use App\Domain\Contacts\Models\ContactField;
use App\Domain\Inbox\Models\ChatQuestionSet;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Guarda y borra las preguntas de «Pedir datos» (0.79.0, docs/diseno/acciones-chat-citas-pago.md §3.4). No deja preguntar
 * por documentos, tarjetas ni contraseñas, ni guardar una respuesta en un campo de otro tipo o con datos sensibles.
 */
final class SaveQuestionSet
{
    public const QUESTIONS_MAX = 8;

    public const OPTIONS_MAX = 10;

    public const OPTION_MAX = 60;

    /** Los comandos de las acciones (`ACTION_COMMAND` en `features/inbox/chatActions.ts`): unas preguntas no pueden quitarles el suyo. */
    public const RESERVED = ['agendar', 'pedir-datos', 'cobrar', 'paquete', 'enlace-agenda', 'formulario', 'comprobar', 'caso'];

    /** Un campo del contacto para cada tipo de pregunta; un correo no va a un campo propio (se guarda en el resumen, cifrado). */
    private const FIELD_TYPE = ['text' => 'text', 'number' => 'number', 'date' => 'date', 'choice' => 'enum', 'yes_no' => 'bool'];

    /**
     * Lo que no se pregunta por el chat (`LeadBrief::normalize`: sin acentos ni signos): el documento de la persona, su
     * tarjeta y sus claves. «Documento», «tarjeta» y «clave» solas sí: «¿qué documento necesitas traducir?», «¿pagas con
     * tarjeta?», «¿qué palabras clave te interesan?».
     */
    private const FORBIDDEN = '/\b(?:cedulas?|nit|rut|rfc|curp|dni|ine|rif|pasaportes?|cvv2?|cvc|pin|contrasenas?|passwords?'
        .'|(?:documento|carnet|credencial) de (?:identidad|identificacion)|(?:tu|su) (?:documento(?! de)|identificacion)'
        .'|(?:numeros?|no) de (?:tu |su |el )?(?:documento|identificacion|identidad)'
        .'|(?:numeros?|datos|foto|fotos|codigo|vencimiento) de (?:la |tu |su )?tarjeta|(?<!con )(?:tu|su) tarjeta'
        .'|(?:tu|tus|su|sus|la|las) claves?|codigo de (?:seguridad|verificacion))\b|^(?:tu |su )?(?:c ?c|clave)$/';

    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $data  ya validado por el controlador
     *
     * @throws ValidationException
     */
    public function save(Workspace $workspace, ?ChatQuestionSet $set, array $data, string $userId): ChatQuestionSet
    {
        if (array_key_exists('questions', $data)) {
            $data['questions'] = self::questions(array_values((array) $data['questions']), $set->questions ?? []);
        }
        foreach (['intro', 'outro'] as $text) {
            if (array_key_exists($text, $data)) {
                $data[$text] = trim((string) $data[$text]) !== '' ? trim((string) $data[$text]) : null;
            }
        }
        $new = $set === null;
        $set ??= new ChatQuestionSet(['workspace_id' => $workspace->id, 'created_by' => $userId, 'active' => true]);
        $set->fill($data)->save();
        $this->audit->handle($new ? 'question_set.created' : 'question_set.updated', $set, ['name' => $set->name, 'questions' => count($set->questions), 'active' => $set->active], $workspace->id);

        return $set;
    }

    /** Una acción que ya corre sigue igual: lleva su propia copia de las preguntas. */
    public function delete(Workspace $workspace, ChatQuestionSet $set): void
    {
        $set->delete();
        $this->audit->handle('question_set.deleted', $set, ['name' => $set->name], $workspace->id);
    }

    /**
     * @param  list<array<string, mixed>>  $questions
     * @param  list<array<string, mixed>>  $before
     * @return list<array{id: string, text: string, type: string, options: list<string>, optional: bool, field: string|null}>
     */
    private static function questions(array $questions, array $before): array
    {
        /** @var Collection<string, ContactField> $fields */
        $fields = ContactField::query()->get()->keyBy('key');
        $known = array_column($before, 'id');
        $used = [];
        $errors = [];
        $out = [];
        foreach ($questions as $i => $q) {
            $text = trim((string) $q['text']);
            $type = (string) $q['type'];
            $options = $type === 'choice' ? array_values(array_unique(array_filter(array_map(fn ($o) => trim((string) $o), (array) ($q['options'] ?? [])), fn (string $o) => $o !== ''))) : [];
            if (preg_match(self::FORBIDDEN, LeadBrief::normalize($text)) === 1) {
                $errors["questions.{$i}.text"] = __('Por seguridad no pedimos cédulas, NIT, tarjetas ni contraseñas por el chat. Cambia esa pregunta.');
            }
            if ($type === 'choice' && count($options) < 2) {
                $errors["questions.{$i}.options"] = __('Escribe al menos dos opciones.');
            }
            $key = is_string($q['field'] ?? null) && $q['field'] !== '' ? $q['field'] : null;
            $field = $key !== null ? $fields->get($key) : null;
            $error = match (true) {
                $key === null => null,
                $field === null => __('Ese campo del contacto ya no existe. Elige otro.'),
                $field->is_sensitive => __('Ese campo guarda datos sensibles: no se pide por el chat.'),
                (self::FIELD_TYPE[$type] ?? null) !== $field->type => __('La respuesta no se puede guardar en ese campo: es de otro tipo.'),
                $type === 'choice' && array_diff($options, array_map('strval', (array) $field->options)) !== [] => __('Usa las mismas opciones del campo :field.', ['field' => $field->label]),
                default => null,
            };
            if ($error !== null) {
                $errors["questions.{$i}.field"] = $error;
            }
            // El `id` se conserva al editar: así se sabe que es la misma pregunta. Uno que no es de este juego no vale.
            $id = is_string($q['id'] ?? null) && in_array($q['id'], $known, true) && ! in_array($q['id'], $used, true) ? $q['id'] : null;
            $id ??= 'q'.strtolower(Str::random(10));
            $used[] = $id;
            $out[] = ['id' => $id, 'text' => $text, 'type' => $type, 'options' => $options, 'optional' => (bool) ($q['optional'] ?? false), 'field' => $key];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }
}

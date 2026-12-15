<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Forms\Support;

use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Bookings\Chat\ChatSlots;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Forms\Models\ChatFormSend;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * La respuesta de un formulario de WhatsApp (0.52.0) dentro del chat. Llega en `nfm_reply` con el `flow_token` = el ID
 * público del envío (`cfs_…`): solo cuenta si el envío es de ese espacio de trabajo y de esa persona.
 *
 * - **Agendar**: el horario elegido vuelve como el toque de la agenda de siempre (`ChatBookingIds::book`), así
 *   `ChatBookingReply` agenda con las mismas reglas, revisa que siga libre y confirma. Solo valen los horarios que se le
 *   mostraron (guardados en `data.slots`).
 * - **Cotizar** y **calificar**: quedan como `form:cfs_…` y los atiende `ApplyChatFormReply`.
 *
 * El texto del mensaje es un resumen legible de lo que llenó (lo ven el equipo y la IA en la historia) y `form` guarda las
 * respuestas en el `payload` cifrado del mensaje. Nunca se escribe en el log.
 */
final class ChatFormReplies
{
    public const PREFIX = 'form:';

    /** Lo que se guarda de un campo de texto. */
    private const TEXT_MAX = 600;

    public static function isForm(mixed $payload): bool
    {
        return is_string($payload) && str_starts_with($payload, self::PREFIX);
    }

    /** El ID público del envío de un `form:cfs_…`. */
    public static function sendId(mixed $payload): ?string
    {
        return self::isForm($payload) ? substr((string) $payload, strlen(self::PREFIX)) : null;
    }

    /**
     * @param  array<string, mixed>  $reply  el `response_json` ya leído
     * @return array{text: string, payload: string|null, form: array<string, mixed>|null}
     */
    public static function translate(Workspace $workspace, Contact $contact, array $reply): array
    {
        $token = (string) ($reply['flow_token'] ?? '');
        $send = ChatFormSend::findByPublicId($token);
        if ($send === null || $send->workspace_id !== $workspace->id || $send->contact_id !== $contact->id) {
            return ['text' => '📋 '.__('Formulario enviado'), 'payload' => null, 'form' => null];
        }
        $data = (array) $send->data;
        if ($send->kind === 'booking') {
            $slot = is_scalar($reply['slot'] ?? null) ? (string) $reply['slot'] : '';
            $offered = array_map('strval', (array) ($data['slots'] ?? []));
            $note = self::text($reply['note'] ?? null);
            $start = in_array($slot, $offered, true) && ctype_digit($slot) ? CarbonImmutable::createFromTimestamp((int) $slot) : null;
            $lines = ['📋 '.__('Quiero agendar :service', ['service' => (string) ($data['service'] ?? '')])];
            if ($start !== null) {
                $lines[] = ChatSlots::when($workspace, $start);
            }
            if ($note !== null) {
                $lines[] = __('Comentarios: :note', ['note' => $note]);
            }

            return [
                'text' => implode("\n", $lines),
                'payload' => $start !== null && is_string($data['service_id'] ?? null) ? ChatBookingIds::book($data['service_id'], $start) : null,
                'form' => ['send' => $send->publicId(), 'kind' => 'booking', 'answers' => array_filter(['slot' => $start?->toIso8601String(), 'note' => $note])],
            ];
        }
        $fields = (array) ($data['fields'] ?? []);
        $answers = [];
        $lines = ['📋 '.(string) ($data['title'] ?? __('Formulario'))];
        foreach ($fields as $name => $field) {
            $value = self::value($reply[$name] ?? null);
            if ($value === null) {
                continue;
            }
            $answers[(string) $name] = $value;
            $label = (string) ($field['label'] ?? $field['key'] ?? $name);
            $options = (array) ($field['options'] ?? []);
            $shown = is_array($value) ? implode(', ', array_map(fn ($v) => (string) ($options[$v] ?? $v), $value)) : (string) ($options[$value] ?? $value);
            $lines[] = '• '.$label.': '.$shown;
        }

        return [
            'text' => mb_substr(implode("\n", $lines), 0, 4000),
            'payload' => self::PREFIX.$send->publicId(),
            'form' => ['send' => $send->publicId(), 'kind' => $send->kind, 'answers' => $answers],
        ];
    }

    /** @return string|list<string>|null */
    private static function value(mixed $value): string|array|null
    {
        if (is_array($value)) {
            $list = array_values(array_filter(array_map(fn ($v) => is_scalar($v) ? mb_substr(trim((string) $v), 0, 200) : '', $value), fn ($v) => $v !== ''));

            return $list === [] ? null : array_slice($list, 0, 20);
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return self::text($value);
    }

    private static function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, self::TEXT_MAX);
    }
}

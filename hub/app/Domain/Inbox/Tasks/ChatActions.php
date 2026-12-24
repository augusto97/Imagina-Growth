<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Bookings\Chat\ChatSlots;
use App\Domain\Bookings\Http\BookingServiceController;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Packages\PackageCatalog;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactFieldValues;
use App\Domain\Inbox\Actions\AskIdentity;
use App\Domain\Inbox\Models\ChatQuestionSet;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Forms\Support\ChatForms;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Lo que se puede hacer en un chat con esa persona (0.79.0, `GET inbox/conversations/{id}/actions`; `ChatActions` en
 * features/inbox/types.ts): cada acción con el motivo cuando no se puede, los servicios con su decisión y las preguntas con
 * lo que ya se sabe. No busca horarios: el menú abre al instante. Corre con el espacio de trabajo activo.
 */
final class ChatActions
{
    public function __construct(
        private readonly StartChatTask $start,
        private readonly BookingRules $rules,
        private readonly QuestionsTask $questions,
        private readonly ChatForms $forms,
        private readonly Entitlements $entitlements,
        private readonly PackageCatalog $packages,
    ) {}

    /** @return array<string, mixed> */
    public function for(Workspace $workspace, Conversation $conversation): array
    {
        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $channel = StartChatTask::channelBlock($conversation, $account);
        // «Cobrar», «Vender un paquete» y «Enlace para agendar» los manda una persona: en Messenger e Instagram tiene 7 días, y con
        // otro asistente en el chat puede intentarlo (0.87.0).
        $written = in_array($channel, ['human_agent', 'other_assistant'], true) ? null : $channel;
        $booking = $this->start->blocked($workspace, $conversation, 'booking');
        $questions = $this->start->blocked($workspace, $conversation, 'questions');
        $services = $contact !== null && $this->entitlements->allows($workspace, 'bookings') ? $this->rules->offered($workspace, $contact, 'team', 'chat') : [];
        $actions = [
            self::action('booking', $booking?->reason, $booking?->by),
            self::action('questions', $questions?->reason, $questions?->by),
            self::action('charge', $written ?? (PaymentAccount::preferred() === null ? 'no_payments' : null)),
            // «Cotizar» (0.92.0) se puede también con el chat cerrado: sale con su plantilla o por correo.
            ...($contact !== null ? [self::action('quote', $this->entitlements->allows($workspace, 'services') ? null : 'plan')] : []),
            // Sin paquetes en venta por el chat (0.83.0), la acción no aparece.
            ...($contact !== null && $this->packages->offered($workspace, 'chat') !== [] ? [self::action('package', $written)] : []),
            self::action('access_link', $written ?? (! $this->entitlements->allows($workspace, 'bookings') ? 'plan' : ($services === [] ? 'no_services' : null))),
        ];
        // «Comprobar quién es» (0.90.0): solo en el chat de la web; en los demás canales ya se sabe quién escribe.
        if (AskIdentity::here($account)) {
            $actions[] = self::action('identity', AskIdentity::blocked($workspace, $conversation, $account));
        }
        // Sin formularios de WhatsApp en ese número, la acción no aparece.
        if ($this->forms->accountReady($account)) {
            $actions[] = self::action('form', $this->forms->blocked($conversation, $account) !== null ? 'window_closed' : null);
        }
        // «Abrir un caso» (0.91.0): también si ya no se le puede escribir por aquí. La ventana dice por dónde le llega.
        if ($contact !== null) {
            $actions[] = self::action('case', null);
        }

        return [
            'actions' => $actions,
            'ai' => AgentSettings::current($workspace->id)->enabled,
            'services' => array_map(fn (array $row) => BookingServiceController::forPerson($row['service'], $row['decision'])
                + ['preview' => $contact !== null && $row['decision']->allowed ? self::servicePreview($contact, $row) : null], $services),
            'pick_preview' => $contact !== null ? self::pickPreview($contact, $services) : null,
            'question_sets' => $contact !== null ? $this->sets($conversation, $contact) : [],
            // El mensaje que le va a llegar y el chat donde se prende.
            'identity' => ! AskIdentity::here($account) ? null : [
                'preview' => AskIdentity::text($workspace, $conversation),
                'widget' => ChatIdentity::widget($workspace->id, (string) $account?->external_id)?->publicId(),
            ],
        ];
    }

    /** @return array{key: string, available: bool, reason: string|null, by?: string} */
    private static function action(string $key, ?string $reason, ?string $by = null): array
    {
        return ['key' => $key, 'available' => $reason === null, 'reason' => $reason] + ($by !== null ? ['by' => $by] : []);
    }

    /** @param array{service: BookingService, decision: BookingDecision} $row */
    private static function servicePreview(Contact $contact, array $row): string
    {
        return ChatSlots::intro($row['service'], $row['decision'], ChatSlots::paidHold($contact->id, $row['service']->id, 'team', null));
    }

    /** @param list<array{service: BookingService, decision: BookingDecision}> $services */
    private static function pickPreview(Contact $contact, array $services): ?string
    {
        $free = array_values(array_filter($services, fn (array $row) => $row['decision']->allowed));

        // Con un solo servicio no hay qué elegir: van de una vez sus horarios.
        return count($free) === 1 ? self::servicePreview($contact, $free[0]) : (ChatSlots::services($free)['text'] ?? null);
    }

    /** @return list<array<string, mixed>> */
    private function sets(Conversation $conversation, Contact $contact): array
    {
        $sets = ChatQuestionSet::query()->where('active', true)->orderBy('name')->get();
        $buttons = $sets->isNotEmpty() && $this->start->buttons($conversation);
        $values = (array) ($contact->custom_attributes ?? []);

        return array_values($sets->map(function (ChatQuestionSet $set) use ($buttons, $values): array {
            $known = [];
            foreach ($set->questions as $q) {
                $value = $q['field'] !== null ? ContactFieldValues::display($values[$q['field']] ?? null) : '';
                if ($value !== '') {
                    $known[$q['id']] = $q['type'] === 'date' && strtotime($value) !== false ? CarbonImmutable::parse($value)->format('d/m/Y') : $value;
                }
            }

            // La primera pregunta que sale es la primera que falta: las que ya se saben llegan apagadas.
            return self::present($set) + ['known' => (object) $known, 'preview' => $this->questions->open('', $set, array_keys($known), $buttons)?->text];
        })->all());
    }

    /** @return array<string, mixed> `ChatQuestionSet` en features/inbox/types.ts */
    public static function present(ChatQuestionSet $set): array
    {
        return ['id' => $set->publicId(), 'name' => $set->name, 'shortcut' => $set->shortcut, 'intro' => $set->intro, 'outro' => $set->outro,
            'questions' => $set->questions, 'active' => $set->active];
    }
}

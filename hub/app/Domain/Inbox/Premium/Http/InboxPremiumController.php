<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Premium\Http;

use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Premium\ChatRecap;
use App\Domain\Inbox\Premium\ComposerRewrite;
use App\Domain\Inbox\Premium\ContactFieldSuggestions;
use App\Domain\Inbox\Premium\ContactHighlights;
use App\Domain\Inbox\Premium\ContactRecap;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Premium\UndoConflict;
use App\Domain\Inbox\Premium\UndoInboxAction;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Support\PanelAi;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Bandeja y perfil premium (0.19.0, competencia-experiencia.md §3 #21, #26, #27 y #29; inteligencia.md §6.16):
 * «Mejorar» en el editor, resumen al abrir un chat largo, datos propuestos desde el chat, destacados con su resumen de
 * 3 líneas (en el chat y en el perfil del contacto) y «Deshacer». Los chats con la puerta de siempre (`InboxAccess`) y
 * los contactos con `ContactAccess`.
 */
final class InboxPremiumController
{
    public function __construct(private readonly InboxAccess $access, private readonly CurrentWorkspace $current) {}

    /** POST inbox/conversations/{id}/improve {text, mode: closer|shorter|fix} */
    public function improve(Request $request, string $conversation, ComposerRewrite $rewrite): JsonResponse
    {
        $c = $this->access->open($request, $conversation);
        $data = $request->validate([
            'text' => ['required', 'string', 'max:'.ComposerRewrite::MAX_CHARS],
            'mode' => ['required', Rule::in(ComposerRewrite::MODES)],
        ]);
        try {
            $text = $rewrite->rewrite($c, (string) $data['text'], (string) $data['mode']);
        } catch (AiUnavailable $e) {
            return response()->json(['message' => self::unavailable($e)], 503);
        }
        if ($text === null) {
            return response()->json(['message' => __('La IA no pudo mejorarlo sin cambiar los datos del mensaje. Déjalo como está o ajústalo a mano.')], 422);
        }

        return response()->json(['text' => $text, 'mode' => $data['mode']]);
    }

    /** GET inbox/conversations/{id}/recap: el resumen de dos líneas de un chat largo o retomado */
    public function recap(Request $request, string $conversation, ChatRecap $recap): JsonResponse
    {
        return response()->json($recap->for($this->access->open($request, $conversation)));
    }

    /** GET inbox/conversations/{id}/contact-suggestions */
    public function suggestions(Request $request, string $conversation, ContactFieldSuggestions $fields): JsonResponse
    {
        return response()->json(['data' => $fields->for($this->access->find($request, $conversation))]);
    }

    /** POST inbox/conversations/{id}/contact-suggestions {field, value}: «Guardar» */
    public function applySuggestion(Request $request, string $conversation, ContactFieldSuggestions $fields): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        $data = self::suggestionInput($request);
        try {
            $fields->apply($c, $data['field'], $data['value'], InboxAccess::userId($request));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $fields->for($c)]);
    }

    /** POST inbox/conversations/{id}/contact-suggestions/dismiss {field, value}: «Descartar» */
    public function dismissSuggestion(Request $request, string $conversation, ContactFieldSuggestions $fields): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        $data = self::suggestionInput($request);
        try {
            $fields->dismiss($c, $data['field'], $data['value']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $fields->for($c)]);
    }

    /** GET inbox/conversations/{id}/highlights */
    public function chatHighlights(Request $request, string $conversation): JsonResponse
    {
        return response()->json(ContactHighlights::for($this->chatContact($request, $conversation)));
    }

    /** GET|POST inbox/conversations/{id}/contact-recap (POST = «Regenerar») */
    public function chatContactRecap(Request $request, string $conversation, ContactRecap $recap): JsonResponse
    {
        return $this->contactRecapFor($request, $this->chatContact($request, $conversation), $recap);
    }

    /** GET contacts/{contact}/highlights */
    public function highlights(string $contact): JsonResponse
    {
        return response()->json(ContactHighlights::for(ContactAccess::find($contact)));
    }

    /** GET|POST contacts/{contact}/recap (POST = «Regenerar») */
    public function contactRecap(Request $request, string $contact, ContactRecap $recap): JsonResponse
    {
        return $this->contactRecapFor($request, ContactAccess::find($contact), $recap);
    }

    /** POST inbox/conversations/{id}/undo {kind: status|assignee|ai_mode, expect, restore} */
    public function undo(Request $request, string $conversation, UndoInboxAction $undo, InboxQuery $query): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        $data = $request->validate([
            'kind' => ['required', Rule::in(UndoInboxAction::KINDS)],
            'expect' => ['present', 'nullable', 'string', 'max:40'],
            'restore' => ['present', 'nullable', 'string', 'max:40'],
        ]);
        try {
            $c = $undo->handle($c, (string) $data['kind'], $data['expect'] ?? null, $data['restore'] ?? null, InboxAccess::userId($request));
        } catch (UndoConflict) {
            return response()->json(['message' => __('Otra persona ya cambió este chat: dejamos su cambio.')], 409);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($query->detail($c->refresh()));
    }

    private function contactRecapFor(Request $request, Contact $contact, ContactRecap $recap): JsonResponse
    {
        $regenerate = $request->isMethod('post');
        if ($regenerate && ! ContactRecap::regenerateAllowed($contact)) {
            return response()->json(['message' => __('Ya pediste varias versiones en esta hora. Intenta más tarde.')], 429);
        }

        $workspace = $this->current->get();

        // `ai` (0.84.0): si hay con qué escribirlo, para no ofrecer «Resumir con IA» cuando saldría lo mismo.
        return response()->json($recap->for($workspace, $contact, $regenerate) + ['ai' => ! app(AiAvailability::class)->blocked($workspace->id)]);
    }

    private function chatContact(Request $request, string $conversation): Contact
    {
        $c = $this->access->find($request, $conversation);
        $contact = $c->contact_id !== null ? Contact::query()->find($c->contact_id) : null;
        abort_if($contact === null, 404);

        return $contact;
    }

    /** @return array{field: string, value: string} */
    private static function suggestionInput(Request $request): array
    {
        $data = $request->validate([
            'field' => ['required', Rule::in(ContactFieldSuggestions::FIELDS)],
            'value' => ['required', 'string', 'max:255'],
        ]);

        return ['field' => (string) $data['field'], 'value' => (string) $data['value']];
    }

    private static function unavailable(AiUnavailable $e): string
    {
        return match ($e->reason) {
            'disabled' => __('La IA no está configurada en este espacio de trabajo. Puedes escribirlo a mano.'),
            'budget', 'own_budget' => __('Se alcanzó el tope de gasto en IA de este mes. Puedes seguir a mano.'),
            'busy' => PanelAi::busy(),
            default => __('La IA no respondió. Intenta de nuevo en unos minutos.'),
        };
    }
}

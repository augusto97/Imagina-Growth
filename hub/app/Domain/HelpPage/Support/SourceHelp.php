<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\HelpPage\Actions\PublishHelpItems;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/**
 * «Mostrar en la página de ayuda» al guardar una pregunta o un texto (0.91.0): un solo «Guardar» para las dos cosas. Si va a quedar a la vista con
 * algo que parece interno y nadie ha leído, no se guarda nada y vuelve lo que encontró (422 con `findings`): se corrige, se acepta o no se muestra.
 *
 * @phpstan-import-type Finding from InternalContent
 *
 * @phpstan-type Help array{show: bool, topic: string|null, reviewed: list<string>}
 */
final class SourceHelp
{
    /** @return Help|null null si la pantalla no lo mandó: entonces no cambia */
    public static function read(Request $request): ?array
    {
        $data = $request->validate([
            'help' => ['sometimes', 'nullable', 'array'],
            'help.show' => ['required_with:help', 'boolean'],
            'help.topic' => ['nullable', 'string', 'max:40'],
            'help.reviewed' => ['sometimes', 'array', 'max:2000'],
            'help.reviewed.*' => ['string', 'max:60'],
        ]);
        $help = $data['help'] ?? null;

        return is_array($help) ? ['show' => (bool) $help['show'], 'topic' => isset($help['topic']) ? (string) $help['topic'] : null, 'reviewed' => array_values(array_map(strval(...), (array) ($help['reviewed'] ?? [])))] : null;
    }

    /**
     * Antes de guardar, con el texto como va a quedar.
     *
     * @param  Help|null  $help
     *
     * @throws HttpResponseException
     */
    public static function check(Workspace $workspace, ?array $help, string $title, string $body, ?KnowledgeSource $source = null): void
    {
        if ($help === null || ! $help['show']) {
            return;
        }
        $pending = HelpItems::pending(trim($title), trim($body), OwnContacts::of($workspace), (array) $source?->public_checked, $source !== null && $source->from_chat);
        $unread = array_filter($pending, fn (array $f): bool => ! in_array($f['mark'], $help['reviewed'], true));
        if ($unread !== []) {
            $message = (string) __('Lee lo que encontramos antes de mostrarla: cualquiera la va a poder ver.');
            throw new HttpResponseException(response()->json(['message' => $message, 'errors' => ['help' => [$message]], 'findings' => self::findings($pending)], 422));
        }
    }

    /**
     * Después de guardar.
     *
     * @param  Help|null  $help
     */
    public static function apply(Workspace $workspace, ?array $help, KnowledgeSource $source, ?string $userId): void
    {
        if ($help === null || (! $help['show'] && $source->public_at === null)) {
            return;
        }
        // Sin tema elegido, el que ya tenía o el que parece por lo que dice.
        $change = ['id' => $source->publicId(), 'show' => $help['show'], 'reviewed' => $help['reviewed']] + ($help['topic'] !== null ? ['topic' => $help['topic']] : []);
        app(PublishHelpItems::class)->handle($workspace, [$change], $userId);
        $source->refresh();
    }

    /** @return array{help: array{state: string, topic: string|null, url: string|null}|null} para la fuente que devuelve la API */
    public static function of(Workspace $workspace, KnowledgeSource $source): array
    {
        return ['help' => HelpItems::brief($workspace, [$source])[$source->publicId()] ?? null];
    }

    /**
     * @param  array<int, Finding>  $findings
     * @return list<array{kind: string, why: string, text: string, mark: string}>
     */
    public static function findings(array $findings): array
    {
        return array_values(array_map(fn (array $f): array => ['kind' => $f['kind'], 'why' => InternalContent::label($f['kind']), 'text' => $f['text'], 'mark' => $f['mark']], $findings));
    }
}

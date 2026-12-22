<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Support;

use Illuminate\Support\Facades\DB;

/**
 * El borrador de «Tu agente aprende» (0.81.0): lo que una persona escribió del negocio y todavía no guardó, por persona
 * y espacio de trabajo. No cambia lo que sabe el agente. Cada tema lleva lo que había guardado cuando se escribió
 * (`base`): si otra persona lo guardó después, la pantalla muestra lo guardado y ofrece el borrador en vez de pisarlo.
 */
final class AgentDraft
{
    /** @return array{template: string|null, profile: array<string, array{text: string, base: string|null}>, faq_off: list<string>, answers: list<array{question: string, answer: string}>}|null */
    public static function get(string $workspaceId, string $userId): ?array
    {
        $raw = DB::table('onboarding_user_states')->where('workspace_id', $workspaceId)->where('user_id', $userId)->value('agent_draft');
        $draft = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($draft) ? self::clean($draft) : null;
    }

    /** @param array<string, mixed> $data ya validado */
    public static function put(string $workspaceId, string $userId, array $data): void
    {
        $draft = self::clean($data);
        if ($draft === ['template' => null, 'profile' => [], 'faq_off' => [], 'answers' => []]) {
            self::forget($workspaceId, $userId);

            return;
        }
        DB::table('onboarding_user_states')->upsert(
            [['workspace_id' => $workspaceId, 'user_id' => $userId, 'agent_draft' => json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]],
            ['workspace_id', 'user_id'],
            ['agent_draft', 'updated_at'],
        );
    }

    public static function forget(string $workspaceId, string $userId): void
    {
        DB::table('onboarding_user_states')->where('workspace_id', $workspaceId)->where('user_id', $userId)->whereNotNull('agent_draft')->update(['agent_draft' => null, 'updated_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{template: string|null, profile: array<string, array{text: string, base: string|null}>, faq_off: list<string>, answers: list<array{question: string, answer: string}>}
     */
    private static function clean(array $data): array
    {
        $profile = [];
        foreach ((array) ($data['profile'] ?? []) as $key => $entry) {
            // Un tema vaciado a propósito también es parte del borrador (llega como null: el hub limpia los textos vacíos).
            $profile[(string) $key] = ['text' => (string) ($entry['text'] ?? ''), 'base' => isset($entry['base']) ? (string) $entry['base'] : null];
        }
        $answers = [];
        foreach ((array) ($data['answers'] ?? []) as $row) {
            if (trim((string) ($row['answer'] ?? '')) !== '') {
                $answers[] = ['question' => (string) ($row['question'] ?? ''), 'answer' => (string) $row['answer']];
            }
        }

        return [
            'template' => isset($data['template']) ? (string) $data['template'] : null,
            'profile' => $profile,
            'faq_off' => array_values(array_map(fn ($q) => (string) $q, (array) ($data['faq_off'] ?? []))),
            'answers' => $answers,
        ];
    }
}

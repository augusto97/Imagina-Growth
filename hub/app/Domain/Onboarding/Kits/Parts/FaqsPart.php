<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits\Parts;

use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Onboarding\Kits\KitItem;
use App\Domain\Onboarding\Kits\KitQuestions;
use App\Domain\Onboarding\Kits\KitRun;
use App\Domain\Onboarding\Kits\KitText;

/**
 * Las diez preguntas que más hacen los clientes de ese oficio (0.89.0), en «Lo que sabe».
 *
 * - La biblioteca no tiene borrador: lo que entra, la IA lo usa. Por eso, si el agente ya atiende o la IA responde comentarios, quedan
 *   en «Por revisar» con la respuesta propuesta, y entran cuando una persona las aprueba.
 * - Una respuesta que lleva un dato espera a tenerlo; una sin respuesta en el archivo solo la puede dar el dueño y queda preguntada.
 */
final class FaqsPart extends KitPart
{
    public function __construct(private readonly SaveKnowledgeSource $sources, private readonly KnowledgeLimits $limits, private readonly KitQuestions $questions) {}

    public function key(): string
    {
        return 'faqs';
    }

    public function module(): string
    {
        return 'ai_agent';
    }

    public function notice(KitRun $run): ?string
    {
        return self::live() ? (string) __('kits.notices.faqs_live') : null;
    }

    public function items(KitRun $run): array
    {
        return array_map(fn (array $row): KitItem => $row['item'], $this->plan($run));
    }

    public function apply(KitRun $run): array
    {
        $live = self::live();
        $out = [];
        foreach ($this->plan($run) as ['item' => $item, 'faq' => $faq, 'source' => $source, 'question' => $question]) {
            $answer = $faq['answer'] !== null ? $run->text($faq['answer']) : null;
            if ($item->state === KitItem::ASK) {
                $this->questions->ask($run, $this->key(), $item->key, $faq['question'], 'unknown', 'faq', $faq['hint']);
            } elseif ($item->state === KitItem::NEW && $live) {
                $this->questions->ask($run, $this->key(), $item->key, $faq['question'], 'confirm', 'faq', __('kits.why.confirm'), $answer);
            } elseif ($item->state === KitItem::NEW) {
                $this->note($run, $item->key, $this->sources->create($run->workspace, 'faq', ['question' => $faq['question'], 'body' => $answer], null, $run->userId));
            } elseif ($item->state === KitItem::UPDATE && $source !== null) {
                $this->note($run, $item->key, $this->sources->update($source, ['body' => $answer], null));
            } elseif ($item->state === KitItem::UPDATE && $question !== null) {
                $question->forceFill(['proposed_answer' => $answer])->save();
            } elseif ($item->state === KitItem::WAITING && $source !== null) {
                // Borraron el dato que llevaba: diría algo que ya no es cierto.
                $this->sources->delete($source);
                $run->ledger->forget($this->key(), $item->key);
            } elseif ($item->state === KitItem::WAITING && $question !== null && $this->questions->withdraw($question->id)) {
                $run->ledger->forget($this->key(), $item->key);
            }
            $out[] = $item;
        }

        return $out;
    }

    public function undo(KitRun $run, array $entries): array
    {
        $kept = [];
        foreach ($entries as $entry) {
            if ($entry['type'] === 'question') {
                // Respondida, la respuesta es del dueño y se queda.
                $this->questions->withdraw((string) $entry['id']);

                continue;
            }
            $source = KnowledgeSource::query()->find($entry['id']);
            if ($source !== null && self::hash($source) === $entry['hash']) {
                $this->sources->delete($source);
            } elseif ($source !== null) {
                $kept[] = (string) $source->question;
            }
        }

        return $kept;
    }

    /**
     * ¿La IA ya le responde a alguien con lo que hay en la biblioteca? El agente prendido (aunque hoy solo atienda los chats que
     * elija una persona) o la IA de los comentarios.
     */
    private static function live(): bool
    {
        if (AgentSettings::query()->where('enabled', true)->exists()) {
            return true;
        }
        $accounts = ChannelAccount::query()->whereIn('provider', CommentAi::PROVIDERS)->whereIn('status', ChannelAccount::CONNECTED)->get();

        return $accounts->contains(fn (ChannelAccount $a): bool => ($settings = CommentAi::of($a))['enabled'] && CommentAi::hasWork($settings));
    }

    /** @return list<array{item: KitItem, faq: array{question: string, answer: string|null, hint: string|null}, source: KnowledgeSource|null, question: AgentQuestion|null}> */
    private function plan(KitRun $run): array
    {
        $sources = KnowledgeSource::query()->where('kind', 'faq')->get()->keyBy('id');
        $byName = $sources->keyBy(fn (KnowledgeSource $s): string => KitText::name((string) $s->question));
        $questions = AgentQuestion::query()->whereIn('question_hash', array_map(fn (array $f): string => AgentLessons::hash($f['question']), $run->kit->faqs))->get();
        $byHash = $questions->keyBy('question_hash');
        $left = $this->limits->maxSources($run->workspace) - KnowledgeSource::query()->count();
        $out = [];
        foreach ($run->kit->faqs as $faq) {
            $key = substr(sha1(KitText::name($faq['question'])), 0, 12);
            $entry = $run->ledger->find($this->key(), $key);
            $source = $entry !== null && $entry['type'] !== 'question' ? $sources->get((string) $entry['id']) : null;
            $asked = $byHash->get(AgentLessons::hash($faq['question']));
            $needs = $faq['answer'] !== null ? KitText::blanksIn($faq['answer']) : [];
            $missing = $run->missing($needs) !== [];
            $answer = $faq['answer'] !== null ? $run->text($faq['answer']) : null;
            $intact = $source !== null && $needs !== [] && self::hash($source) === $entry['hash'];
            $state = match (true) {
                $source !== null => match (true) {
                    ! $intact || (! $missing && $source->body === $answer) => KitItem::HAVE,
                    $missing => KitItem::WAITING,
                    default => KitItem::UPDATE,
                },
                // Está en «Por revisar»: por responder, por aprobar, ya respondida o descartada.
                $asked !== null => match (true) {
                    $asked->status === 'answered' => KitItem::HAVE,
                    $asked->status !== 'pending' => KitItem::GONE,
                    $entry === null || $faq['answer'] === null => KitItem::ASKED,
                    $missing => KitItem::WAITING,
                    default => $asked->proposed_answer === $answer ? KitItem::ASKED : KitItem::UPDATE,
                },
                $entry !== null => KitItem::GONE,
                $byName->has(KitText::name($faq['question'])) => KitItem::HAVE,
                $faq['answer'] === null => KitItem::ASK,
                $missing => KitItem::WAITING,
                $left <= 0 => KitItem::FULL,
                default => KitItem::NEW,
            };
            $left -= $state === KitItem::NEW ? 1 : 0;
            $out[] = [
                'item' => new KitItem($key, $faq['question'], $state, self::detail(['' => $faq['answer'], __('kits.detail.hint') => $faq['answer'] === null ? $faq['hint'] : null]), $needs,
                    $state === KitItem::FULL ? (string) __('kits.full.faqs', ['max' => $this->limits->maxSources($run->workspace)]) : null),
                'faq' => $faq, 'source' => $intact ? $source : null, 'question' => $entry !== null && $asked?->status === 'pending' ? $asked : null,
            ];
        }

        return $out;
    }

    private function note(KitRun $run, string $key, KnowledgeSource $source): void
    {
        $run->ledger->put($this->key(), $key, $this->key(), $source->id, self::hash($source));
    }

    private static function hash(KnowledgeSource $source): string
    {
        return KitText::hash([$source->question, $source->body]);
    }
}

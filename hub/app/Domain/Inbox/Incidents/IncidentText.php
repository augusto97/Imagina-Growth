<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Says\SaidText;
use App\Domain\Inbox\Says\Worth;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Messaging\Models\Message;

/** Lo que escribió un grupo, para ponerle nombre (0.93.0): unas muestras sin datos de nadie y las palabras como las escribe la gente. No se guarda. */
final class IncidentText
{
    /** Un mensaje en palabras: hasta cuántas letras se miran. */
    private const CHARS = 600;

    private const LABELS = 4;

    /**
     * @param  list<Writer>  $writers
     * @param  list<string>  $words  lo que tienen en común
     * @return array{samples: list<string>, labels: list<string>, campaign: string|null} `campaign`: el nombre de la que contestan, si es por ella
     */
    public static function of(array $writers, array $words): array
    {
        $samples = array_slice($writers, 0, AskIncidentName::SAMPLES);
        $texts = [];
        $messages = Message::query()->whereIn('id', array_merge([], ...array_map(fn (Writer $w): array => array_slice($w->messages, -3), $writers)))->get(['id', 'workspace_id', 'direction', 'payload'])->keyBy('id');
        $contacts = Contact::query()->whereIn('id', array_map(fn (Writer $w): string => $w->contact, $samples))->get()->keyBy('id');
        $forms = [];
        foreach ($writers as $i => $writer) {
            $said = [];
            foreach (array_slice($writer->messages, -3) as $id) {
                $message = $messages->get($id);
                $text = $message !== null ? mb_substr(SaidText::of($message), 0, self::CHARS) : '';
                if (Worth::says($text)) {
                    $said[] = $text;
                }
            }
            if ($i < count($samples) && $said !== []) {
                $texts[] = UntrustedText::said(PiiScrubber::chat(implode(' / ', $said), $contacts->get($writer->contact)), 220);
            }
            foreach (self::forms(implode(' ', $said), $words) as $word => $form) {
                $forms[$word][$form] = ($forms[$word][$form] ?? 0) + 1;
            }
        }
        $campaign = null;
        foreach ($words as $word) {
            $campaign ??= str_starts_with($word, IncidentWords::CAMPAIGN) ? Campaign::query()->whereKey(substr($word, 1))->value('name') : null;
        }
        $labels = $campaign !== null ? [(string) __('la campaña «:name»', ['name' => $campaign])] : [];
        foreach ($words as $word) {
            if (isset($forms[$word])) {
                arsort($forms[$word]);
                $labels[] = (string) array_key_first($forms[$word]);
            }
        }

        return ['samples' => $texts, 'labels' => array_slice(array_values(array_unique($labels)), 0, self::LABELS), 'campaign' => $campaign];
    }

    /**
     * Cómo escribió esas palabras: `$cupon` → «cupón».
     *
     * @param  list<string>  $words
     * @return array<string, string>
     */
    private static function forms(string $text, array $words): array
    {
        $out = [];
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $found);
        foreach (array_unique($found[0]) as $form) {
            foreach (IncidentWords::of($form, in_array(IncidentWords::FAILS, $words, true)) as $word) {
                if (in_array($word, $words, true) && $word !== IncidentWords::FAILS) {
                    $out[$word] ??= mb_strtolower($form);
                }
            }
        }

        return $out;
    }
}

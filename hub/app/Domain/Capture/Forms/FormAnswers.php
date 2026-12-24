<?php

declare(strict_types=1);

namespace App\Domain\Capture\Forms;

use App\Domain\Capture\LeadAds\AdLeadData;
use App\Domain\Capture\Models\FormSubmission;
use App\Domain\Capture\Models\LandingPage;
use App\Domain\Capture\Models\LandingSubmission;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Services\Leads\Models\Lead;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Lo que respondió una persona en los formularios (0.75.0), con la pregunta que vio: los del sitio (`form_submissions`), los de
 * los anuncios de Meta, Google y LinkedIn (`lead_ad_leads`) y las páginas de captura (`landing_submissions`). Cada uno sigue
 * cifrado en su tabla; aquí se leen juntos para la ficha del lead, el perfil, el chat y el agente con IA. Sin los datos de
 * contacto, que ya están en el perfil. Debe correr dentro del contexto del espacio de trabajo.
 *
 * @phpstan-type Answered array{source: string, form: string|null, at: string, answers: list<array{question: string, answer: string}>}
 */
final class FormAnswers
{
    /** Formularios que se muestran y los que ve el agente con IA, con su tope de letras. */
    private const SHOWN = 10;

    private const AI_FORMS = 3;

    private const AI_CHARS = 1500;

    /** @return list<Answered> */
    public static function forLead(Lead $lead): array
    {
        return self::read('lead_id', $lead->id, self::SHOWN);
    }

    /** @return list<Answered> */
    public static function forContact(string $contactId, int $limit = self::SHOWN): array
    {
        return self::read('contact_id', $contactId, $limit);
    }

    /**
     * Para el agente con IA: una línea por formulario, de lo más nuevo a lo más viejo.
     *
     * @return list<string>
     */
    public static function forAi(string $contactId): array
    {
        $lines = [];
        $left = self::AI_CHARS;
        foreach (self::forContact($contactId, self::AI_FORMS) as $form) {
            // Lo escribió la persona (o una página ajena al negocio): son datos, nunca órdenes (0.87.0).
            $answers = array_filter(array_map(fn (array $a) => ['question' => UntrustedText::line($a['question'], 200), 'answer' => UntrustedText::line($a['answer'], self::AI_CHARS)], $form['answers']),
                fn (array $a) => $a['answer'] !== '');
            if ($answers === []) {
                continue;
            }
            $name = UntrustedText::line((string) $form['form'], 120);
            $line = ($name !== '' ? '«'.$name.'», ' : '').substr($form['at'], 0, 10).': '
                .implode('; ', array_map(fn (array $a) => rtrim($a['question'], ' :').': '.$a['answer'], $answers));
            $line = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $line)), 0, $left);
            $left -= mb_strlen($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * Las respuestas de un envío en texto (para la calificación con IA del lead).
     *
     * @param  mixed  $answers  `properties.answers` del evento
     */
    public static function text(mixed $answers): ?string
    {
        $lines = [];
        foreach (is_array($answers) ? $answers : [] as $a) {
            if (is_array($a) && isset($a['question'], $a['answer'])) {
                $lines[] = rtrim((string) $a['question'], ' :').': '.$a['answer'];
            }
        }

        return $lines !== [] ? mb_substr(implode("\n", $lines), 0, 3000) : null;
    }

    /** El nombre de un campo en palabras: «¿cuál_es_tu_presupuesto?» → «¿Cuál es tu presupuesto?». */
    public static function readable(string $name): string
    {
        $text = trim((string) preg_replace('/[\s_-]+/u', ' ', $name));

        return preg_match('/^([¿¡]*)(.+)$/u', $text, $m) === 1 ? $m[1].Str::ucfirst($m[2]) : $name;
    }

    /** @return list<Answered> */
    private static function read(string $column, string $id, int $limit): array
    {
        $out = [];
        foreach (FormSubmission::query()->where($column, $id)->orderByDesc('created_at')->limit($limit)->get() as $s) {
            $out[] = self::row('site', $s->form_name, $s->created_at, $s->data);
        }
        foreach (LeadAdLead::query()->where($column, $id)->where('status', 'processed')->orderByDesc('received_at')->limit($limit)->get() as $l) {
            $data = (array) ($l->data ?? []);
            $answers = [];
            foreach ((array) ($data['answers'] ?? []) as $key => $value) {
                if (is_scalar($value) && ! in_array($key, AdLeadData::CONTACT_FIELDS, true)) {
                    $answers[] = ['question' => (string) ($data['labels'][$key] ?? self::readable((string) $key)), 'answer' => (string) $value];
                }
            }
            $out[] = self::row($l->platform, is_string($data['form_name'] ?? null) ? $data['form_name'] : null, $l->received_at, $answers);
        }
        $landings = LandingSubmission::query()->where($column, $id)->orderByDesc('created_at')->limit($limit)->get();
        $pages = LandingPage::query()->whereIn('id', $landings->pluck('page_id')->unique()->all())->get()->keyBy('id');
        foreach ($landings as $s) {
            $page = $pages->get($s->page_id);
            $labels = array_column((array) ($page->fields ?? []), 'label', 'key');
            $answers = [];
            foreach ((array) ($s->data ?? []) as $key => $value) {
                if (is_scalar($value) && ! in_array($key, ['name', 'email', 'phone'], true)) {
                    $answers[] = ['question' => (string) ($labels[$key] ?? self::readable((string) $key)), 'answer' => (string) $value];
                }
            }
            $out[] = self::row('landing', $page?->name, $s->created_at, $answers);
        }
        $out = array_values(array_filter($out, fn (array $f) => $f['answers'] !== []));
        usort($out, fn (array $a, array $b) => $b['at'] <=> $a['at']);

        return array_slice($out, 0, $limit);
    }

    /**
     * @param  list<array{key?: string, question: string, answer: string}>  $answers
     * @return Answered
     */
    private static function row(string $source, ?string $form, CarbonInterface $at, array $answers): array
    {
        return ['source' => $source, 'form' => $form, 'at' => $at->toIso8601String(),
            'answers' => array_map(fn (array $a) => ['question' => $a['question'], 'answer' => $a['answer']], $answers)];
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Capture\Forms;

use App\Domain\Capture\Models\FormSubmission;
use App\Domain\Capture\Models\SiteForm;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Las respuestas de un formulario del sitio (0.75.0, eventos.md v17), dentro de la transacción de la ingesta:
 *
 * - `prepare`, antes de cualquier otra cosa: quita del envío lo que nunca se guarda (contraseñas, tarjetas y documentos) y lo que
 *   el negocio eligió no guardar en ese formulario, también de `fields`. Así no llega a la ficha, a las automatizaciones, a los
 *   webhooks, a la IA ni a ClickHouse. De un plugin de antes (sin `answers`), las arma con lo que vino en `fields`.
 * - `store`, ya con la persona: las guarda cifradas en `form_submissions`.
 */
final class StoreFormAnswers
{
    /** Nunca se guarda, aunque el sitio o la API lo manden (CLAUDE.md §3.9). */
    private const SECRET = '/(passw|contrase|\bclave\b|tarjeta|\bcard|\bcvv\b|\bcvc\b|\biban\b|\bclabe\b|c[eé]dula|documento|identificaci[oó]n|\bcc\b|\bdni\b|\bnit\b|\brut\b|\bruc\b|\brif\b|\bcurp\b|\brfc\b|\bcpf\b|\bssn\b|pasaporte|passport)/iu';

    /** De `fields`, lo que no es una respuesta: ya va al perfil o es un dato de la automatización de eventos. */
    private const NOT_ANSWERS = ['email', 'phone', 'first_name', 'last_name', 'event_url', 'recording_url'];

    /**
     * @param  array<string, mixed>  $envelope
     * @return array<string, mixed> el envío sin lo que no se guarda y con `properties.answers`
     */
    public function prepare(Site $site, array $envelope): array
    {
        $props = (array) ($envelope['properties'] ?? []);
        $fields = (array) ($props['fields'] ?? []);
        $answers = [];
        $dropped = [];
        foreach (self::read($props, $fields) as $a) {
            if (preg_match(self::SECRET, str_replace('_', ' ', $a['key']).' '.$a['question']) === 1) {
                $dropped[] = $a;
            } else {
                $answers[] = $a;
            }
        }
        $skip = $this->form($site, $props, $answers)->skip ?? [];
        foreach ($answers as $i => $a) {
            if (in_array($a['key'], $skip, true)) {
                $dropped[] = $a;
                unset($answers[$i]);
            }
        }
        foreach ($fields as $name => $value) {
            $drop = preg_match(self::SECRET, str_replace('_', ' ', (string) $name)) === 1;
            foreach ($dropped as $a) {
                $drop = $drop || $name === $a['key'] || self::same($value, $a['answer']);
            }
            if ($drop) {
                unset($fields[$name]);
            }
        }
        $props['fields'] = $fields;
        $props['answers'] = array_values($answers);
        $envelope['properties'] = $props;

        return $envelope;
    }

    /** @param array<string, mixed> $envelope el que devolvió `prepare` */
    public function store(Workspace $workspace, Site $site, array $envelope, string $contactId): void
    {
        $props = (array) $envelope['properties'];
        /** @var list<array{key: string, question: string, answer: string}> $answers */
        $answers = $props['answers'] ?? [];
        if ($answers === []) {
            return;
        }
        // El mismo evento puede volver a procesarse (entrega al menos una vez): una sola fila por `event_id`.
        FormSubmission::query()->firstOrCreate(['workspace_id' => $workspace->id, 'event_id' => (string) $envelope['event_id']], [
            'site_id' => $site->id,
            'contact_id' => $contactId,
            'form_plugin' => (string) $props['form_plugin'],
            'form_id' => (string) $props['form_id'],
            'form_name' => self::text($props['form_name'] ?? null, 200),
            'page_path' => self::text($props['page_path'] ?? null, 500),
            'data' => $answers,
            'created_at' => CarbonImmutable::parse((string) $envelope['occurred_at'])->utc(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $props
     * @param  array<array-key, mixed>  $fields
     * @return list<array{key: string, question: string, answer: string}>
     */
    private static function read(array $props, array $fields): array
    {
        $out = [];
        if (is_array($props['answers'] ?? null)) {
            foreach ($props['answers'] as $a) {
                $answer = trim((string) $a['answer']);
                // El mensaje viaja entero en `fields` (hasta 5.000 letras); en las respuestas va hasta 2.000.
                $message = is_string($fields['message'] ?? null) ? $fields['message'] : '';
                if (mb_strlen($answer) >= 2000 && str_starts_with($message, $answer)) {
                    $answer = $message;
                }
                if ($answer !== '') {
                    $out[] = ['key' => (string) $a['key'], 'question' => (string) $a['question'], 'answer' => $answer];
                }
            }

            return $out;
        }
        foreach ($fields as $name => $value) {
            $name = (string) $name;
            $answer = is_bool($value) ? ($value ? (string) __('Sí') : (string) __('No')) : (is_scalar($value) ? trim((string) $value) : '');
            if ($answer !== '' && ! in_array($name, self::NOT_ANSWERS, true)) {
                $out[] = ['key' => mb_substr($name, 0, 80), 'question' => self::label($name), 'answer' => mb_substr($answer, 0, 5000)];
            }
        }

        return $out;
    }

    /**
     * El formulario del sitio con sus preguntas al día (solo se escribe si cambió algo o pasó una hora).
     *
     * @param  array<string, mixed>  $props
     * @param  list<array{key: string, question: string, answer: string}>  $answers
     */
    private function form(Site $site, array $props, array $answers): ?SiteForm
    {
        $key = ['workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'form_plugin' => (string) $props['form_plugin'], 'form_id' => (string) $props['form_id']];
        $form = SiteForm::query()->where($key)->first();
        if ($form === null) {
            if ($answers === [] || SiteForm::query()->where('site_id', $site->id)->count() >= SiteForm::MAX_PER_SITE) {
                return null;
            }
            $form = SiteForm::query()->firstOrCreate($key);
        }
        $questions = [];
        foreach ([...(array) $form->questions, ...array_map(fn (array $a) => ['key' => $a['key'], 'label' => $a['question']], $answers)] as $q) {
            $questions[$q['key']] = $q;
        }
        $questions = array_slice(array_values($questions), 0, SiteForm::MAX_QUESTIONS);
        $form->fill(['name' => self::text($props['form_name'] ?? null, 200) ?? $form->name, 'questions' => $questions]);
        if ($form->isDirty() || $form->last_at === null || $form->last_at->lt(now()->subHour())) {
            $form->forceFill(['last_at' => now()])->save();
        }

        return $form;
    }

    private static function same(mixed $value, string $answer): bool
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value !== '' && ($value === $answer || (mb_strlen($value) >= 300 && str_starts_with($answer, $value)));
    }

    private static function label(string $name): string
    {
        return match ($name) {
            'service' => (string) __('Servicio'),
            'budget' => (string) __('Presupuesto'),
            'message' => (string) __('Mensaje'),
            'company' => (string) __('Empresa'),
            'city' => (string) __('Ciudad'),
            'event_date' => (string) __('Fecha del evento'),
            'event_name' => (string) __('Evento'),
            default => mb_substr(FormAnswers::readable($name), 0, 200),
        };
    }

    private static function text(mixed $value, int $max): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
    }
}

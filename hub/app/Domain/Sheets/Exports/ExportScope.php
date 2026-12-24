<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Qué se guarda: el tema, desde cuándo, de cuál embudo o de cuál formulario. Lo mismo para una hoja que existe y para la vista previa. */
final class ExportScope
{
    /**
     * @param  string|null  $form  de qué clase es el formulario: `ExportSubjects::FORMS`
     * @param  string|null  $formId  el formulario (o, en los anuncios, la cuenta de donde llegan)
     * @param  string|null  $formKey  en los anuncios, el número del formulario en Meta, Google o LinkedIn
     */
    public function __construct(
        public readonly Workspace $workspace,
        public readonly string $subject,
        public readonly CarbonImmutable $since,
        public readonly ?string $pipelineId = null,
        public readonly ?string $form = null,
        public readonly ?string $formId = null,
        public readonly ?string $formKey = null,
    ) {}

    public static function of(SheetLink $link, Workspace $workspace): self
    {
        $options = (array) $link->options;
        $text = fn (string $key): ?string => is_string($options[$key] ?? null) && $options[$key] !== '' ? $options[$key] : null;

        return new self($workspace, (string) $link->subject, CarbonImmutable::parse($link->since ?? $link->created_at ?? now()), $text('pipeline_id'), $text('form'), $link->subject_id, $text('form_key'));
    }

    /** Lo mismo, desde otra fecha. */
    public function from(CarbonImmutable $since): self
    {
        return new self($this->workspace, $this->subject, $since, $this->pipelineId, $this->form, $this->formId, $this->formKey);
    }

    public function timezone(): string
    {
        return $this->workspace->timezone ?: 'America/Bogota';
    }

    public function currency(): string
    {
        return strtoupper((string) ($this->workspace->currency ?: 'COP'));
    }

    /** ¿Es de esta fecha en adelante? */
    public function reaches(?CarbonInterface $at): bool
    {
        return $at !== null && $at->greaterThanOrEqualTo($this->since);
    }

    public function url(string $path): string
    {
        return rtrim((string) config('app.url'), '/').'/w/'.$this->workspace->publicId().'/'.$path;
    }
}

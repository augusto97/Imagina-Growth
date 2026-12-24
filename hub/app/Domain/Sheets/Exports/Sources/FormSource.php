<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports\Sources;

use App\Domain\Capture\Forms\FormAnswers;
use App\Domain\Capture\LeadAds\AdLeadData;
use App\Domain\Capture\Models\FormSubmission;
use App\Domain\Capture\Models\LandingPage;
use App\Domain\Capture\Models\LandingSubmission;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\SiteForm;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Models\WidgetCapture;
use App\Domain\Sheets\Exports\ExportColumn;
use App\Domain\Sheets\Exports\ExportRecord;
use App\Domain\Sheets\Exports\ExportScope;
use App\Domain\Sheets\Exports\ExportSubjects;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lo que responde la gente en un formulario: uno del sitio, una página de captura, una ventana o un formulario de anuncios. Cada pregunta es
 * una columna, con el texto que vio la persona. El nombre, el teléfono y el correo salen de su ficha.
 */
final class FormSource extends ExportSource
{
    private const QUESTION = 'q:';

    /** Las que ya van en las columnas de la persona. */
    private const CONTACT_FIELDS = ['name', 'email', 'phone'];

    /** Preguntas que vienen elegidas: más allá, la hoja no se lee. */
    private const CHOSEN = 15;

    /** Hasta cuántas preguntas se agregan solas. */
    public const GROWS_TO = 30;

    public function columns(ExportScope $scope): array
    {
        $questions = [];
        foreach ($this->questions($scope) as $key => $label) {
            $questions[] = new ExportColumn(self::QUESTION.$key, mb_substr(trim((string) preg_replace('/\s+/u', ' ', $label)), 0, 80) ?: (string) $key, 'text', count($questions) < self::CHOSEN);
        }

        return [
            self::column('created_at', 'datetime', true, title: 'arrived_at'),
            ...array_values(self::personColumns()),
            ...$questions,
            ...match ($scope->form) {
                'site' => [self::column('page')],
                'widget' => [self::column('coupon', 'text', true), self::column('prize')],
                'ad' => [self::column('campaign', 'text', true), self::column('ad')],
                default => [],
            },
            self::column('url'),
        ];
    }

    public function asked(ExportScope $scope): array
    {
        return array_map(fn (int|string $key): string => self::QUESTION.$key, array_keys($this->questions($scope)));
    }

    public function values(ExportScope $scope, array $ids): array
    {
        return match ($scope->form) {
            'site' => $this->site($scope, $ids['submission'] ?? []),
            'landing' => $this->landing($scope, $ids['landing'] ?? []),
            'widget' => $this->widget($scope, $ids['widget'] ?? []),
            'ad' => $this->ad($scope, $ids['ad'] ?? []),
            default => [],
        };
    }

    protected function parts(ExportScope $scope): array
    {
        [$query, $at] = match ($scope->form) {
            'site' => [$this->sameForm($scope, DB::table('form_submissions')), 'created_at'],
            'landing' => [DB::table('landing_submissions')->where('page_id', $scope->formId), 'created_at'],
            'widget' => [DB::table('widget_captures')->where('widget_id', $scope->formId), 'captured_at'],
            'ad' => [DB::table('lead_ad_leads')->where('source_id', $scope->formId)->where('form_id', $scope->formKey)->where('status', 'processed')->where('is_test', false), 'received_at'],
            default => [null, 'created_at'],
        };

        return $query === null ? [] : [['record' => ExportSubjects::FORMS[(string) $scope->form], 'query' => $query->where('workspace_id', $scope->workspace->id), 'id' => 'id', 'at' => $at, 'contact' => 'contact_id']];
    }

    /** Un formulario del sitio se reconoce por su sitio, su plugin y su número: sus respuestas no guardan el id del nuestro. */
    private function sameForm(ExportScope $scope, Builder $query): Builder
    {
        $form = SiteForm::query()->find($scope->formId);

        return $form === null ? $query->whereRaw('1 = 0') : $query->where('site_id', $form->site_id)->where('form_plugin', $form->form_plugin)->where('form_id', $form->form_id);
    }

    /** @return array<string, string> clave => lo que pregunta */
    private function questions(ExportScope $scope): array
    {
        $out = [];
        if ($scope->form === 'site') {
            $form = SiteForm::query()->find($scope->formId);
            foreach ((array) ($form->questions ?? []) as $q) {
                if (! in_array($q['key'], (array) ($form->skip ?? []), true)) {
                    $out[$q['key']] = $q['label'];
                }
            }
        } elseif ($scope->form === 'landing') {
            foreach ((array) (LandingPage::query()->find($scope->formId)->fields ?? []) as $field) {
                if (! in_array($field['key'] ?? '', self::CONTACT_FIELDS, true)) {
                    $out[(string) $field['key']] = (string) ($field['label'] ?? $field['key']);
                }
            }
        } elseif ($scope->form === 'widget') {
            foreach ((array) (OnsiteWidget::query()->with('quiz')->find($scope->formId)->quiz->questions ?? []) as $q) {
                $out[(string) $q['id']] = (string) ($q['text'] ?? $q['id']);
            }
        } elseif ($scope->form === 'ad') {
            // Meta y Google no dan la lista sin llamarlos: sale de lo que ya respondieron.
            foreach (LeadAdLead::query()->where('source_id', $scope->formId)->where('form_id', $scope->formKey)->where('status', 'processed')->orderByDesc('received_at')->limit(30)->get(['id', 'data']) as $lead) {
                $data = (array) $lead->data;
                foreach (array_keys((array) ($data['answers'] ?? [])) as $key) {
                    if (! in_array($key, AdLeadData::CONTACT_FIELDS, true)) {
                        $out[(string) $key] ??= (string) ($data['labels'][$key] ?? FormAnswers::readable((string) $key));
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, ExportRecord>
     */
    private function site(ExportScope $scope, array $ids): array
    {
        $rows = FormSubmission::query()->whereIn('id', $ids)->get();
        $people = self::people($rows->pluck('contact_id'));
        $out = [];
        foreach ($rows as $row) {
            $answers = [];
            foreach ($row->data as $a) {
                $answers[self::QUESTION.$a['key']] = $a['answer'];
            }
            $out[$row->id] = new ExportRecord([
                'created_at' => self::time($scope, $row->created_at), ...self::person($people[$row->contact_id] ?? null), ...$answers,
                'page' => $row->page_path, 'url' => $scope->url('contactos/ct_'.$row->contact_id),
            ], $row->contact_id, $scope->reaches($row->created_at));
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, ExportRecord>
     */
    private function landing(ExportScope $scope, array $ids): array
    {
        $rows = LandingSubmission::query()->whereIn('id', $ids)->get();
        $people = self::people($rows->pluck('contact_id'));
        $out = [];
        foreach ($rows as $row) {
            $said = (array) $row->data;
            $person = self::person($people[(string) $row->contact_id] ?? null);
            foreach (self::CONTACT_FIELDS as $field) {
                $person[$field] ??= is_scalar($said[$field] ?? null) ? (string) $said[$field] : null;
            }
            $out[$row->id] = new ExportRecord([
                'created_at' => self::time($scope, $row->created_at), ...$person, ...self::answers($said),
                'url' => $row->contact_id !== null ? $scope->url('contactos/ct_'.$row->contact_id) : null,
            ], $row->contact_id, $scope->reaches($row->created_at));
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return array<array-key, ExportRecord>
     */
    private function widget(ExportScope $scope, array $ids): array
    {
        $rows = WidgetCapture::query()->whereIn('id', $ids)->get();
        $people = self::people($rows->pluck('contact_id'));
        $widget = OnsiteWidget::query()->with('quiz')->find($scope->formId);
        $prizes = array_column((array) ($widget->coupon_config['prizes'] ?? []), 'label', 'key');
        $options = [];
        foreach ((array) ($widget->quiz->questions ?? []) as $q) {
            $options[(string) $q['id']] = array_column((array) ($q['options'] ?? []), 'label', 'key');
        }
        // El que la tienda todavía está creando o no pudo crear no tiene código que mostrar.
        $coupons = DB::table('coupons_issued')->where('workspace_id', $scope->workspace->id)->whereIn('id', $rows->pluck('coupon_id')->filter()->all())
            ->whereNotIn('status', ['pending', 'failed'])->pluck('code', 'id')->all();
        $out = [];
        foreach ($rows as $row) {
            $answers = [];
            foreach ((array) $row->answers as $key => $value) {
                $answers[self::QUESTION.$key] = (string) ($options[$key][$value] ?? $value);
            }
            $out[$row->id] = new ExportRecord([
                'created_at' => self::time($scope, $row->captured_at), ...self::person($people[$row->contact_id] ?? null), ...$answers,
                'coupon' => $coupons[(string) $row->coupon_id] ?? null, 'prize' => $prizes[(string) $row->prize] ?? $row->prize,
                'url' => $scope->url('contactos/ct_'.$row->contact_id),
            ], $row->contact_id, $scope->reaches($row->captured_at));
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, ExportRecord>
     */
    private function ad(ExportScope $scope, array $ids): array
    {
        $rows = LeadAdLead::query()->whereIn('id', $ids)->get();
        $people = self::people($rows->pluck('contact_id'));
        $out = [];
        foreach ($rows as $row) {
            $data = (array) $row->data;
            $out[$row->id] = new ExportRecord([
                'created_at' => self::time($scope, $row->received_at), ...self::person($people[(string) $row->contact_id] ?? null), ...self::answers((array) ($data['answers'] ?? [])),
                'campaign' => $data['campaign_name'] ?? null, 'ad' => $data['ad_name'] ?? null,
                'url' => $row->contact_id !== null ? $scope->url('contactos/ct_'.$row->contact_id) : null,
            ], $row->contact_id, $row->status === 'processed' && ! $row->is_test && $scope->reaches($row->received_at));
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $answers
     * @return array<string, string>
     */
    private static function answers(array $answers): array
    {
        $out = [];
        foreach ($answers as $key => $value) {
            if (is_scalar($value)) {
                $out[self::QUESTION.$key] = (string) $value;
            }
        }

        return $out;
    }
}

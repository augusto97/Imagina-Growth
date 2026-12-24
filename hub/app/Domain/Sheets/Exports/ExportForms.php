<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Capture\LeadAds\MetaLeadAds;
use App\Domain\Capture\Models\LandingPage;
use App\Domain\Capture\Models\LandingSubmission;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Capture\Models\SiteForm;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Sites\Models\Site;

/** Los formularios que pueden ir a una hoja y cómo se llama cada uno: los del sitio, las páginas de captura, las ventanas y los de los anuncios. */
final class ExportForms
{
    /**
     * Los que ya respondió alguien o están publicados, de lo más reciente a lo más viejo dentro de cada clase.
     *
     * @return list<array{form: string, form_id: string, form_key: string|null, name: string, where: string|null}>
     */
    public static function all(): array
    {
        $sites = Site::query()->pluck('host', 'id');
        $out = [];
        foreach (SiteForm::query()->orderByDesc('last_at')->limit(100)->get() as $form) {
            $out[] = self::row('site', $form->publicId(), null, $form->name ?? $form->form_id, $sites->count() > 1 ? $sites->get($form->site_id) : null);
        }
        $answered = LandingSubmission::query()->distinct()->pluck('page_id');
        foreach (LandingPage::query()->where(fn ($q) => $q->where('status', 'published')->orWhereIn('id', $answered))->orderByRaw("status = 'published' DESC")->orderByDesc('published_at')->orderByDesc('id')->limit(100)->get() as $page) {
            $out[] = self::row('landing', $page->publicId(), null, $page->name);
        }
        foreach (OnsiteWidget::query()->whereIn('status', ['active', 'paused'])->orderByDesc('id')->limit(200)->get() as $widget) {
            if ($widget->captures()) {
                $out[] = self::row('widget', $widget->publicId(), null, $widget->name);
            }
        }

        return [...$out, ...self::ads()];
    }

    /** El nombre de un formulario de anuncios: el de los ajustes, el que trajo su última respuesta o el que ya se le pidió a Meta. */
    public static function ad(LeadAdSource $source, string $key, ?LeadAdLead $last = null): string
    {
        $last ??= LeadAdLead::query()->where('source_id', $source->id)->where('form_id', $key)->orderByDesc('received_at')->first();
        $name = $source->form($key)['name'] ?? ($last->data['form_name'] ?? null) ?? ($source->platform === LeadAdSource::META ? MetaLeadAds::cachedFormName($source, $key) : null);

        return is_string($name) && trim($name) !== '' ? trim($name) : (string) __('sheets.form_number', ['number' => $key]);
    }

    /** @return list<array{form: string, form_id: string, form_key: string|null, name: string, where: string|null}> */
    private static function ads(): array
    {
        $sources = LeadAdSource::query()->get()->keyBy('id');
        $last = LeadAdLead::query()->where('status', 'processed')->where('is_test', false)->whereNotNull('form_id')->groupBy('source_id', 'form_id')->selectRaw('MAX(id) AS id')->pluck('id');
        $out = [];
        foreach (LeadAdLead::query()->whereIn('id', $last)->orderByDesc('received_at')->orderBy('id')->limit(100)->get() as $lead) {
            $source = $sources->get($lead->source_id);
            if ($source !== null) {
                $out[] = self::row('ad', $source->publicId(), (string) $lead->form_id, self::ad($source, (string) $lead->form_id, $lead), $source->name);
            }
        }

        return $out;
    }

    /** @return array{form: string, form_id: string, form_key: string|null, name: string, where: string|null} */
    private static function row(string $form, string $id, ?string $key, string $name, ?string $where = null): array
    {
        return ['form' => $form, 'form_id' => $id, 'form_key' => $key, 'name' => $name, 'where' => $where];
    }
}

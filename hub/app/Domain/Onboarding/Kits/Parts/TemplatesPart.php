<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits\Parts;

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Onboarding\Kits\KitRun;
use App\Domain\Templates\Library\InstallLibraryTemplate;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Database\Eloquent\Model;

/**
 * Las plantillas de la galería (0.89.0). Quedan guardadas para revisar: ninguna se envía a Meta. `FlowsPart` usa esta misma forma
 * de reconocer y quitar las que trae cada automatización.
 *
 * @extends RecordsPart<Template>
 */
final class TemplatesPart extends RecordsPart
{
    public function __construct(private readonly InstallLibraryTemplate $install, private readonly RecordAuditLog $audit) {}

    public function key(): string
    {
        return 'templates';
    }

    protected function wanted(KitRun $run): array
    {
        $industry = $run->workspace->getAttribute('industry');
        $gallery = array_column(TemplateLibrary::gallery(industry: is_string($industry) ? $industry : null, for: ['business_type' => $run->context->businessType(), 'vertical' => $run->context->vertical()]), null, 'key');
        $out = [];
        foreach ($run->kit->templates as $key) {
            $entry = $gallery[$key] ?? null;
            if ($entry === null) {
                continue;
            }
            $whatsapp = $entry['channel'] === 'whatsapp';
            $out[] = ['item' => $key, 'title' => (string) $entry['name'], 'names' => [$key], 'needs' => [],
                'detail' => self::detail(['' => (string) $entry['description'], __('kits.detail.channels.'.$entry['channel']) => $whatsapp ? self::readable((string) $entry['text'], $run) : self::readable((string) $entry['subject'], $run)]),
                'data' => ['key' => $key]];
        }

        return $out;
    }

    protected function existing(KitRun $run): array
    {
        return array_values(Template::query()->inLibrary()->whereNotNull('library_key')->where('status', '!=', 'archived')->orderBy('created_at')->get(['id', 'workspace_id', 'library_key', 'name'])->all());
    }

    public function find(string $id): ?Template
    {
        return Template::query()->where('status', '!=', 'archived')->find($id);
    }

    protected function names(Model $model): array
    {
        return [(string) $model->library_key];
    }

    public function title(Model $model): string
    {
        return $model->name;
    }

    public function content(Model $model): mixed
    {
        return $model->only(['name', 'category', 'subject', 'preheader', 'body_mjml', 'body_html', 'body_text', 'editor_state', 'wa_template_id', 'variables', 'wa_compose', 'status']);
    }

    protected function create(KitRun $run, array $data): Template
    {
        return $this->install->handle($run->workspace, (string) $data['key'], null, $run->userId, submit: false)['template'];
    }

    /** Si una automatización que sigue la usa, se queda. */
    public function remove(KitRun $run, Model $model): bool
    {
        $flows = Flow::query()->where('status', '!=', Flow::ARCHIVED)->select('id');
        $used = FlowVersion::query()->whereIn('flow_id', $flows)->where(fn ($q) => $q->where('graph', 'like', '%"'.$model->publicId().'"%')
            ->orWhere('graph', 'like', '%"'.addcslashes((string) $model->library_key, '%_\\').'"%'))->exists();
        if ($used) {
            return false;
        }
        // En un número que no usa plantillas de Meta, la suya es local: se va con ella si nadie más la usa.
        $local = $model->wa_template_id !== null ? WaTemplate::query()->whereNull('meta_template_id')->find($model->wa_template_id) : null;
        $model->delete();
        if ($local !== null && ! Template::query()->where('wa_template_id', $local->id)->exists()) {
            $local->delete();
        }
        $this->audit->handle('template.archived', $model, ['name' => $model->name], $run->workspace->id, null, $run->userId);

        return true;
    }

    /** Las variables de una plantilla, como se leerían: «{{ contacto.nombre }}» → «Ana». */
    private static function readable(string $text, KitRun $run): string
    {
        return trim((string) preg_replace_callback('/\{\{-?\s*([a-z_.]+)[^}]*\}\}/u', fn (array $m): string => match ($m[1]) {
            'contacto.nombre' => 'Ana', 'tienda.nombre' => $run->workspace->name, default => '…',
        }, $text));
    }
}

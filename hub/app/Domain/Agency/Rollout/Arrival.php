<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Models\AgencyRolloutClient;
use App\Domain\Agency\Portable\OwnData;
use App\Domain\Agency\Portable\PortableImporter;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Html\EmailHtmlSanitizer;

/**
 * Una mejora llegando a un cliente (0.94.0): su pieza como está (`trace`), como queda (`merged`) y con qué se pone lo uno sobre lo otro
 * ({@see Graft}). Se arma dentro del contexto de ese negocio y de una transacción; lo que se crea queda en `created`, para deshacerlo.
 *
 * @phpstan-import-type Learned from AgencyRolloutClient
 */
final class Arrival
{
    /** Los campos de un mensaje que se copian. */
    private const MESSAGE = ['channel', 'category', 'subject', 'preheader', 'body_mjml', 'body_html', 'body_text', 'editor_state', 'variables', 'wa_compose', 'sms_allow_multipart'];

    public readonly Graft $graft;

    /** @var list<string> los mensajes que se crearon aquí */
    private array $copies = [];

    /** @var array{knowledge?: list<Learned>, done?: array<string, mixed>} lo que no se puede poner todavía sin que se note: espera a que se publique */
    public array $later = [];

    /** @var list<string> */
    public array $notes = [];

    /**
     * @param  array{bundle: array<string, mixed>, raw: array<string, mixed>, templates: array<string, array<string, mixed>>, ids: array<string, string>}  $trace
     * @param  array<string, mixed>  $merged
     */
    public function __construct(
        public readonly Workspace $workspace,
        public readonly User $user,
        public readonly string $id,
        public readonly array $trace,
        public readonly array $merged,
        private readonly PortableImporter $importer,
    ) {
        $importer->begin($workspace, $merged, $user);
        $this->graft = new Graft(OwnData::of($workspace), fn (string $key, string $form): ?string => $this->ref($key, $form));
    }

    /** Lo que quedó en un campo de la pieza. */
    public function item(string $field): mixed
    {
        $seen = (array) ($this->trace['bundle']['item'] ?? []);

        return $this->graft->onto($this->merged['item'][$field] ?? null, $this->trace['raw'][$field] ?? null, $seen[$field] ?? null, $field);
    }

    /** ¿La mejora cambia ese campo? */
    public function touches(string $field): bool
    {
        return ($this->merged['item'][$field] ?? null) !== ($this->trace['bundle']['item'][$field] ?? null);
    }

    /**
     * El mensaje de un paso que cambió (`step:…`): una copia del suyo con lo nuevo. El de antes se queda como está, porque lo puede estar
     * enviando otra automatización o la versión publicada de esta.
     *
     * @param  string|null  $was  cómo se llamaba en su paquete el que tenía
     */
    public function message(string $key, ?string $was): ?string
    {
        $def = (array) ($this->merged['templates'][$key] ?? []);
        $from = $was !== null && isset($this->trace['ids'][$was]) ? Template::query()->find($this->trace['ids'][$was]) : null;
        if ($from === null || ($def['library'] ?? false) === true) {
            return $this->resolve('template', $key, 'raw');
        }
        $values = $this->fields($def, (array) ($this->trace['templates'][$was] ?? []), (array) ($this->trace['bundle']['templates'][$was] ?? []));
        $whatsapp = $values['channel'] === 'whatsapp';
        $copy = $from->replicate(['library_key', 'wa_next_template_id', 'wa_next_variables']);
        $copy->forceFill($values + [
            // Sin la clave de la biblioteca: si la llevara, las automatizaciones que la piden por clave tomarían este en lugar del de siempre.
            'library_key' => null,
            'name' => self::renamed($from->name),
            // Lo que Meta aprobó es el texto de antes: este va a revisión al publicarlo.
            'wa_template_id' => null,
            'status' => $whatsapp ? 'draft' : $from->status,
            'created_by' => $this->user->id,
        ])->save();
        $this->copies[] = $copy->id;

        return $copy->id;
    }

    /**
     * Los campos de un mensaje como quedan en este negocio.
     *
     * @param  array<string, mixed>  $def
     * @param  array<string, mixed>  $real
     * @param  array<string, mixed>  $seen
     * @return array<string, mixed>
     */
    public function fields(array $def, array $real, array $seen): array
    {
        $only = array_flip(self::MESSAGE);
        $out = array_intersect_key((array) $this->graft->onto(array_intersect_key($def, $only), array_intersect_key($real, $only), array_intersect_key($seen, $only)), $only);
        foreach (['body_mjml', 'body_html'] as $column) {
            if (is_string($out[$column] ?? null) && $out[$column] !== ($real[$column] ?? null)) {
                $out[$column] = EmailHtmlSanitizer::clean($out[$column]); // viene de otro negocio: entra limpio (0.67.0)
            }
        }
        if (is_string($out['editor_state'] ?? null) && $out['editor_state'] !== ($real['editor_state'] ?? null)) {
            $out['editor_state'] = EmailHtmlSanitizer::editorState($out['editor_state']);
        }

        return $out;
    }

    public function resolve(string $what, string $key, string $form): ?string
    {
        $id = $this->importer->resolve(['$ref' => $what, 'key' => $key, 'form' => $form]);

        return is_string($id) ? $id : null;
    }

    /** @return array<string, int> lo que llegó sin con qué llenarlo: «[teléfono]» => 1 */
    public function missing(): array
    {
        $out = $this->graft->missing;
        foreach ($this->importer->left()['missing'] as $mark => $count) {
            $out[$mark] = ($out[$mark] ?? 0) + $count;
        }

        return $out;
    }

    /** @return list<array{kind: string, id: string}> los mensajes y los grupos que se crearon */
    public function created(): array
    {
        return [...array_map(fn (string $id): array => ['kind' => 'template', 'id' => $id], $this->copies), ...$this->importer->left()['created']];
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return array_values(array_unique([...$this->notes, ...$this->importer->warnings()]));
    }

    /** Una referencia del paquete: si es de lo que ya tenía, lo mismo; si es de la agencia, lo que llegó. */
    private function ref(string $key, string $form): ?string
    {
        $segment = isset($this->merged['segments'][$key]);
        $id = $this->trace['ids'][$key] ?? null;
        if ($id === null) {
            return $this->resolve($segment ? 'segment' : 'template', $key, $form);
        }

        return $form === 'raw' ? $id : ($segment ? Segment::ID_PREFIX : Template::ID_PREFIX).'_'.$id;
    }

    /** «Gracias» → «Gracias · actualizado», y no una y otra vez. */
    private static function renamed(string $name): string
    {
        $suffix = ' · '.__('agency_rollout.updated_copy');

        return mb_substr(str_ends_with($name, $suffix) ? $name : mb_substr($name, 0, 160 - mb_strlen($suffix)).$suffix, 0, 160);
    }
}

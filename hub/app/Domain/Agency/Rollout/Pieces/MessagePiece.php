<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout\Pieces;

use App\Domain\Agency\Rollout\Arrival;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Queries\TemplateUsage;
use App\Domain\Templates\Support\TemplateChecks;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Un mensaje guardado (0.94.0). Si algo lo usa, el cambio espera a que alguien lo publique. Uno de WhatsApp ya aprobado sigue saliendo con su
 * texto de antes hasta que Meta apruebe el nuevo (`SwitchWaTemplate`).
 */
final class MessagePiece extends Piece
{
    private const COLUMNS = ['category', 'subject', 'preheader', 'body_mjml', 'body_html', 'body_text', 'editor_state', 'variables', 'wa_compose', 'sms_allow_multipart'];

    public function __construct(private readonly SubmitWhatsAppTemplate $submit) {}

    public function find(string $id): ?Template
    {
        $template = Template::findByPublicId($id);

        return $template === null || $template->status === 'archived' || $template->isCampaignMessage() ? null : $template;
    }

    public function name(Model $piece): string
    {
        return (string) $piece->getAttribute('name');
    }

    public function held(Workspace $workspace, Model $piece): bool
    {
        assert($piece instanceof Template);

        return array_sum(TemplateUsage::for($workspace->id, [['id' => $piece->id, 'library_key' => $piece->library_key]])[$piece->id] ?? []) > 0;
    }

    public function before(Workspace $workspace, Model $piece): array
    {
        return $piece->only([...self::COLUMNS, 'status', 'wa_template_id', 'wa_next_template_id', 'wa_next_variables']);
    }

    public function write(Arrival $arrival, Model $piece): void
    {
        assert($piece instanceof Template);
        $values = array_intersect_key($arrival->fields((array) $arrival->merged['item'], $arrival->trace['raw'], $arrival->trace['bundle']['item']), array_flip(self::COLUMNS));
        if ($piece->channel === 'whatsapp') {
            unset($values['variables']); // las pone Meta al aprobarlo
        }
        $piece->forceFill($values);
        if ($piece->status === 'ready' && $piece->channel !== 'whatsapp' && self::wrong($piece, $arrival->workspace) !== null) {
            $piece->status = 'draft';
        }
        $piece->save();
    }

    public function running(Workspace $workspace, Model $piece): bool
    {
        return $this->held($workspace, $piece);
    }

    public function assertWhole(Workspace $workspace, Model $piece): void
    {
        if ($piece instanceof Template && ($wrong = self::wrong($piece, $workspace)) !== null) {
            throw ValidationException::withMessages(['piece' => $wrong]);
        }
    }

    /** Le falta algo de ese negocio, o es de WhatsApp con la API oficial y Meta no tiene ese texto: hay que mandarlo a revisión. */
    public function unpublished(Workspace $workspace, Model $piece): bool
    {
        return $piece instanceof Template && (TemplateChecks::missing($piece) !== null
            || ($piece->channel === 'whatsapp' && ! WhatsAppApproval::textOnly($workspace->id) && ! $this->submit->sent($piece)));
    }

    /** Lo que le impide salir. Ni el enlace para darse de baja, que se agrega al enviar, ni la aprobación de Meta: publicarla es lo que la pide. */
    private static function wrong(Template $piece, Workspace $workspace): ?string
    {
        return TemplateChecks::blockers($piece, $workspace)[0]['message'] ?? null;
    }

    public function publish(Workspace $workspace, Model $piece, User $user, array $later): Outcome
    {
        assert($piece instanceof Template);
        if (($later['waiting'] ?? false) === true) {
            return self::next($piece); // ya está en Meta: aquí no se vuelve a mandar
        }
        if (($wrong = self::wrong($piece, $workspace)) !== null) {
            return Outcome::draft($wrong);
        }
        if ($piece->channel !== 'whatsapp') {
            if ($piece->status === 'draft') {
                $piece->forceFill(['status' => 'ready'])->save();
            }

            return Outcome::live();
        }
        if ($piece->wa_next_template_id !== null && $this->submit->sent($piece)) {
            return self::next($piece);
        }
        $sent = $this->submit->handle($workspace, $piece);

        return match ($sent['status']) {
            'failed', 'not_connected' => Outcome::draft($sent['message']),
            'unchanged', 'text_only' => Outcome::live(),
            default => self::next($piece->refresh()),
        };
    }

    private static function next(Template $piece): Outcome
    {
        $wa = WaTemplate::query()->find($piece->wa_next_template_id ?? $piece->wa_template_id);
        $status = strtoupper((string) $wa?->status);

        return match (true) {
            $status === 'APPROVED' => Outcome::live(), // si era un cambio, `SwitchWaTemplate` lo pone enseguida
            $status === 'REJECTED' => Outcome::draft((string) __('agency_rollout.errors.meta_rejected', ['why' => trim((string) $wa?->rejected_reason) ?: __('agency_rollout.errors.no_reason')])),
            default => Outcome::waiting(),
        };
    }

    public function restore(Workspace $workspace, Model $piece, User $user, array $before): void
    {
        // Primero la de Meta: al cambiarla, `Template` olvida la que esperaba, y aquí vuelve si la había.
        $piece->forceFill(['wa_template_id' => $before['wa_template_id'] ?? null])->save();
        $piece->forceFill($before)->save();
    }

    public function remove(Workspace $workspace, Model $piece, User $user): void
    {
        if ($this->held($workspace, $piece)) {
            throw ValidationException::withMessages(['piece' => __('agency_rollout.errors.message_in_use')]);
        }
        $piece->forceFill(['status' => 'archived'])->save();
    }
}

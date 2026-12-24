<?php

declare(strict_types=1);

namespace Tests\Feature\Approvals;

use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\ApprovalLink;
use App\Domain\Approvals\Support\CurrentApproval;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Campaigns\CampaignFixtures;

/**
 * Datos de prueba de las aprobaciones: el negocio de campañas un lunes a las 10:00 a. m. en Bogotá, con Laura (dueña de un negocio cliente,
 * sin cuenta) y Pedro (del equipo).
 */
trait ApprovalFixtures
{
    use CampaignFixtures;

    /** Lunes 23 de noviembre de 2026, 10:00 a. m. en Bogotá. */
    public const APQ_NOW = '2026-11-23 10:00:00';

    public function approvalWorld(): void
    {
        config(['mail.default' => 'array', 'mail.from.address' => 'hola@growth.test']);
        $this->travelTo(CarbonImmutable::parse(self::APQ_NOW, 'America/Bogota'));
        $this->campaignWorkspace();
        FakeMessageDispatcher::install(); // aquí se mira si la campaña sale, no el correo: nada llama a la red
        $this->ws->forceFill(['name' => 'Café La Montaña'])->save();
        $this->owner->forceFill(['name' => 'Camila Rojas'])->save();
    }

    /** Una campaña lista: por correo a dos personas, el jueves 26 a las 10:00 a. m. */
    public function apqCampaign(string $name = 'Rebajas', array $patch = [], string $channel = 'email', ?array $contacts = null): Campaign
    {
        $contacts ??= [$this->contact('Ana'), $this->contact('Luis')];
        $campaign = $this->readyCampaign([$this->segmentOf('Clientes de '.$name, $contacts)], $patch + ['name' => $name, 'send_mode' => 'scheduled', 'send_at' => '2026-11-26T15:00:00Z'], $channel);
        if ($channel === 'whatsapp') {
            $this->apqMeta($campaign);
        }

        return $campaign;
    }

    /** El mensaje de WhatsApp como queda en Meta: con su encabezado, su dato, su pie y su botón. */
    public function apqMeta(Campaign $campaign, string $text = 'Hola {{1}}, tenemos rebajas', string $status = 'APPROVED'): void
    {
        $row = DB::table('templates')->where('campaign_id', $campaign->id)->first(['id', 'wa_template_id']);
        DB::table('wa_templates')->where('id', $row->wa_template_id)->update(['status' => $status, 'components' => json_encode([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Rebajas de enero'], ['type' => 'BODY', 'text' => $text], ['type' => 'FOOTER', 'text' => 'Responde BAJA para no recibir más'],
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Ver la tienda', 'url' => 'https://ejemplo.com/tienda']]],
        ])]);
        DB::table('templates')->where('id', $row->id)->update(['body_text' => str_replace('{{1}}', '{{ contacto.nombre }}', $text), 'variables' => json_encode(['body' => ['1' => '{{ contacto.nombre }}']]),
            'wa_compose' => json_encode(['footer' => 'Responde BAJA para no recibir más', 'buttons' => [['type' => 'URL', 'text' => 'Ver la tienda', 'url' => 'https://ejemplo.com/tienda']]])]);
    }

    /** Alguien del equipo de este negocio. */
    public function apqMember(string $name = 'Pedro Páez', WorkspaceRole $role = WorkspaceRole::Viewer, ?Workspace $ws = null): User
    {
        $user = $this->userWith2fa();
        $user->forceFill(['name' => $name])->save();
        ($ws ?? $this->ws)->users()->attach($user->id, ['role' => $role->value]);

        return $user;
    }

    /**
     * Se la pide a Laura (por correo si no se dice otra cosa) y devuelve el pedido.
     *
     * @param  list<Campaign>  $campaigns
     * @param  array<string, mixed>  $to
     */
    public function apqAsk(array $campaigns, array $to = [], string $onApprove = 'send', ?User $by = null): ApprovalRequest
    {
        $id = $this->apqPost($campaigns, $to, $onApprove, $by)->assertCreated()->json('id');

        return $this->inWs(fn () => ApprovalRequest::findByPublicId($id)->load('items.campaign', 'items.request'));
    }

    public function apqPost(array $campaigns, array $to = [], string $onApprove = 'send', ?User $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->owner)->postJson($this->apqApi('approvals'), [
            'campaigns' => array_map(fn (Campaign $c): string => $c->publicId(), $campaigns),
            'to' => $to !== [] ? $to : ['name' => 'Laura Gómez', 'channel' => 'email', 'contact' => 'laura@ejemplo.com'],
            'on_approve' => $onApprove,
        ]);
    }

    public function apqApi(string $path): string
    {
        return "/api/w/{$this->ws->publicId()}/$path";
    }

    public function apqState(Campaign $campaign): ?ApprovalItem
    {
        return $this->inWs(fn () => CurrentApproval::of($campaign));
    }

    /** La dirección pública de un pedido, sin el dominio. */
    public function apqLink(ApprovalRequest $request): string
    {
        return (string) parse_url($this->inWs(fn () => ApprovalLink::url($this->ws->refresh(), $request)), PHP_URL_PATH);
    }

    /** El panel abierto en este navegador con la cuenta de esa persona; con `null`, un navegador donde nadie ha entrado. */
    public function apqPanel(?User $user): void
    {
        $this->defaultCookies = [];
        if ($user !== null) {
            config(['session.serialization' => 'json']);
            app('session')->driver()->getHandler()->write($id = Str::random(40), json_encode([Auth::guard('web')->getName() => $user->id]));
            $this->withCookie(config('session.cookie'), $id);
        }
    }

    /** La regla «Toda campaña necesita aprobación». */
    public function apqRule(bool $required = true, array $users = [], ?array $guest = null): void
    {
        $this->actingAs($this->owner)->putJson($this->apqApi('approvals/rule'), ['required' => $required, 'users' => array_map(fn (User $u): string => $u->publicId(), $users), 'guest' => $guest])->assertOk();
        $this->ws->refresh();
    }
}

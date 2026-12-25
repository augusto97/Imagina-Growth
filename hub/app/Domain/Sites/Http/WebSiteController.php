<?php

declare(strict_types=1);

namespace App\Domain\Sites\Http;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Sites\Models\WebInstall;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Sites\Web\CheckWebLine;
use App\Domain\Sites\Web\ConnectWeb;
use App\Domain\Sites\Web\InstallLink;
use App\Domain\Sites\Web\LookAtWeb;
use App\Domain\Sites\Web\WebAddress;
use App\Domain\Sites\Web\WebAddresses;
use App\Domain\Sites\Web\WebCheckText;
use App\Domain\Sites\Web\WebGuide;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Net\PublicLimit;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Conectar una web que no es de WordPress (0.95.0, docs/diseno/en-cualquier-web.md §2): mirar la dirección, crearla, comprobar la línea, sus
 * direcciones y el enlace para quien la maneja. Todo pide `manageSites`. Las del plugin siguen en `SiteController`.
 */
final class WebSiteController
{
    /** Veces que se puede tocar «Ya lo pegué» en diez minutos, en la app y en la página para quien la maneja: cada una abre hasta tres páginas. */
    public const CHECKS = 12;

    public function __construct(private readonly CurrentWorkspace $current, private readonly SitePresenter $presenter) {}

    /** POST /api/w/{workspace}/sites/web/look {address} — con qué está hecha; no conecta nada. */
    public function look(Request $request, LookAtWeb $look): JsonResponse
    {
        Gate::authorize('ws.manageSites');
        $data = $request->validate(['address' => ['required', 'string', 'max:2048']]);

        return response()->json(['web' => $look->handle($this->current->get(), (string) $data['address'])]);
    }

    /** POST /api/w/{workspace}/sites/web {address, platform, via?} — la crea, o lleva a la que ya estaba. */
    public function store(Request $request, ConnectWeb $connect): JsonResponse
    {
        Gate::authorize('ws.manageSites');
        $data = $request->validate(['address' => ['required', 'string', 'max:2048'], ...self::rules('required')]);
        $address = self::address((string) $data['address']);
        [$site, $what] = $connect->handle($this->current->get(), $address, (string) $data['platform'], (string) ($data['via'] ?? WebInstall::CODE));

        return response()->json(['site' => $this->present($site), 'what' => $what], $what === ConnectWeb::ADDED ? 201 : 200);
    }

    /** PUT /api/w/{workspace}/sites/{site}/web {platform?, via?} — con qué está hecha o cómo se pone el código. */
    public function update(Request $request, string $site, RecordAuditLog $audit): JsonResponse
    {
        $model = $this->find($site);
        $data = $request->validate(self::rules('sometimes'));
        $install = WebInstall::for($model);
        $before = ['platform' => $model->platform, 'via' => $install->via];
        $after = array_intersect_key($data, $before) + $before;
        if ($after !== $before) {
            $model->forceFill(['platform' => $after['platform']])->save();
            $install->forceFill(['via' => $after['via']])->save();
            $audit->handle('site.web_changed', $model, ['before' => $before, 'after' => $after], $model->workspace_id);
        }

        return response()->json(['site' => $this->present($model)]);
    }

    /** POST /api/w/{workspace}/sites/{site}/web/check — «Ya lo pegué». */
    public function check(string $site, CheckWebLine $check): JsonResponse
    {
        $model = $this->find($site);
        $wait = self::checkLimit($model);
        if ($wait !== null) {
            return PublicLimit::response($wait);
        }
        $result = $check->handle($model);

        return response()->json(['check' => WebCheckText::with($model->refresh(), $result), 'site' => $this->present($model)]);
    }

    /** POST /api/w/{workspace}/sites/{site}/web/link — el enlace con los pasos para quien maneja la web. */
    public function createLink(Request $request, string $site, InstallLink $link): JsonResponse
    {
        $model = $this->find($site);
        $link->create($model, self::user($request)->id);

        return response()->json(['site' => $this->present($model)]);
    }

    /** DELETE /api/w/{workspace}/sites/{site}/web/link */
    public function revokeLink(Request $request, string $site, InstallLink $link): JsonResponse
    {
        $model = $this->find($site);
        $link->revoke($model, self::user($request)->id);

        return response()->json(['site' => $this->present($model)]);
    }

    /** POST /api/w/{workspace}/sites/{site}/web/addresses {address, main?} — otra dirección de la misma web. */
    public function addAddress(Request $request, string $site, WebAddresses $addresses): JsonResponse
    {
        $model = $this->find($site);
        $data = $request->validate(['address' => ['required', 'string', 'max:2048'], 'main' => ['sometimes', 'boolean']]);
        $addresses->add($model, self::address((string) $data['address']), self::user($request)->id, (bool) ($data['main'] ?? false));

        return response()->json(['site' => $this->present($model)]);
    }

    /** PUT /api/w/{workspace}/sites/{site}/web/addresses/{address} {answer: yes|no|main} */
    public function answerAddress(Request $request, string $site, string $address, WebAddresses $addresses): JsonResponse
    {
        $model = $this->find($site);
        $data = $request->validate(['answer' => ['required', 'string', 'in:yes,no,main']]);
        /** @var 'yes'|'no'|'main' $answer */
        $answer = $data['answer'];
        $addresses->answer($model, self::row($model, $address), $answer, self::user($request)->id);

        return response()->json(['site' => $this->present($model)]);
    }

    /** DELETE /api/w/{workspace}/sites/{site}/web/addresses/{address} */
    public function removeAddress(Request $request, string $site, string $address, WebAddresses $addresses): JsonResponse
    {
        $model = $this->find($site);
        $addresses->remove($model, self::row($model, $address), self::user($request)->id);

        return response()->json(['site' => $this->present($model)]);
    }

    /** Los segundos que faltan para poder revisarla otra vez; null si se puede. */
    public static function checkLimit(Site $site): ?int
    {
        return PublicLimit::attempt([['igr-web-check:'.$site->id, self::CHECKS, 600]]);
    }

    /** @return array<string, list<mixed>> */
    private static function rules(string $platform): array
    {
        return ['platform' => [$platform, 'string', 'in:'.implode(',', WebGuide::PLATFORMS)], 'via' => ['sometimes', 'string', 'in:'.implode(',', WebInstall::VIAS)]];
    }

    private static function address(string $text): WebAddress
    {
        $address = WebAddress::read($text);
        if ($address->url === null) {
            throw ValidationException::withMessages(['address' => match ($address->problem) {
                WebAddress::SOCIAL, WebAddress::MARKETPLACE => __('Es tu página de :where, no una web tuya: ahí no se puede poner el chat.', ['where' => (string) $address->where]),
                WebAddress::EDITOR => __('Es el panel de :where. Escribe la dirección que ven tus clientes.', ['where' => (string) $address->where]),
                WebAddress::PRIVATE => __('Esa dirección solo se abre en tu computador. Escribe la que ven tus clientes.'),
                default => __('Escribe la dirección de tu web, por ejemplo minegocio.com.'),
            }]);
        }

        return $address;
    }

    private static function row(Site $site, string $address): SiteAddress
    {
        $row = SiteAddress::findByPublicId($address);
        abort_if($row === null || $row->site_id !== $site->id, 404);

        return $row;
    }

    private static function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    /** @return array<string, mixed> */
    private function present(Site $site): array
    {
        return $this->presenter->detail($this->current->get(), $site);
    }

    /** Solo las que tienen la línea de código: a las del plugin no se les pregunta nada de esto. */
    private function find(string $publicId): Site
    {
        Gate::authorize('ws.manageSites');
        $site = Site::findByPublicId($publicId);
        abort_if($site === null || $site->removed_at !== null || $site->install !== SiteCapabilities::SCRIPT, 404);

        return $site;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Http;

use App\Domain\Approvals\Actions\UpdateApprovalRule;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\Approver;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** «Toda campaña necesita aprobación», y de quién (0.94.0). La ve quien ve los tableros; la cambia quien administra el negocio. */
final class ApprovalRuleController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET approvals/rule */
    public function show(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return $this->answer($request);
    }

    /** PUT approvals/rule {required, users, guest: {name, channel, contact}|null} */
    public function update(Request $request, UpdateApprovalRule $update): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'required' => ['required', 'boolean'],
            'users' => ['present', 'array', 'max:50'],
            'users.*' => ['string', 'max:40'],
            'guest' => ['present', 'nullable', 'array'],
            'guest.name' => ['required_with:guest', 'nullable', 'string', 'max:'.Approver::NAME],
            'guest.channel' => ['required_with:guest', 'nullable', Rule::in([ApprovalRequest::EMAIL, ApprovalRequest::WHATSAPP])],
            'guest.contact' => ['required_with:guest', 'nullable', 'string', 'max:190'],
        ], ['guest.name.required_with' => __('Escribe el nombre de quien aprueba.'), 'guest.contact.required_with' => __('Escribe su WhatsApp o su correo.')]);
        $workspace = $this->current->get();
        /** @var User $user */
        $user = $request->user();
        $guest = $data['guest'] === null ? null : Approver::guest($workspace, (string) $data['guest']['name'], (string) $data['guest']['channel'], (string) $data['guest']['contact']);
        $update->handle($workspace, (bool) $data['required'], array_values(array_filter(array_map(fn (string $id): ?string => PrefixedId::decode('usr', $id), $data['users']))), $guest, $user->id);

        return $this->answer($request);
    }

    private function answer(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(ApprovalPresenter::rule($this->current->get(), $user, Gate::allows('ws.manageWorkspace')));
    }
}

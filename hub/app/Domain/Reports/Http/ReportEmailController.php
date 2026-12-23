<?php

declare(strict_types=1);

namespace App\Domain\Reports\Http;

use App\Domain\Reports\Support\ReportEmails;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** PUT reports/email {report: monthly|weekly, on} — cada quien prende o apaga los informes que le llegan por correo (0.84.0). */
final class ReportEmailController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function __invoke(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $ws = $this->current->get();
        $user = $request->user();
        abort_unless($user instanceof User && ReportEmails::of($ws, $user) !== null, 403, __('Estos informes les llegan a los dueños del negocio.'));
        $data = $request->validate(['report' => ['required', Rule::in(array_keys(ReportEmails::KEYS))], 'on' => ['required', 'boolean']]);
        ReportEmails::set($ws, $user, (string) $data['report'], (bool) $data['on']);

        return response()->json(ReportEmails::present($ws, $user));
    }
}

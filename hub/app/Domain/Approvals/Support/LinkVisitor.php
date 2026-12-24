<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Support;

use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamBrowser;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Quién abrió el enlace (0.94.0). Quien la pidió lo tiene en la mano: lo abre para ver cómo quedó y, sin querer, podría aprobar a nombre del
 * cliente. Si en ese navegador está abierto el panel con la cuenta de alguien del negocio que no puede responder ese pedido, solo lo ve.
 *
 * No es un candado: en una ventana privada, o en el dominio propio del negocio, la sesión del panel no se ve y el enlace responde como el de
 * cualquiera. Por eso siempre queda desde dónde se respondió (`AnsweredFrom`).
 */
final readonly class LinkVisitor
{
    /**
     * @param  User|null  $user  de quién es la cuenta abierta en este navegador, si trabaja en el negocio
     * @param  bool  $answers  puede responder
     * @param  bool  $asked  es la persona a la que se le pidió, o no se sabe que sea otra
     */
    private function __construct(public ?User $user, public bool $answers, private bool $asked) {}

    public static function of(Request $request, Workspace $workspace, ApprovalRequest $approval): self
    {
        $user = TeamBrowser::member($request, $workspace);
        if ($user === null) {
            return new self(null, true, true);
        }
        $asked = self::isAsked($workspace, $approval, $user);

        return new self($user, $asked || ApprovalRule::answers($workspace, $approval, $user->id), $asked);
    }

    /** Con qué nombre responde quien aprueba en el negocio sin ser la persona a la que se le pidió: el de su cuenta. */
    public function name(): ?string
    {
        return $this->asked ? null : $this->user?->name;
    }

    /**
     * ¿Es a quien se le pidió? También si se la mandaron como a alguien sin cuenta (al cliente se le escribe por WhatsApp aunque tenga una): con
     * su correo o con su nombre. Nunca quien la pidió ni la gente de la agencia.
     */
    private static function isAsked(Workspace $workspace, ApprovalRequest $approval, User $user): bool
    {
        if ($approval->approver_id !== null) {
            return $approval->approver_id === $user->id;
        }
        $member = collect(ApprovalPeople::team($workspace))->firstWhere('id', $user->id);
        if ($member === null || $member['agency'] || $approval->requested_by === $user->id) {
            return false;
        }

        return mb_strtolower($user->email) === $approval->approver_contact || self::sameName($user->name, (string) $approval->approver_name);
    }

    /** «laura gomez» y «Laura Marcela Gómez» son la misma persona; «Laura Gómez» y «Laura Pérez», no. */
    private static function sameName(string $one, string $other): bool
    {
        $words = fn (string $name): array => array_values(array_filter(explode(' ', Str::lower(Str::ascii(Str::squish($name))))));
        [$short, $long] = count($words($one)) <= count($words($other)) ? [$words($one), $words($other)] : [$words($other), $words($one)];

        return $short !== [] && array_diff($short, $long) === [];
    }
}

<?php

use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TwoFactorRequirement;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Http\Middleware\ResolveWorkspace;
use Illuminate\Support\Facades\Broadcast;

/*
 * Canales privados de Reverb (hub/CLAUDE.md §13). El nombre lleva el id público del
 * espacio de trabajo (ws_…). Los eventos solo traen IDs: la SPA vuelve a pedir los
 * datos por la API, que aplica los permisos de cada rol (un agente solo ve lo suyo).
 */
// 0.67.0 (auditoría de seguridad A13): las mismas reglas que `ResolveWorkspace` para la API: sin la 2FA que exige su rol
// o con el negocio cerrado, no hay canal.
$allows = function (User $user, string $workspaceId, string $ability): bool {
    $workspace = Workspace::findByPublicId($workspaceId);
    if ($workspace === null || WorkspaceClosure::isClosed($workspace)) {
        return false;
    }
    [$role] = ResolveWorkspace::membership($user, $workspace);

    return $role !== null && ! TwoFactorRequirement::missing($user, $role) && $role->can($ability);
};

// Bandeja (M11): cambios en conversaciones.
Broadcast::channel('workspace.{workspaceId}.inbox', fn (User $user, string $workspaceId) => $allows($user, $workspaceId, 'useInbox'));

// Centro de avisos (lote 0.4.0): los avisos de una persona, solo para ella y mientras siga en el espacio de trabajo.
Broadcast::channel('workspace.{workspaceId}.notices.{userId}', fn (User $user, string $workspaceId, string $userId) => $user->publicId() === $userId && $allows($user, $workspaceId, 'viewWorkspace'));

// Llamadas de WhatsApp (0.35.0): suena y deja de sonar, solo para esa persona y solo con «Contestar llamadas». Solo IDs:
// la oferta SDP se pide por la API (`GET inbox/calls/{id}`), que vuelve a revisar el permiso y si ve ese chat.
Broadcast::channel('workspace.{workspaceId}.calls.{userId}', fn (User $user, string $workspaceId, string $userId) => $user->publicId() === $userId && $allows($user, $workspaceId, 'answerCalls'));

// Tablero «En este momento» (M05): actividad en vivo.
Broadcast::channel('workspace.{workspaceId}.live', fn (User $user, string $workspaceId) => $allows($user, $workspaceId, 'viewDashboards'));

// Quién está en la bandeja (0.19.0, presencia): «viendo» y «escribiendo…» van como mensajes entre navegadores (whispers)
// con solo el id del chat; el canal da a cada miembro su id público y su nombre, nada más.
Broadcast::channel('workspace.{workspaceId}.inbox.presence', fn (User $user, string $workspaceId) => $allows($user, $workspaceId, 'useInbox')
    ? ['id' => $user->publicId(), 'name' => (string) $user->name]
    : false);

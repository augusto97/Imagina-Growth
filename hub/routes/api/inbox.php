<?php

use App\Domain\Inbox\Http\ChatMentionController;
use App\Domain\Inbox\Http\ChatOutcomeController;
use App\Domain\Inbox\Http\ChatSearchController;
use App\Domain\Inbox\Http\EraseFileController;
use App\Domain\Inbox\Http\HeldSendController;
use App\Domain\Inbox\Http\InboxBulkController;
use App\Domain\Inbox\Http\InboxBulkSendController;
use App\Domain\Inbox\Http\InboxController;
use App\Domain\Inbox\Http\InboxMediaController;
use App\Domain\Inbox\Http\InboxNowController;
use App\Domain\Inbox\Http\InboxSettingsController;
use App\Domain\Inbox\Http\InboxStatusController;
use App\Domain\Inbox\Http\InboxTeamController;
use App\Domain\Inbox\Http\LibraryFileController;
use App\Domain\Inbox\Http\MailOriginalController;
use App\Domain\Inbox\Http\OtherMailController;
use App\Domain\Inbox\Http\QuickReplyController;
use App\Domain\Inbox\Http\TeamQualityController;
use Illuminate\Support\Facades\Route;

/*
 * Bandeja de conversaciones (modulos.md M11). Dentro de /api/w/{workspace} (routes/api.php).
 */

$cnv = 'cnv_[0-9A-Z]{26}';
Route::get('inbox/conversations', [InboxController::class, 'index']);
// «Nuevo chat» y «Escribir» (C1, 0.27.0): abre o crea el chat de una persona sin enviar nada.
Route::post('inbox/conversations', [InboxController::class, 'start'])->middleware('throttle:60,1');
// «Devolver a la IA» varios chats a la vez (0.77.0).
Route::post('inbox/conversations/give-back', [InboxController::class, 'giveBack'])->middleware('throttle:30,1');
// El chat de una persona desde la cita o el lead (K2, 0.27.0): «Abrir chat» y los últimos mensajes.
Route::get('inbox/contacts/{contact}/chat', [InboxController::class, 'contactChat']);
Route::get('inbox/conversations/{conversation}', [InboxController::class, 'show'])->where('conversation', $cnv);
Route::get('inbox/conversations/{conversation}/panel', [InboxController::class, 'panel'])->where('conversation', $cnv);
Route::get('inbox/conversations/{conversation}/history', [InboxController::class, 'history'])->where('conversation', $cnv)->middleware('throttle:120,1');
Route::get('inbox/conversations/{conversation}/peek', [InboxController::class, 'peek'])->where('conversation', $cnv);
Route::get('inbox/badge', [InboxController::class, 'badge']);
Route::get('inbox/labels', [InboxController::class, 'labels']);
Route::post('inbox/conversations/{conversation}/messages', [InboxController::class, 'send'])->where('conversation', $cnv)->middleware('throttle:120,1');
// «Volver a enviar» uno que no salió (0.84.0).
Route::post('inbox/conversations/{conversation}/messages/{message}/retry', [InboxController::class, 'retry'])->where(['conversation' => $cnv, 'message' => 'msg_[0-9A-Z]{26}'])->middleware('throttle:60,1');
Route::post('inbox/conversations/{conversation}/assign', [InboxController::class, 'assign'])->where('conversation', $cnv);
// Equipos (0.39.0): pasar el chat a un equipo o sacarlo del suyo.
Route::post('inbox/conversations/{conversation}/team', [InboxTeamController::class, 'assignTeam'])->where('conversation', $cnv);
Route::patch('inbox/conversations/{conversation}', [InboxController::class, 'update'])->where('conversation', $cnv);
Route::post('inbox/conversations/{conversation}/handoff', [InboxController::class, 'handoff'])->where('conversation', $cnv);
Route::post('inbox/conversations/{conversation}/take', [InboxController::class, 'take'])->where('conversation', $cnv);
Route::patch('inbox/conversations/{conversation}/contact', [InboxController::class, 'rename'])->where('conversation', $cnv);
Route::delete('inbox/conversations/{conversation}/ai-memory', [InboxController::class, 'forgetAiMemory'])->where('conversation', $cnv);
Route::post('inbox/conversations/{conversation}/read', [InboxController::class, 'read'])->where('conversation', $cnv);
Route::post('inbox/conversations/{conversation}/unread', [InboxController::class, 'unread'])->where('conversation', $cnv);
Route::post('inbox/conversations/{conversation}/block', [InboxController::class, 'block'])->where('conversation', $cnv)->middleware('throttle:30,1');
Route::delete('inbox/conversations/{conversation}/block', [InboxController::class, 'unblock'])->where('conversation', $cnv)->middleware('throttle:30,1');
Route::get('inbox/blocked', [InboxController::class, 'blocked']);
Route::post('inbox/conversations/{conversation}/attachments', [InboxMediaController::class, 'upload'])->where('conversation', $cnv)->middleware('throttle:60,1');
Route::get('inbox/attachments/{attachment}', [InboxMediaController::class, 'show'])->where('attachment', 'att_[0-9A-Z]{26}');
// Escucha y ve (0.16.0): volver a transcribir o a mirar lo que mandó el cliente.
Route::post('inbox/attachments/{attachment}/understand', [InboxMediaController::class, 'understand'])->where('attachment', 'att_[0-9A-Z]{26}')->middleware('throttle:30,1');
Route::post('inbox/conversations/{conversation}/notes', [InboxController::class, 'note'])->where('conversation', $cnv);
Route::delete('inbox/conversations/{conversation}/ai-instructions/{note}', [InboxController::class, 'clearInstruction'])->where(['conversation' => $cnv, 'note' => 'cnn_[0-9A-Z]{26}']);
Route::post('inbox/conversations/{conversation}/suggest', [InboxController::class, 'suggest'])->where('conversation', $cnv)->middleware('throttle:30,1');
Route::get('inbox/products', [InboxController::class, 'products']);
Route::get('inbox/conversations/{conversation}/direct-payment', [InboxController::class, 'directPayment'])->where('conversation', $cnv)->middleware('throttle:60,1');
Route::post('inbox/conversations/{conversation}/shipping-quote', [InboxController::class, 'shippingQuote'])->where('conversation', $cnv)->middleware('throttle:30,1');
Route::get('inbox/conversations/{conversation}/products/{product}/options', [InboxController::class, 'productOptions'])->where(['conversation' => $cnv, 'product' => '[0-9]{1,20}'])->middleware('throttle:60,1');
Route::get('inbox/templates', [InboxController::class, 'templates']);
Route::get('inbox/agents', [InboxController::class, 'agents']);
Route::post('inbox/presence', [InboxStatusController::class, 'heartbeat']);
Route::get('inbox/metrics', [InboxController::class, 'metrics']);
Route::get('inbox/metrics/export', [InboxController::class, 'exportMetrics'])->middleware('throttle:20,1');
Route::get('inbox/settings', [InboxSettingsController::class, 'show']);
// Equipos de la bandeja (0.39.0): Ventas, Soporte… con sus miembros y cómo reparten.
$itm = 'itm_[0-9A-Z]{26}';
Route::get('inbox/teams', [InboxTeamController::class, 'index']);
Route::post('inbox/teams', [InboxTeamController::class, 'store'])->middleware('throttle:30,1');
Route::put('inbox/teams/{team}', [InboxTeamController::class, 'update'])->where('team', $itm);
Route::delete('inbox/teams/{team}', [InboxTeamController::class, 'destroy'])->where('team', $itm);
Route::put('inbox/settings', [InboxSettingsController::class, 'update']);
Route::put('inbox/read-receipts', [InboxSettingsController::class, 'readReceipts']);
Route::put('inbox/auto-reply', [InboxSettingsController::class, 'autoReply']);
Route::put('inbox/service', [InboxSettingsController::class, 'service']);
Route::post('inbox/push/subscriptions', [InboxSettingsController::class, 'subscribe']);
Route::post('inbox/push/subscriptions/check', [InboxSettingsController::class, 'subscribed']);
Route::post('inbox/push/subscriptions/test', [InboxSettingsController::class, 'tryPush'])->middleware('throttle:10,1');
Route::delete('inbox/push/subscriptions', [InboxSettingsController::class, 'unsubscribe']);
Route::get('inbox/quick-replies', [QuickReplyController::class, 'index']);
Route::post('inbox/quick-replies', [QuickReplyController::class, 'store']);
Route::put('inbox/quick-replies/{reply}', [QuickReplyController::class, 'update'])->where('reply', 'qr_[0-9A-Z]{26}');
Route::delete('inbox/quick-replies/{reply}', [QuickReplyController::class, 'destroy'])->where('reply', 'qr_[0-9A-Z]{26}');
// Respuestas rápidas completas (0.32.0, C6): el archivo de la respuesta y usarla en un chat (con los datos de su contacto).
Route::post('inbox/quick-replies/{reply}/file', [QuickReplyController::class, 'attach'])->where('reply', 'qr_[0-9A-Z]{26}')->middleware('throttle:30,1');
Route::delete('inbox/quick-replies/{reply}/file', [QuickReplyController::class, 'detach'])->where('reply', 'qr_[0-9A-Z]{26}');
Route::get('inbox/quick-replies/{reply}/file', [QuickReplyController::class, 'file'])->where('reply', 'qr_[0-9A-Z]{26}');
Route::post('inbox/conversations/{conversation}/quick-replies/{reply}/use', [QuickReplyController::class, 'use'])
    ->where(['conversation' => 'cnv_[0-9A-Z]{26}', 'reply' => 'qr_[0-9A-Z]{26}'])->middleware('throttle:120,1');
// «@» en el editor (0.87.0): los archivos de la biblioteca que se pueden mandar, y dejar uno adjunto en un chat.
Route::get('inbox/library-files', [LibraryFileController::class, 'index']);
Route::post('inbox/conversations/{conversation}/library-files/{source}/use', [LibraryFileController::class, 'use'])
    ->where(['conversation' => 'cnv_[0-9A-Z]{26}', 'source' => 'kns_[0-9A-Z]{26}'])->middleware('throttle:120,1');

// Quién atiende y en qué anda (0.88.0, docs/diseno/equipo-en-orden.md §6): tu estado en todos tus aparatos y el de otra persona.
Route::get('inbox/status', [InboxStatusController::class, 'show']);
Route::put('inbox/status', [InboxStatusController::class, 'update'])->middleware('throttle:60,1');
Route::put('inbox/people/{user}/status', [InboxStatusController::class, 'updateFor'])->where('user', 'usr_[0-9A-Z]{26}')->middleware('throttle:60,1');
// «Ahora» (0.88.0, §5): quién espera, quién atiende y qué hace la IA; pasar los chats de una persona, repartir la cola y «Avísame».
Route::get('inbox/now', [InboxNowController::class, 'show']);
Route::post('inbox/now/people/{user}/hand-over', [InboxNowController::class, 'handOver'])->where('user', 'usr_[0-9A-Z]{26}')->middleware('throttle:30,1');
Route::post('inbox/now/share', [InboxNowController::class, 'share'])->middleware('throttle:30,1');
Route::post('inbox/now/transfers/{transfer}/undo', [InboxNowController::class, 'undo'])->where('transfer', 'itr_[0-9A-Z]{26}')->middleware('throttle:30,1');
Route::put('inbox/now/watch', [InboxNowController::class, 'watch'])->middleware('throttle:30,1');

// Varios chats a la vez (0.88.0, §2): asignar, etiquetar, posponer, cerrar, marcar como leídos o devolver a la IA hasta 50, con «Deshacer».
Route::post('inbox/bulk', [InboxBulkController::class, 'store'])->middleware('throttle:60,1');
Route::post('inbox/bulk/undo', [InboxBulkController::class, 'undo'])->middleware('throttle:60,1');
// Una respuesta rápida con mensaje a varios chats (0.88.0, §2.3): verla antes, enviarla, seguirla y pararla.
Route::get('inbox/bulk-sends', [InboxBulkSendController::class, 'latest']);
Route::post('inbox/bulk-sends', [InboxBulkSendController::class, 'store'])->middleware('throttle:30,1');
Route::post('inbox/bulk-sends/preview', [InboxBulkSendController::class, 'preview'])->middleware('throttle:60,1');
Route::get('inbox/bulk-sends/{send}', [InboxBulkSendController::class, 'show'])->where('send', 'ibs_[0-9A-Z]{26}');
Route::post('inbox/bulk-sends/{send}/stop', [InboxBulkSendController::class, 'stop'])->where('send', 'ibs_[0-9A-Z]{26}')->middleware('throttle:60,1');
// Una respuesta rápida sin mensaje (0.88.0, §2.3): lo que dice «Y además», de una vez en ese chat.
Route::post('inbox/conversations/{conversation}/quick-replies/{reply}/run', [QuickReplyController::class, 'run'])
    ->where(['conversation' => 'cnv_[0-9A-Z]{26}', 'reply' => 'qr_[0-9A-Z]{26}'])->middleware('throttle:60,1');

// Nombrar a un compañero con «@» en una nota (0.88.0, docs/diseno/equipo-en-orden.md §3): ya vio el chat donde lo nombraron.
Route::post('inbox/conversations/{conversation}/mentions/seen', [ChatMentionController::class, 'seen'])->where('conversation', 'cnv_[0-9A-Z]{26}');

// Cerrar con un resultado (0.88.0, §4): qué propone la app para este chat, la lista del negocio y «Cómo terminaron los chats».
Route::get('inbox/conversations/{conversation}/outcome', [ChatOutcomeController::class, 'show'])->where('conversation', 'cnv_[0-9A-Z]{26}');
Route::post('inbox/conversations/{conversation}/outcome/ai', [ChatOutcomeController::class, 'ask'])->where('conversation', 'cnv_[0-9A-Z]{26}')->middleware('throttle:30,1');
Route::get('inbox/outcomes', [ChatOutcomeController::class, 'settings']);
Route::put('inbox/outcomes', [ChatOutcomeController::class, 'save'])->middleware('throttle:30,1');
Route::get('inbox/outcomes/stats', [ChatOutcomeController::class, 'stats'])->middleware('throttle:60,1');

// «Deshacer un envío» (0.88.0, docs/diseno/equipo-en-orden.md §8): lo escrito en el editor espera unos segundos en el hub (`HeldSends`).
$held = ['conversation' => $cnv, 'client' => '[0-9a-fA-F-]{36}'];
Route::post('inbox/conversations/{conversation}/held', [HeldSendController::class, 'store'])->where('conversation', $cnv)->middleware('throttle:120,1,held');
Route::post('inbox/conversations/{conversation}/held/{client}/release', [HeldSendController::class, 'release'])->where($held)->middleware('throttle:240,1,held-out');
Route::post('inbox/conversations/{conversation}/held/{client}/undo', [HeldSendController::class, 'undo'])->where($held)->middleware('throttle:240,1,held-out');

// «Borrar este archivo» (0.88.0, §8.2): una foto o un documento del cliente, con el motivo (`EraseClientFile`).
$file = ['conversation' => $cnv, 'message' => 'msg_[0-9A-Z]{26}'];
Route::get('inbox/conversations/{conversation}/messages/{message}/erase', [EraseFileController::class, 'show'])->where($file)->middleware('throttle:60,1,erase');
Route::post('inbox/conversations/{conversation}/messages/{message}/erase', [EraseFileController::class, 'store'])->where($file)->middleware('throttle:30,1,erase-do');

// «Buscar en este chat» (0.88.0, §8.3): qué mensajes y notas lo tienen (`ChatSearch`) y llegar de una vez a uno viejo (`ChatStretch`).
Route::post('inbox/conversations/{conversation}/search', [ChatSearchController::class, 'search'])->where('conversation', $cnv)->middleware('throttle:60,1,chat-search');
Route::get('inbox/conversations/{conversation}/stretch', [ChatSearchController::class, 'stretch'])->where('conversation', $cnv)->middleware('throttle:120,1,chat-stretch');

// «Métricas → Calidad» (0.88.0, §7): cómo atiende cada persona, los comentarios, «Esta nota no cuenta» y las revisiones.
Route::prefix('inbox/quality')->where(['score' => 'acs_[0-9A-Z]{26}', 'user' => 'usr_[0-9A-Z]{26}'])->group(function (): void {
    Route::get('/', [TeamQualityController::class, 'index'])->middleware('throttle:120,1,quality');
    Route::get('people/{user}/chats', [TeamQualityController::class, 'chats'])->middleware('throttle:120,1,quality');
    Route::get('comments', [TeamQualityController::class, 'comments'])->middleware('throttle:120,1,quality');
    Route::put('settings', [TeamQualityController::class, 'settings'])->middleware('throttle:30,1,quality-do');
    Route::get('scores/{score}', [TeamQualityController::class, 'show'])->middleware('throttle:120,1,quality');
    Route::middleware('throttle:60,1,quality-do')->group(function (): void {
        Route::put('scores/{score}/comment', [TeamQualityController::class, 'comment']);
        Route::delete('scores/{score}/comment', [TeamQualityController::class, 'uncomment']);
        Route::put('scores/{score}/reply', [TeamQualityController::class, 'reply']);
        Route::put('scores/{score}/counted', [TeamQualityController::class, 'counted']);
        Route::post('scores/{score}/recheck', [TeamQualityController::class, 'recheck']);
        Route::post('scores/{score}/recheck/keep', [TeamQualityController::class, 'keep']);
    });
});

// «Otros correos» (0.96.0, docs/diseno/correo-que-entra.md §3): los que llegaron y no son un chat, y lo que se dijo de cada dirección.
$iem = 'iem_[0-9A-Z]{26}';
Route::get('inbox/other-mail', [OtherMailController::class, 'index'])->middleware('throttle:120,1,igr-other-mail');
Route::get('inbox/other-mail/{email}', [OtherMailController::class, 'show'])->where('email', $iem);
Route::post('inbox/other-mail/{email}/chat', [OtherMailController::class, 'chat'])->where('email', $iem)->middleware('throttle:60,1,igr-other-mail-chat');
Route::post('inbox/conversations/{conversation}/not-chat', [OtherMailController::class, 'notChat'])->where('conversation', $cnv)->middleware('throttle:60,1,igr-not-chat');
Route::get('inbox/mail-senders', [OtherMailController::class, 'senders']);
Route::delete('inbox/mail-senders/{sender}', [OtherMailController::class, 'forget'])->where('sender', 'ims_[0-9A-Z]{26}');

// Un correo como venía (0.96.0, docs/diseno/correo-que-entra.md §4): la página, limpia, y para descargarlo.
$mail = ['conversation' => $cnv, 'message' => 'msg_[0-9A-Z]{26}'];
Route::get('inbox/conversations/{conversation}/messages/{message}/original', [MailOriginalController::class, 'show'])->where($mail)->middleware('throttle:120,1,igr-mail-original');
Route::post('inbox/conversations/{conversation}/mail-preview', [MailOriginalController::class, 'preview'])->where('conversation', $cnv)->middleware('throttle:120,1,igr-mail-preview');
Route::get('inbox/conversations/{conversation}/messages/{message}/original.eml', [MailOriginalController::class, 'download'])->where($mail)->middleware('throttle:60,1,igr-mail-eml');

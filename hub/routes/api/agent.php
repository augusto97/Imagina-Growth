<?php

use App\Domain\Intelligence\Ai\Agent\Http\AgentActionController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentApprovalController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentConfigController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentFrictionController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentLessonController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentPermissionController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentProcedureController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentProfileController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentProposalController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentQualityController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentQuestionController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentReplyController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentReviewController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentSettingsController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentTestController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentTrainingController;
use App\Domain\Intelligence\Ai\Agent\Http\AppActionController;
use App\Domain\Intelligence\Ai\Agent\Http\FollowUpController;
use App\Domain\Intelligence\Ai\Agent\Http\SheetActionController;
use App\Domain\Intelligence\Ai\Agent\Http\TeamQuestionController;
use App\Domain\Knowledge\Http\KnowledgeController;
use Illuminate\Support\Facades\Route;

/*
 * Agente de ventas con IA (M11, inteligencia.md §6.7). Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('agent/settings', [AgentSettingsController::class, 'show']);
Route::put('agent/settings', [AgentSettingsController::class, 'update']);
Route::post('agent/sandbox', [AgentSettingsController::class, 'sandbox'])->middleware('throttle:30,1');
Route::get('agent/review', [AgentReviewController::class, 'index']);
Route::get('agent/turns/{turn}', [AgentReviewController::class, 'show'])->where('turn', 'agt_[0-9A-Z]{26}');
Route::put('agent/turns/{turn}/review', [AgentReviewController::class, 'review'])->where('turn', 'agt_[0-9A-Z]{26}');
// Desde el chat (0.87.0, inteligencia.md §6.25): en qué se basó cada respuesta de la IA, corregirla, comprobar que nada empeoró y deshacer.
Route::prefix('agent/turns/{turn}')->where(['turn' => 'agt_[0-9A-Z]{26}', 'message' => 'atm_[0-9A-Z]{26}'])->group(function () {
    Route::get('basis', [AgentReplyController::class, 'basis']);
    Route::get('correction', [AgentReplyController::class, 'correction']);
    Route::post('correction', [AgentReplyController::class, 'propose'])->middleware('throttle:20,1');
    Route::post('correction/{message}/apply', [AgentReplyController::class, 'apply'])->middleware('throttle:30,1');
    Route::post('correction/{message}/check', [AgentReplyController::class, 'check'])->middleware('throttle:10,1');
    Route::post('correction/{message}/undo', [AgentReplyController::class, 'undo'])->middleware('throttle:30,1');
    Route::post('correction/{message}/dismiss', [AgentReplyController::class, 'dismiss']);
});
// El estudio del agente (0.10.0): desempeño y «Corregir y enseñar».
Route::get('agent/performance', [AgentReviewController::class, 'performance']);
// Seguimiento automático (0.73.0): lo que logró y el siguiente de cada chat.
Route::get('agent/follow-ups', [FollowUpController::class, 'index']);
Route::get('agent/today', [AgentReviewController::class, 'today']);
Route::post('agent/turns/{turn}/teach', [AgentReviewController::class, 'teach'])->where('turn', 'agt_[0-9A-Z]{26}')->middleware('throttle:30,1');
// «Lo que aprendió» (0.12.0): las lecciones que sacó del equipo y las que le enseñaron.
Route::get('agent/lessons', [AgentLessonController::class, 'index']);
Route::post('agent/lessons', [AgentLessonController::class, 'store'])->middleware('throttle:30,1');
Route::patch('agent/lessons/{lesson}', [AgentLessonController::class, 'update'])->where('lesson', 'agl_[0-9A-Z]{26}');
// «Te pregunta» (0.13.0): lo que el agente le pregunta al dueño para mejorar.
Route::get('agent/questions', [AgentQuestionController::class, 'index']);
Route::post('agent/questions/review', [AgentQuestionController::class, 'review'])->middleware('throttle:10,1');
Route::post('agent/questions/{question}/answer', [AgentQuestionController::class, 'answer'])->where('question', 'aqs_[0-9A-Z]{26}')->middleware('throttle:60,1');
Route::post('agent/questions/{question}/dismiss', [AgentQuestionController::class, 'dismiss'])->where('question', 'aqs_[0-9A-Z]{26}');
// «Lo que más te frena» (0.89.0, docs/diseno/se-mantiene-solo.md §6): se contesta arriba, en `agent/questions/{question}/answer`.
Route::get('agent/frictions', [AgentFrictionController::class, 'index']);
Route::get('agent/frictions/{friction}/chats', [AgentFrictionController::class, 'chats'])->where('friction', '(aqs|bs)_[0-9A-Z]{26}');
Route::get('agent/frictions/{question}/check', [AgentFrictionController::class, 'checked'])->where('question', 'aqs_[0-9A-Z]{26}');
Route::post('agent/frictions/{question}/check', [AgentFrictionController::class, 'check'])->where('question', 'aqs_[0-9A-Z]{26}')->middleware('throttle:10,1');

// Ordena lo que sabe (0.14.0, inteligencia.md §6.11).
Route::get('agent/proposals', [AgentProposalController::class, 'index']);
Route::post('agent/proposals/review', [AgentProposalController::class, 'review'])->middleware('throttle:10,1');
Route::post('agent/proposals/{proposal}/apply', [AgentProposalController::class, 'apply'])->where('proposal', 'akp_[0-9A-Z]{26}')->middleware('throttle:60,1');
Route::post('agent/proposals/{proposal}/dismiss', [AgentProposalController::class, 'dismiss'])->where('proposal', 'akp_[0-9A-Z]{26}');
Route::post('agent/knowledge/check', [AgentProposalController::class, 'check'])->middleware('throttle:30,1');

// «Entrenar» (0.38.0, inteligencia.md §6.20): el chat donde el agente aprende de una persona del equipo.
$atm = 'atm_[0-9A-Z]{26}';
Route::get('agent/training', [AgentTrainingController::class, 'show']);
Route::post('agent/training', [AgentTrainingController::class, 'start'])->middleware('throttle:30,1');
Route::post('agent/training/{training}/messages', [AgentTrainingController::class, 'message'])->where('training', 'ats_[0-9A-Z]{26}')->middleware('throttle:20,1');
Route::post('agent/training/messages/{message}/apply', [AgentTrainingController::class, 'apply'])->where('message', $atm)->middleware('throttle:60,1');
Route::post('agent/training/messages/{message}/dismiss', [AgentTrainingController::class, 'dismiss'])->where('message', $atm);

// Procedimientos (0.17.0, inteligencia.md §6.14): se editan en el borrador; las propuestas de la IA esperan en «Por revisar».
$apr = 'apr_[0-9A-Z]{26}';
Route::get('agent/procedures', [AgentProcedureController::class, 'index']);
Route::get('agent/procedures/templates', [AgentProcedureController::class, 'templates']);
Route::get('agent/procedures/suggestions', [AgentProcedureController::class, 'suggestions']);
Route::post('agent/procedures', [AgentProcedureController::class, 'store'])->middleware('throttle:60,1');
Route::post('agent/procedures/from-template', [AgentProcedureController::class, 'fromTemplate'])->middleware('throttle:60,1');
Route::post('agent/procedures/suggest', [AgentProcedureController::class, 'suggest'])->middleware('throttle:5,1');
Route::post('agent/procedures/from-chat', [AgentProcedureController::class, 'fromChat'])->middleware('throttle:10,1');
Route::put('agent/procedures/{procedure}', [AgentProcedureController::class, 'update'])->where('procedure', $apr);
Route::post('agent/procedures/{procedure}/status', [AgentProcedureController::class, 'status'])->where('procedure', $apr);
Route::delete('agent/procedures/{procedure}', [AgentProcedureController::class, 'destroy'])->where('procedure', $apr);
Route::post('agent/procedures/{procedure}/restore', [AgentProcedureController::class, 'restore'])->where('procedure', $apr);
Route::post('agent/procedures/{procedure}/accept', [AgentProcedureController::class, 'accept'])->where('procedure', $apr);
Route::post('agent/procedures/{procedure}/dismiss', [AgentProcedureController::class, 'dismiss'])->where('procedure', $apr);

// Borrador y publicar (0.17.0): lo que falta publicar, «Publicar», «Descartar cambios» y «Revisar» las instrucciones.
Route::get('agent/config', [AgentConfigController::class, 'show']);
Route::post('agent/config/publish', [AgentConfigController::class, 'publish'])->middleware('throttle:30,1');
Route::post('agent/config/discard', [AgentConfigController::class, 'discard'])->middleware('throttle:30,1');
Route::post('agent/instructions/review', [AgentConfigController::class, 'reviewInstructions'])->middleware('throttle:10,1');
// Historial (0.18.0, inteligencia.md §6.15): las versiones, lo que trae cada una, «Volver a esta versión» y «Deshacer».
$agv = 'agv_[0-9A-Z]{26}';
Route::get('agent/config/versions', [AgentConfigController::class, 'versions']);
Route::get('agent/config/versions/{version}', [AgentConfigController::class, 'version'])->where('version', $agv);
Route::post('agent/config/versions/{version}/restore', [AgentConfigController::class, 'restore'])->where('version', $agv)->middleware('throttle:30,1');
Route::post('agent/config/versions/{version}/undo', [AgentConfigController::class, 'undo'])->where('version', $agv)->middleware('throttle:30,1');

// Casos de prueba y simulaciones (0.18.0): crear, sugerir, correr y «Probar antes de publicar».
$atc = 'atc_[0-9A-Z]{26}';
Route::get('agent/tests', [AgentTestController::class, 'index']);
Route::post('agent/tests', [AgentTestController::class, 'store'])->middleware('throttle:60,1');
Route::post('agent/tests/draft-from-chat', [AgentTestController::class, 'draftFromChat'])->middleware('throttle:30,1');
Route::post('agent/tests/suggest', [AgentTestController::class, 'suggest'])->middleware('throttle:5,1');
Route::post('agent/tests/run', [AgentTestController::class, 'run'])->middleware('throttle:10,1');
Route::get('agent/tests/runs', [AgentTestController::class, 'runs']);
Route::get('agent/tests/runs/{run}', [AgentTestController::class, 'showRun'])->where('run', 'atr_[0-9A-Z]{26}');
Route::put('agent/tests/{case}', [AgentTestController::class, 'update'])->where('case', $atc);
Route::delete('agent/tests/{case}', [AgentTestController::class, 'destroy'])->where('case', $atc);
Route::post('agent/tests/{case}/accept', [AgentTestController::class, 'accept'])->where('case', $atc);
Route::post('agent/tests/{case}/dismiss', [AgentTestController::class, 'dismiss'])->where('case', $atc);
Route::put('agent/quality/settings', [AgentTestController::class, 'settings']);
// La calidad de los chats (0.18.0): «Desempeño», «Qué cambió esta semana», «Experiencia» en «Por revisar» y los temas.
Route::get('agent/quality', [AgentQualityController::class, 'index']);
Route::get('agent/quality/trends', [AgentQualityController::class, 'trends'])->middleware('throttle:30,1');
Route::get('agent/quality/review', [AgentQualityController::class, 'review']);
Route::post('agent/quality/scores/{score}/review', [AgentQualityController::class, 'resolve'])->where('score', 'acs_[0-9A-Z]{26}');
Route::post('agent/quality/topics/{topic}/merge', [AgentQualityController::class, 'mergeTopic'])->where('topic', 'act_[0-9A-Z]{26}');

// «Lo que sabe» el agente (0.5.0, M11, inteligencia.md §6.8): ficha del negocio, biblioteca y preguntas sin responder.
Route::get('agent/knowledge', [KnowledgeController::class, 'show']);
Route::put('agent/knowledge/profile', [KnowledgeController::class, 'updateProfile']);
Route::post('agent/knowledge/sources', [KnowledgeController::class, 'store'])->middleware('throttle:60,1');
Route::get('agent/knowledge/sources/{source}', [KnowledgeController::class, 'sourceDetail'])->where('source', 'kns_[0-9A-Z]{26}');
Route::post('agent/knowledge/sources/{source}', [KnowledgeController::class, 'update'])->where('source', 'kns_[0-9A-Z]{26}');
Route::post('agent/knowledge/sources/{source}/resync', [KnowledgeController::class, 'resync'])->where('source', 'kns_[0-9A-Z]{26}')->middleware('throttle:30,1');
Route::delete('agent/knowledge/sources/{source}', [KnowledgeController::class, 'destroy'])->where('source', 'kns_[0-9A-Z]{26}');
Route::get('agent/knowledge/web-pages', [KnowledgeController::class, 'webPages'])->middleware('throttle:10,1');
Route::post('agent/knowledge/web-import', [KnowledgeController::class, 'importWeb'])->middleware('throttle:10,1');
Route::get('agent/knowledge/gaps', [KnowledgeController::class, 'gaps']);
Route::post('agent/knowledge/gaps/{gap}/answer', [KnowledgeController::class, 'answerGap'])->where('gap', 'kng_[0-9A-Z]{26}');
Route::post('agent/knowledge/gaps/{gap}/dismiss', [KnowledgeController::class, 'dismissGap'])->where('gap', 'kng_[0-9A-Z]{26}');

// Acciones propias y revisor (0.22.0, docs/diseno/acciones-revisor.md §3.4): ver con `ws.useInbox`; crear, editar,
// probar, activar, pausar y borrar con `ws.manageWorkspace`; el detalle de una ejecución con `ws.manageInbox`.
$aga = 'aga_[0-9A-Z]{26}';
Route::get('agent/actions', [AgentActionController::class, 'index']);
Route::post('agent/actions', [AgentActionController::class, 'store'])->middleware('throttle:60,1');
Route::get('agent/actions/runs/{run}', [AgentActionController::class, 'run'])->where('run', 'aar_[0-9A-Z]{26}');
Route::put('agent/actions/{action}', [AgentActionController::class, 'update'])->where('action', $aga);
Route::delete('agent/actions/{action}', [AgentActionController::class, 'destroy'])->where('action', $aga);
Route::post('agent/actions/{action}/test', [AgentActionController::class, 'test'])->where('action', $aga)->middleware('throttle:30,1');
Route::post('agent/actions/{action}/activate', [AgentActionController::class, 'activate'])->where('action', $aga);
Route::post('agent/actions/{action}/pause', [AgentActionController::class, 'pause'])->where('action', $aga);
Route::get('agent/actions/{action}/runs', [AgentActionController::class, 'runs'])->where('action', $aga);

// Las que usan una hoja del negocio (0.90.0, docs/diseno/conexiones-abiertas.md §2.3 y §2.4): `ws.manageWorkspace`.
Route::get('agent/sheet-actions/table', [SheetActionController::class, 'table'])->middleware('throttle:60,1');
Route::post('agent/sheet-actions/search', [SheetActionController::class, 'search'])->middleware('throttle:60,1');
Route::post('agent/sheet-actions/note', [SheetActionController::class, 'note'])->middleware('throttle:60,1');
Route::post('agent/sheet-actions/unnote', [SheetActionController::class, 'unnote'])->middleware('throttle:30,1');
Route::post('agent/sheet-actions', [SheetActionController::class, 'store'])->middleware('throttle:60,1');
Route::put('agent/sheet-actions/{action}', [SheetActionController::class, 'update'])->where('action', $aga);
Route::post('agent/actions/{action}/refresh', [SheetActionController::class, 'refresh'])->where('action', $aga)->middleware('throttle:20,1');

// Las listas para elegir de otras apps (0.90.0, docs/diseno/conexiones-abiertas.md §3): `ws.manageWorkspace`.
Route::get('agent/action-gallery', [AppActionController::class, 'index']);
Route::post('agent/app-actions/options', [AppActionController::class, 'options'])->middleware('throttle:60,1');
Route::post('agent/app-actions/test', [AppActionController::class, 'test'])->middleware('throttle:30,1');
Route::post('agent/app-actions', [AppActionController::class, 'store'])->middleware('throttle:60,1');
Route::put('agent/app-actions/{action}', [AppActionController::class, 'update'])->where('action', $aga);

// Un permiso por cada cosa que hace el agente (0.90.0, docs/diseno/conexiones-abiertas.md §5): sus acciones y lo que ya sabía hacer.
Route::get('agent/permissions', [AgentPermissionController::class, 'index']);
Route::put('agent/permissions/{what}', [AgentPermissionController::class, 'update'])->where('what', 'aga_[0-9A-Z]{26}|coupon|charge|quote|open_case|cancel_appointment|reschedule_appointment')->middleware('throttle:60,1');
// El revisor en el chat: aprobar, descartar o preparar otra respuesta (permisos del chat, InboxAccess).
$cnv = 'cnv_[0-9A-Z]{26}';
Route::post('inbox/conversations/{conversation}/ai-review/approve', [AgentApprovalController::class, 'approve'])->where('conversation', $cnv)->middleware('throttle:60,1');
Route::post('inbox/conversations/{conversation}/ai-review/discard', [AgentApprovalController::class, 'discard'])->where('conversation', $cnv)->middleware('throttle:60,1');
Route::post('inbox/conversations/{conversation}/ai-review/regenerate', [AgentApprovalController::class, 'regenerate'])->where('conversation', $cnv)->middleware('throttle:10,1');
// Lo que la IA le pregunta al equipo sin soltar el chat (0.87.0): contestarle. «Tomar el chat» usa `inbox/conversations/{id}/take`.
Route::post('inbox/conversations/{conversation}/ai-question/{question}/answer', [TeamQuestionController::class, 'answer'])
    ->where(['conversation' => $cnv, 'question' => 'atq_[0-9A-Z]{26}'])->middleware('throttle:60,1');
// Y lo que pide permiso para hacer (0.90.0): «Hacerlo» (con lo que se haya cambiado) o «No».
Route::post('inbox/conversations/{conversation}/ai-question/{question}/allow', [TeamQuestionController::class, 'allow'])
    ->where(['conversation' => $cnv, 'question' => 'atq_[0-9A-Z]{26}'])->middleware('throttle:60,1');
Route::post('inbox/conversations/{conversation}/ai-question/{question}/deny', [TeamQuestionController::class, 'deny'])
    ->where(['conversation' => $cnv, 'question' => 'atq_[0-9A-Z]{26}'])->middleware('throttle:60,1');

// Varios agentes por función (0.23.0, docs/diseno/varios-agentes.md §3.7): ver con `ws.useInbox`; crear, cambiar,
// borrar, pausar, ordenar y las reglas con `ws.manageInbox`. `order` va antes de `{agent}` (la clave `order` está reservada).
$agp = '[a-z0-9_]{2,32}';
Route::get('agent/agents', [AgentProfileController::class, 'index']);
Route::post('agent/agents', [AgentProfileController::class, 'store'])->middleware('throttle:60,1');
Route::put('agent/agents/order', [AgentProfileController::class, 'order']);
Route::get('agent/agents/{agent}', [AgentProfileController::class, 'show'])->where('agent', $agp);
Route::put('agent/agents/{agent}', [AgentProfileController::class, 'update'])->where('agent', $agp);
Route::delete('agent/agents/{agent}', [AgentProfileController::class, 'destroy'])->where('agent', $agp);
Route::post('agent/agents/{agent}/restore', [AgentProfileController::class, 'restore'])->where('agent', $agp);
Route::post('agent/agents/{agent}/pause', [AgentProfileController::class, 'pause'])->where('agent', $agp);
Route::post('agent/agents/{agent}/resume', [AgentProfileController::class, 'resume'])->where('agent', $agp);
Route::put('agent/routing', [AgentProfileController::class, 'routing']);
Route::post('agent/routing/simulate', [AgentProfileController::class, 'simulate'])->middleware('throttle:30,1');
// Cambiar a mano el agente de un chat (permisos del chat, InboxAccess).
Route::get('inbox/conversations/{conversation}/follow-up', [FollowUpController::class, 'show'])->where('conversation', $cnv);
Route::put('inbox/conversations/{conversation}/follow-up', [FollowUpController::class, 'update'])->where('conversation', $cnv)->middleware('throttle:60,1');
Route::put('inbox/conversations/{conversation}/ai-agent', [AgentProfileController::class, 'conversation'])->where('conversation', $cnv)->middleware('throttle:60,1');

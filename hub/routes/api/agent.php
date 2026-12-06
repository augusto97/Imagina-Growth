<?php

use App\Domain\Intelligence\Ai\Agent\Http\AgentLessonController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentProposalController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentQuestionController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentReviewController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentSettingsController;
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
// El estudio del agente (0.10.0): desempeño y «Corregir y enseñar».
Route::get('agent/performance', [AgentReviewController::class, 'performance']);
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

// Ordena lo que sabe (0.14.0, inteligencia.md §6.11).
Route::get('agent/proposals', [AgentProposalController::class, 'index']);
Route::post('agent/proposals/review', [AgentProposalController::class, 'review'])->middleware('throttle:10,1');
Route::post('agent/proposals/{proposal}/apply', [AgentProposalController::class, 'apply'])->where('proposal', 'akp_[0-9A-Z]{26}')->middleware('throttle:60,1');
Route::post('agent/proposals/{proposal}/dismiss', [AgentProposalController::class, 'dismiss'])->where('proposal', 'akp_[0-9A-Z]{26}');
Route::post('agent/knowledge/check', [AgentProposalController::class, 'check'])->middleware('throttle:30,1');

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

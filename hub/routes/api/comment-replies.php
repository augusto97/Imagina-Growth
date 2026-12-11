<?php

use App\Domain\Messaging\Http\Api\CommentRepliesController;
use Illuminate\Support\Facades\Route;

// 0.32.0, C12: comentarios de Instagram y Facebook al chat, reglas de una cuenta (incluido en /api/w/{workspace}).
Route::get('channels/{channel}/comment-replies', [CommentRepliesController::class, 'show']);
Route::put('channels/{channel}/comment-replies', [CommentRepliesController::class, 'update']);

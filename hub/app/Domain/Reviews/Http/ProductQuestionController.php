<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Http;

use App\Domain\Commerce\Models\Product;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Recommendations\Queries\OnsiteCommerceStats;
use App\Domain\Reviews\Models\ProductQuestion;
use App\Domain\Reviews\Support\ProductQa;
use App\Domain\Reviews\Support\ProductQaPolish;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Preguntas y respuestas de la ficha (0.56.0, modulos.md M15): Reseñas → Preguntas y «Guardar como pregunta de un
 * producto» en la bandeja.
 *
 * Ver: viewDashboards. Guardar un borrador desde el chat: useInbox (o manageMarketing). Publicar, editar, ordenar, esconder
 * y borrar: manageMarketing. «Pulir con IA»: useAi. Cada cambio que toca la lista publicada de un producto la manda a la
 * ficha (`ProductQa::changed`).
 */
final class ProductQuestionController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET reviews/questions[?product=prd_…&status=]: las preguntas agrupadas por producto, el más reciente primero. */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate([
            'product' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', Rule::in(ProductQuestion::STATUSES)],
        ]);
        $productId = isset($data['product']) ? PrefixedId::decode(Product::ID_PREFIX, (string) $data['product']) : null;
        $questions = ProductQuestion::query()
            ->when(isset($data['product']), fn ($q) => $q->where('product_id', $productId ?? '-'))
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->orderBy('position')->orderBy('created_at')->limit(2000)->get();
        $products = Product::query()->whereIn('id', $questions->pluck('product_id')->unique()->values()->all())->get()->keyBy('id');

        $groups = $questions->groupBy('product_id')->map(function (Collection $list, string $id) use ($products): array {
            $product = $products->get($id);

            return [
                'product' => $product instanceof Product ? self::product($product) : ['id' => PrefixedId::encode(Product::ID_PREFIX, $id), 'name' => __('Producto borrado'), 'deleted' => true],
                'published' => $list->where('status', 'published')->count(),
                'questions' => $list->map(fn (ProductQuestion $q) => $this->present($q))->values()->all(),
                'updated_at' => $list->max(fn (ProductQuestion $q) => $q->updated_at?->toIso8601String()),
            ];
        })->sortByDesc('updated_at')->values()->all();

        return response()->json(['data' => $groups, 'meta' => $this->meta()]);
    }

    /** GET reviews/questions/products?q=: productos publicados para elegir (el chat y «Nueva pregunta»). */
    public function products(Request $request): JsonResponse
    {
        abort_unless(Gate::any(['ws.useInbox', 'ws.viewDashboards']), 403);
        $q = trim((string) $request->query('q', ''));
        $rows = Product::query()->whereNull('deleted_at')->where('status', 'publish')->whereNull('parent_external_id')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%')->orWhere('sku', $q)))
            ->orderByDesc('purchases_30d')->limit(12)->get();
        $counts = ProductQuestion::query()->whereIn('product_id', $rows->pluck('id')->all())->where('status', 'published')
            ->groupBy('product_id')->selectRaw('product_id, COUNT(*) AS n')->pluck('n', 'product_id');

        return response()->json(['data' => $rows->map(fn (Product $p) => self::product($p) + ['published' => (int) ($counts[$p->id] ?? 0)])->values()->all()]);
    }

    /** POST reviews/questions {product_id, question, answer?, status?, conversation_id?, message_id?} */
    public function store(Request $request, RecordAuditLog $audit): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'string', 'max:40'],
            'question' => ['required', 'string', 'max:3000'],
            'answer' => ['nullable', 'string', 'max:5000'],
            'status' => ['nullable', Rule::in(['draft', 'published'])],
            'conversation_id' => ['nullable', 'string', 'max:40'],
            'message_id' => ['nullable', 'string', 'max:40'],
        ]);
        $status = (string) ($data['status'] ?? 'draft');
        if ($status === 'published') {
            Gate::authorize('ws.manageMarketing');
        } else {
            abort_unless(Gate::any(['ws.useInbox', 'ws.manageMarketing']), 403);
        }
        $product = Product::findByPublicId((string) $data['product_id']);
        abort_if($product === null || $product->getAttribute('deleted_at') !== null, 404);
        [$question, $answer] = $this->texts($data['question'], $data['answer'] ?? null);
        [$conversationId, $messageId] = $this->origin($request, $data['conversation_id'] ?? null, $data['message_id'] ?? null);
        if ($status === 'published') {
            $this->assertPublishable($product->id, $answer, null);
        }

        $saved = DB::transaction(function () use ($product, $question, $answer, $status, $conversationId, $messageId, $request): ProductQuestion {
            $position = (int) ProductQuestion::query()->where('product_id', $product->id)->lockForUpdate()->max('position');

            return ProductQuestion::query()->create([
                'site_id' => $product->getAttribute('site_id'),
                'product_id' => $product->id,
                'question' => $question,
                'answer' => $answer,
                'status' => $status,
                'position' => $position + 1,
                'source' => $conversationId !== null ? 'chat' : 'manual',
                'conversation_id' => $conversationId,
                'message_id' => $messageId,
                'created_by' => (string) $request->user()?->getAuthIdentifier() ?: null,
            ]);
        });
        if ($status === 'published') {
            ProductQa::changed($saved->workspace_id, $product->id);
            $audit->handle('reviews.question_published', $saved, ['product_id' => $product->publicId()], $saved->workspace_id);
        }

        return response()->json($this->present($saved), 201);
    }

    /** PUT reviews/questions/{pq} {question?, answer?, status?} */
    public function update(Request $request, string $question, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($question);
        $data = $request->validate([
            'question' => ['sometimes', 'string', 'max:3000'],
            'answer' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'status' => ['sometimes', Rule::in(ProductQuestion::STATUSES)],
        ]);
        [$text, $answer] = $this->texts($data['question'] ?? $model->question, array_key_exists('answer', $data) ? $data['answer'] : $model->answer);
        $before = $model->status;
        $status = (string) ($data['status'] ?? $before);
        if ($status === 'published') {
            $this->assertPublishable($model->product_id, $answer, $model->id);
        }
        $model->forceFill(['question' => $text, 'answer' => $answer, 'status' => $status]);
        $touchesPage = $model->isDirty() && ($before === 'published' || $status === 'published');
        $model->save();
        if ($touchesPage) {
            ProductQa::changed($model->workspace_id, $model->product_id);
        }
        if ($status === 'published' && $before !== 'published') {
            $audit->handle('reviews.question_published', $model, ['product_id' => PrefixedId::encode(Product::ID_PREFIX, $model->product_id)], $model->workspace_id);
        }

        return response()->json($this->present($model));
    }

    /** DELETE reviews/questions/{pq} */
    public function destroy(string $question, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($question);
        $model->delete();
        if ($model->status === 'published') {
            ProductQa::changed($model->workspace_id, $model->product_id);
        }
        $audit->handle('reviews.question_deleted', $model, ['product_id' => PrefixedId::encode(Product::ID_PREFIX, $model->product_id), 'status' => $model->status], $model->workspace_id);

        return response()->json(['ok' => true]);
    }

    /** POST reviews/questions/reorder {product_id, ids[]}: el orden en la ficha; las que no vienen quedan al final. */
    public function reorder(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate([
            'product_id' => ['required', 'string', 'max:40'],
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['string', 'max:40', 'distinct'],
        ]);
        $productId = PrefixedId::decode(Product::ID_PREFIX, (string) $data['product_id']);
        $list = $productId === null ? collect() : ProductQuestion::query()->where('product_id', $productId)->orderBy('position')->orderBy('created_at')->get();
        abort_if($list->isEmpty(), 404);
        $order = array_flip(array_values(array_filter(array_map(fn ($id) => PrefixedId::decode(ProductQuestion::ID_PREFIX, (string) $id), $data['ids']))));
        $sorted = $list->sortBy(fn (ProductQuestion $q) => [$order[$q->id] ?? PHP_INT_MAX, $q->position])->values();
        $changedPublished = false;
        DB::transaction(function () use ($sorted, &$changedPublished): void {
            foreach ($sorted as $i => $q) {
                if ($q->position !== $i + 1) {
                    $changedPublished = $changedPublished || $q->status === 'published';
                    $q->forceFill(['position' => $i + 1])->save();
                }
            }
        });
        if ($changedPublished && $productId !== null) {
            ProductQa::changed($this->current->id(), $productId);
        }

        return response()->json(['data' => $sorted->map(fn (ProductQuestion $q) => $this->present($q))->all()]);
    }

    /**
     * POST reviews/questions/polish {question, answer?, product_id?} → {question, answer}: «Pulir con IA». Lo usa quien
     * atiende el chat (como la ayuda para redactar de la bandeja) o maneja marketing; el plan y el tope de IA los mira
     * `AiGateway`.
     */
    public function polish(Request $request, ProductQaPolish $polish): JsonResponse
    {
        abort_unless(Gate::any(['ws.useInbox', 'ws.manageMarketing']), 403);
        $data = $request->validate([
            'question' => ['required', 'string', 'max:3000'],
            'answer' => ['nullable', 'string', 'max:5000'],
            'product_id' => ['nullable', 'string', 'max:40'],
        ]);
        $product = isset($data['product_id']) ? Product::findByPublicId((string) $data['product_id']) : null;
        try {
            $out = $polish->polish($this->current->id(), (string) $data['question'], (string) ($data['answer'] ?? ''), (string) ($product?->getAttribute('name') ?? ''));
        } catch (AiUnavailable $e) {
            return response()->json(['message' => $e->getMessage() !== '' ? $e->getMessage() : __('La IA no está disponible ahora.')], 503);
        }
        if ($out === null) {
            return response()->json(['message' => __('La IA no pudo dejarla lista para la ficha sin datos personales ni cifras inventadas. Edítala a mano.')], 422);
        }

        return response()->json($out);
    }

    /**
     * La pregunta y la respuesta como van a la ficha (texto plano, sin espacios de sobra) y dentro de los límites.
     *
     * @return array{0: string, 1: string|null}
     */
    private function texts(mixed $question, mixed $answer): array
    {
        $q = ProductQa::plain(is_string($question) ? $question : '', ProductQa::MAX_QUESTION + 1);
        $a = ProductQa::plain(is_string($answer) ? $answer : '', ProductQa::MAX_ANSWER + 1);
        $errors = [];
        if ($q === '') {
            $errors['question'] = __('Escribe la pregunta.');
        } elseif (mb_strlen($q) > ProductQa::MAX_QUESTION) {
            $errors['question'] = __('La pregunta puede tener hasta :max caracteres.', ['max' => ProductQa::MAX_QUESTION]);
        }
        if (mb_strlen($a) > ProductQa::MAX_ANSWER) {
            $errors['answer'] = __('La respuesta puede tener hasta :max caracteres.', ['max' => ProductQa::MAX_ANSWER]);
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$q, $a === '' ? null : $a];
    }

    /** Publicar pide respuesta y que la ficha no pase de 30 preguntas publicadas. */
    private function assertPublishable(string $productId, ?string $answer, ?string $except): void
    {
        if ($answer === null || $answer === '') {
            throw ValidationException::withMessages(['answer' => __('Escribe la respuesta antes de publicar.')]);
        }
        $published = ProductQuestion::query()->where('product_id', $productId)->where('status', 'published')
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except))->count();
        if ($published >= ProductQa::MAX_ITEMS) {
            throw ValidationException::withMessages(['status' => __('Esta ficha ya tiene :max preguntas publicadas. Oculta una antes de publicar otra.', ['max' => ProductQa::MAX_ITEMS])]);
        }
    }

    /**
     * De qué chat viene: un mensaje recibido de un chat que la persona puede ver. Si no, 422.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function origin(Request $request, mixed $conversation, mixed $message): array
    {
        if (! is_string($conversation) || $conversation === '') {
            return [null, null];
        }
        Gate::authorize('ws.useInbox');
        $conversationId = PrefixedId::decode(Conversation::ID_PREFIX, $conversation);
        $found = $conversationId === null ? null : app(InboxQuery::class)
            ->visible(Conversation::query(), (string) $request->user()?->getAuthIdentifier(), Gate::allows('ws.viewAllContacts'))->find($conversationId);
        if (! $found instanceof Conversation) {
            throw ValidationException::withMessages(['conversation_id' => __('Ese chat no existe o no lo puedes ver.')]);
        }
        $messageId = is_string($message) && $message !== '' ? PrefixedId::decode(Message::ID_PREFIX, $message) : null;
        if ($messageId !== null && ! Message::query()->whereKey($messageId)->where('conversation_id', $found->id)->where('direction', 'in')->exists()) {
            throw ValidationException::withMessages(['message_id' => __('Ese mensaje no es de este chat.')]);
        }

        return [$found->id, $messageId];
    }

    private function find(string $id): ProductQuestion
    {
        return ProductQuestion::findByPublicId($id) ?? abort(404);
    }

    /** @return array<string, mixed> */
    private function present(ProductQuestion $q): array
    {
        return [
            'id' => $q->publicId(),
            'product_id' => PrefixedId::encode(Product::ID_PREFIX, $q->product_id),
            'question' => $q->question,
            'answer' => $q->answer,
            'status' => $q->status,
            'position' => $q->position,
            'source' => $q->source,
            // Para abrir el chat de donde salió (solo a quien usa la bandeja).
            'conversation_id' => $q->conversation_id !== null && Gate::allows('ws.useInbox') ? PrefixedId::encode(Conversation::ID_PREFIX, $q->conversation_id) : null,
            'created_at' => $q->created_at?->toIso8601String(),
            'updated_at' => $q->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private static function product(Product $p): array
    {
        return [
            'id' => $p->publicId(),
            'name' => (string) $p->getAttribute('name'),
            'sku' => $p->getAttribute('sku'),
            'image' => $p->getAttribute('image_url'),
            'url' => $p->getAttribute('permalink'),
            'in_stock' => $p->getAttribute('stock_status') !== 'outofstock',
            'deleted' => $p->getAttribute('deleted_at') !== null || $p->getAttribute('status') !== 'publish',
        ];
    }

    /** @return array<string, mixed> */
    private function meta(): array
    {
        $workspace = $this->current->get();

        return [
            'enabled' => ProductQa::enabledFor($workspace),
            'plugin' => OnsiteCommerceStats::plugin(PluginRelease::PRODUCT_QA),
            'limits' => ['items' => ProductQa::MAX_ITEMS, 'question' => ProductQa::MAX_QUESTION, 'answer' => ProductQa::MAX_ANSWER],
            'ai_available' => Gate::any(['ws.useInbox', 'ws.manageMarketing']) && app(AiAvailability::class)->reason($workspace->id) === null,
        ];
    }
}

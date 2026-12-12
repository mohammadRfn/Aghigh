<?php

declare(strict_types=1);

namespace Modules\Catalog\Http\Controllers;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Catalog\Http\Resources\ProductResource;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Policies\CatalogPolicy;
use Modules\Catalog\Services\ProductQuery;
use Modules\Identity\Contracts\CurrentUser;

#[Group('Catalog admin')]
final class AdminProductIndexController
{
    /**
     * List products in any status (draft, active, archived). Admin only; private, no-store; never cached.
     *
     * Newest first (UUIDv7 keyset): `status`, `category` (uuid), `q` (3-100 characters, literal substring of
     * name or SKU), `per_page` (above the configured maximum is 422), `cursor` (from `meta.next_cursor`).
     * Items have the admin shape of GET /admin/products/{id} without `images` (use `primary_image`).
     */
    public function __invoke(Request $request, CurrentUser $actor, CatalogPolicy $policy): JsonResponse
    {
        $policy->authorize($actor); // authorization before validation, like every other admin route

        /** @var array{status?: string|null, category?: string|null, q?: string|null, per_page?: int|string|null, cursor?: string|null} $data */
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['draft', 'active', 'archived'])],
            'category' => ['nullable', 'uuid'],
            'q' => ['nullable', 'string', 'min:3', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('catalog.per_page_max')],
            'cursor' => ['nullable', 'string', 'max:64'],
        ]);
        $perPage = (int) ($data['per_page'] ?? config('catalog.per_page'));

        $query = Product::query()->with(ProductQuery::RELATIONS)->orderByDesc('id')->limit($perPage + 1);
        if (($data['status'] ?? null) !== null) {
            $query->where('status', $data['status']);
        }
        if (($data['category'] ?? null) !== null) {
            $query->where('category_id', strtolower($data['category']));
        }
        if (($data['q'] ?? null) !== null) {
            $needle = '%'.strtr(mb_strtolower(trim($data['q']), 'UTF-8'), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function (Builder $inner) use ($needle): void {
                $inner->whereRaw("lower(name) like ? escape '!'", [$needle])->orWhereRaw("lower(sku) like ? escape '!'", [$needle]);
            });
        }
        if (($data['cursor'] ?? null) !== null) {
            $query->where('id', '<', self::decodeCursor($data['cursor']));
        }

        $products = $query->get();
        $page = $products->take($perPage)->values();
        $last = $page->last();

        return response()->json([
            'data' => $page->map(function (Product $product) use ($request): array {
                $payload = (new ProductResource($product))->resolve($request);
                $payload['status'] = $product->status;
                $payload['category_id'] = $product->category_id;

                return $payload;
            })->all(),
            'meta' => [
                'per_page' => $perPage,
                'next_cursor' => $products->count() > $perPage && $last !== null ? self::encodeCursor((string) $last->id) : null,
            ],
        ]);
    }

    private static function encodeCursor(string $id): string
    {
        return rtrim(strtr(base64_encode($id), '+/', '-_'), '=');
    }

    private static function decodeCursor(string $raw): string
    {
        $id = base64_decode(strtr($raw, '-_', '+/'), true);
        if ($id === false || ! Str::isUuid($id)) {
            throw ValidationException::withMessages(['cursor' => ['The cursor is invalid.']]);
        }

        return strtolower($id);
    }
}

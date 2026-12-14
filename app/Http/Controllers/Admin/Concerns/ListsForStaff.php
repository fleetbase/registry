<?php

namespace App\Http\Controllers\Admin\Concerns;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the admin console's lists share: pages of 25 (100 at most), a search that matches what
 * was typed, and the `{data, meta}` envelope.
 */
trait ListsForStaff
{
    protected function perPage(Request $request, int $default = 25): int
    {
        return min(100, max(1, (int) $request->input('per_page', $default)));
    }

    /**
     * `where (a like %term% or b like %term% …)`, with `!` escaping the wildcards so `my_host`
     * and `50%` match as typed. `$exact` columns must equal the term (ids).
     *
     * @param  list<string>  $columns
     * @param  list<string>  $exact
     */
    protected function search(Builder $query, string $term, array $columns, array $exact = ['public_id']): Builder
    {
        $term = trim($term);
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        return $query->where(function (Builder $where) use ($columns, $exact, $term, $like) {
            foreach ($columns as $column) {
                $where->orWhereRaw("{$column} like ? escape '!'", [$like]);
            }
            foreach ($exact as $column) {
                $where->orWhere($column, $term);
            }
        });
    }

    /**
     * @param  array<int, mixed>  $data
     * @param  array<string, mixed>  $meta  added to the paging figures
     */
    protected function paged(LengthAwarePaginator $page, array $data, array $meta = []): JsonResponse
    {
        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ] + $meta,
        ]);
    }
}

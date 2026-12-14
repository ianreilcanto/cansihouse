<?php

namespace App\Http\Controllers;

use Illuminate\Pagination\LengthAwarePaginator;

class MasterDataPage
{
    public static function response(LengthAwarePaginator $page): array
    {
        return [
            'data' => $page->items(),
            'links' => ['first' => $page->url(1), 'last' => $page->url($page->lastPage()),
                'prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()],
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total()],
        ];
    }
}

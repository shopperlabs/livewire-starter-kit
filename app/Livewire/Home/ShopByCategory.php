<?php

declare(strict_types=1);

namespace App\Livewire\Home;

use App\Models\Category;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Component;

final class ShopByCategory extends Component
{
    public const int CACHE_TTL = 7200;

    /** @return Collection<int, Category> */
    #[Computed]
    public function categories(): Collection
    {
        $ids = Cache::remember(
            key: 'home.category_ids',
            ttl: fn (array $ids): int => $ids === [] ? 10 : self::CACHE_TTL,
            callback: fn (): array => Category::query()
                ->whereNull('parent_id')
                ->where('is_enabled', true)
                ->has('products')
                ->withCount(['products' => fn ($query) => $query->whereNull(shopper_table('products').'.deleted_at')])
                ->orderByDesc('products_count')
                ->limit(8)
                ->get()
                ->modelKeys(),
        );

        return Category::query()
            ->with('media')
            ->findMany($ids)
            ->sortBy(fn (Category $category): int => array_search($category->id, $ids, true))
            ->values();
    }

    public function render(): View
    {
        return view('pages.home.shop-by-category');
    }
}

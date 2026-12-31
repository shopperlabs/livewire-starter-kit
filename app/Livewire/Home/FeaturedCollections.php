<?php

declare(strict_types=1);

namespace App\Livewire\Home;

use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Shopper\Core\Models\Collection;

final class FeaturedCollections extends Component
{
    public const int CACHE_TTL = 7200;

    /** @return EloquentCollection<int, Collection> */
    #[Computed]
    public function collections(): EloquentCollection
    {
        $ids = Cache::remember(
            key: 'home.collection_ids',
            ttl: fn (array $ids): int => $ids === [] ? 10 : self::CACHE_TTL,
            callback: fn (): array => Collection::query()
                ->has('products')
                ->withCount('products')
                ->orderByDesc('products_count')
                ->limit(3)
                ->get()
                ->modelKeys(),
        );

        return Collection::query()
            ->with('media')
            ->findMany($ids)
            ->sortBy(fn (Collection $collection): int => array_search($collection->id, $ids, true))
            ->values();
    }

    public function render(): View
    {
        return view('pages.home.featured-collections');
    }
}

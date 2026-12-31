<?php

declare(strict_types=1);

namespace App\Livewire;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Shopper\Core\Models\Category;

final class StoreHeader extends Component
{
    /** @return Collection<int, Category> */
    #[Computed]
    public function categories(): Collection
    {
        return Category::query()
            ->scopes('enabled')
            ->whereNull('parent_id')
            ->orderBy('position')
            ->take(4)
            ->get(['id', 'name', 'slug']);
    }

    public function render(): View
    {
        return view('livewire.store-header');
    }
}

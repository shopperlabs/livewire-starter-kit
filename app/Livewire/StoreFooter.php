<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Models\Category;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

final class StoreFooter extends Component
{
    /** @return Collection<int, Category> */
    #[Computed]
    public function categories(): Collection
    {
        return Category::query()
            ->scopes('enabled')
            ->whereNull('parent_id')
            ->orderBy('position')
            ->take(6)
            ->get(['id', 'name', 'slug']);
    }

    public function render(): View
    {
        return view('livewire.store-footer');
    }
}

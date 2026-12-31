<?php

declare(strict_types=1);

namespace App\Livewire\Pages;

use App\Models\Category;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

final class CategoryIndex extends Component
{
    #[Computed]
    public function categories(): Collection
    {
        return Category::query()
            ->scopes('enabled')
            ->whereNull('parent_id')
            ->with('media')
            ->withCount(['products' => fn ($query) => $query->whereNull(shopper_table('products').'.deleted_at')])
            ->orderBy('position')
            ->get();
    }

    public function render(): View
    {
        return view('pages.shop.categories')
            ->title(__('Categories'));
    }
}

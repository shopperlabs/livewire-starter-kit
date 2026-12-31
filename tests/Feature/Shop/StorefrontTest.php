<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Shopper\Core\Models\Collection;

it('renders the public storefront pages', function (string $route): void {
    $this->get(route($route))->assertOk();
})->with(['home', 'shop.index', 'shop.categories', 'shop.search', 'shop.cart']);

it('shows a published product with its price', function (): void {
    $this->get(route('shop.product', $this->product))
        ->assertOk()
        ->assertSee($this->product->name)
        ->assertSee(shopper_money_format(2500, 'USD'));
});

it('hides an unpublished product', function (): void {
    $draft = Product::factory()->standard()->create(['is_visible' => false]);

    $this->get(route('shop.product', $draft))->assertNotFound();
});

it('lists the products of a category', function (): void {
    $category = Category::factory()->create(['is_enabled' => true, 'slug' => 'phones']);
    $this->product->categories()->attach($category);

    $this->get(route('shop.category', $category))
        ->assertOk()
        ->assertSee($this->product->name);
});

it('finds products by name', function (): void {
    $this->get(route('shop.search', ['q' => $this->product->name]))
        ->assertOk()
        ->assertSee($this->product->name);
});

it('flags a product without stock as out of stock', function (): void {
    $this->product->mutateStock($this->inventory->id, -100);

    Livewire\Livewire::test(App\Livewire\Pages\ProductShow::class, ['product' => $this->product->refresh()])
        ->assertSet('outOfStock', true)
        ->assertSee(__('Out of stock'));
});

it('sorts the products of a collection by name', function (): void {
    $collection = Collection::factory()->create(['type' => Shopper\Core\Enum\CollectionType::Manual, 'published_at' => now()->subDay()]);
    $collection->products()->attach($this->product);

    Livewire\Livewire::test(App\Livewire\Pages\CollectionShow::class, ['collection' => $collection])
        ->set('sort', 'name')
        ->assertSee($this->product->name);
});

it('renders the catalog again from a cache that refuses PHP objects', function (string $route, array $names): void {
    config(['cache.default' => 'array', 'cache.stores.array.serialize' => true, 'cache.serializable_classes' => false]);
    Cache::forgetDriver('array');
    app()->forgetScopedInstances();
    $this->product->update(['featured' => true]);
    $category = Category::factory()->create(['is_enabled' => true, 'slug' => 'phones']);
    $collection = Collection::factory()->create();
    $category->products()->attach($this->product);
    $collection->products()->attach($this->product);

    foreach (['first', 'second'] as $visit) {
        $page = $this->get(route($route))->assertOk();

        foreach ($names as $name) {
            $page->assertSee(compact('category', 'collection')[$name]->name);
        }
    }
})->with([
    ['home', ['category', 'collection']],
    ['shop.index', ['category']],
    ['shop.categories', ['category']],
]);

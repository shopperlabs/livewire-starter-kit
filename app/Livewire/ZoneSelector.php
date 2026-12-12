<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Actions\GetCountriesByZone;
use App\Actions\ZoneSessionManager;
use App\Concerns\HandlesCartConflicts;
use App\DTO\CountryByZoneData;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Shopper\Cart\CartSessionManager;

final class ZoneSelector extends Component
{
    use HandlesCartConflicts;

    public bool $showModal = false;

    public function mount(): void
    {
        if (! ZoneSessionManager::checkSession()) {
            $countries = $this->countries;

            if ($countries->count() === 1) {
                ZoneSessionManager::setSession($countries->first());
            } else {
                $this->showModal = $countries->isNotEmpty();
            }
        }
    }

    /**
     * @return Collection<int, CountryByZoneData>
     */
    #[Computed]
    public function countries(): Collection
    {
        return resolve(GetCountriesByZone::class)->handle();
    }

    public function selectZone(int $countryId): void
    {
        /** @var CountryByZoneData $selectedZone */
        $selectedZone = $this->countries->firstWhere('countryId', $countryId);

        if (! $selectedZone) {
            return;
        }

        if ($selectedZone->countryId !== ZoneSessionManager::getSession()?->countryId) {
            $cart = resolve(CartSessionManager::class)->current();

            if ($cart) {
                ZoneSessionManager::moveCart($cart, $selectedZone);
            }

            ZoneSessionManager::setSession($selectedZone);
        }

        $this->showModal = false;

        $this->redirect(request()->header('Referer', route('home')), navigate: true);
    }

    public function openSelector(): void
    {
        $this->showModal = true;
    }

    public function render(): View
    {
        return view('livewire.zone-selector');
    }
}

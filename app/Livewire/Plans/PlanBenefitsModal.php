<?php

namespace App\Livewire\Plans;

use App\Enums\ServiceCategory;
use App\Models\Plan;
use App\Models\PlanBenefit;
use App\Models\Coupon;
use App\Models\Policy;
use App\Models\PolicyService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\Attributes\On;

class PlanBenefitsModal extends Component
{
    public ?int $planId = null;
    public ?int $selectedBenefitId = null;

    public $availableServices = [];
    public $availableCoupons = [];
    public $benefits = [];
    
    public $events = [];

    public function render()
    {
        return view('livewire.plans.plan-benefits-modal');
    }

    public function mount()
    {
        $this->availableCoupons = [];
    }

    #[On('editBenefits')]
    public function editBenefits($planId)
    {
        $this->planId = $planId;
        $this->selectedBenefitId = null;
        $this->resetValidation();

        $this->loadBenefitsAvailable();

        $this->dispatch('open-plan-benefits-modal');
    }

    public function addBenefit()
    {
        if (! $this->selectedBenefitId || ! $this->planId) {
            return;
        }

        $plan = Plan::findOrFail($this->planId);
        $allowedCategory = $plan->allowedServiceCategory();

        $coupon = $this->eligibleCouponsQuery($allowedCategory)
            ->whereKey($this->selectedBenefitId)
            ->first();

        if (! $coupon) {
            throw ValidationException::withMessages([
                'selectedBenefitId' => 'El cupón seleccionado no corresponde al tipo de membresía del plan.',
            ]);
        }

        PlanBenefit::firstOrCreate([
            'plan_id' => $this->planId,
            'coupon_id' => $coupon->id,
        ]);

        $currPolicies = Policy::where([
            ['plan_id', $this->planId], 
            ['status', 'Active']
        ])->get();
        foreach ($currPolicies as $policy) {
            PolicyService::firstOrCreate([
                'policy_id' => $policy->id,
                'coupon_id' => $coupon->id,
            ], [
                'included' => 1,
            ]);
        }

        $this->selectedBenefitId = null;
        $this->resetValidation();
        $this->loadBenefitsAvailable();
    }

    public function updateBenefits()
    {
        $policyIds = Policy::where([
            ['plan_id', $this->planId],
            ['status', 'Active']
        ])->pluck('id');

        foreach ($this->benefits as $benefit)
        {
            $benefit->events = $this->events[$benefit->id] ?? null;
            $benefit->save();

            PolicyService::whereIn('policy_id', $policyIds)
                ->where('coupon_id', $benefit->coupon_id)
                ->update(['included' => $benefit->events]);
        }

        // Show success toast
        $this->dispatch('notify',
            type: 'success',
            content:'¡Plan de cobertura almacenado exitosamente!',
            duration: 4000
        );

        //close modal
        $this->dispatch('close-plan-benefits-modal');
    }

    public function delete($benefitId)
    {
        $pBenefit = PlanBenefit::whereKey($benefitId)->first();
        if($pBenefit){
            PlanBenefit::whereKey($benefitId)->delete();
            PolicyService::where('coupon_id', $pBenefit->coupon_id)
                ->whereHas('policy', function ($query) use ($pBenefit) {
                    $query->where('plan_id', $pBenefit->plan_id);
                })
            ->delete();
        }

        $this->loadBenefitsAvailable();
    }

    private function loadBenefitsAvailable()
    {
        $plan = $this->planId ? Plan::find($this->planId) : null;

        if (! $plan) {
            $this->benefits = [];
            $this->availableCoupons = [];
            $this->events = [];
            return;
        }

        $allowedCategory = $plan->allowedServiceCategory();

        $this->benefits = PlanBenefit::with(['coupon.service'])
            ->where('plan_id', $this->planId)
            ->whereNotNull('coupon_id')
            ->get()
            ->values();

        $this->availableCoupons = $this->eligibleCouponsQuery($allowedCategory)
            ->whereDoesntHave('planBenefits', fn ($query) =>
                $query->where('plan_id', $this->planId)
            )
            ->get();

        $this->initializeValues();
    }

    private function eligibleCouponsQuery(ServiceCategory $category): Builder
    {
        return Coupon::query()
            ->with(['service', 'services'])
            ->where(function (Builder $query) use ($category) {
                $query->whereHas('service', fn (Builder $sq) => $sq->where('category', $category->value))
                    ->orWhereHas('services', fn (Builder $sq) => $sq->where('services.category', $category->value));
            })
            ->whereDoesntHave('service', fn (Builder $sq) => $sq->where('category', '!=', $category->value))
            ->whereDoesntHave('services', fn (Builder $sq) => $sq->where('services.category', '!=', $category->value));
    }

    private function initializeValues(): void
    {
        $this->events = [];

        foreach ($this->benefits as $benefit)
        {
            $this->events[$benefit->id] = $benefit->events ?? 0;
        }
    }
}

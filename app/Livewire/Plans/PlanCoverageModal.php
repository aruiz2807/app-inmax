<?php

namespace App\Livewire\Plans;

use App\Models\Plan;
use App\Models\PlanCoverage;
use App\Models\Service;
use App\Models\Policy;
use App\Models\PolicyService;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\Attributes\On;

class PlanCoverageModal extends Component
{
    public ?int $planId = null;
    public ?int $serviceId = null;

    public $services = [];
    public $coverage = [];
    public $values = [];

    public function render()
    {
        return view('livewire.plans.plan-coverage-modal');
    }

    public function mount()
    {
        $this->services = [];
    }

    #[On('editCoverage')]
    public function editCoverage($planId)
    {
        $this->planId = $planId;
        $this->serviceId = null;
        $this->resetValidation();

        $this->loadCoverageAndServices();

        $this->dispatch('open-plan-coverage-modal');
    }

    public function addCoverage()
    {
        if (! $this->serviceId || ! $this->planId) {
            return;
        }

        $plan = Plan::findOrFail($this->planId);
        $allowedCategory = $plan->allowedServiceCategory();

        $service = Service::query()
            ->whereKey($this->serviceId)
            ->where('status', 'Active')
            ->forCategory($allowedCategory)
            ->first();

        if (! $service) {
            throw ValidationException::withMessages([
                'serviceId' => 'El servicio seleccionado no corresponde al tipo de membresía del plan.',
            ]);
        }

        PlanCoverage::firstOrCreate([
            'plan_id' => $this->planId,
            'service_id' => $service->id,
        ]);

        $currPolicies = Policy::where([
            ['plan_id', $this->planId], 
            ['status', 'Active']
        ])->get();
        foreach ($currPolicies as $policy) {
            PolicyService::firstOrCreate([
                'policy_id' => $policy->id,
                'service_id' => $service->id,
            ], [
                'included' => 1,
            ]);
        }

        $this->serviceId = null;
        $this->resetValidation();
        $this->loadCoverageAndServices();
    }

    public function updateCoverage()
    {
        $policyIds = Policy::where([
            ['plan_id', $this->planId],
            ['status', 'Active']
        ])->pluck('id');

        foreach ($this->coverage as $included)
        {
            if ($included->service->type === 'Amount')
            {
                $included->amount = str_replace(',', '', $this->values[$included->id] ?? 0);
            }
            elseif ($included->service->type === 'Event')
            {
                $included->events = $this->values[$included->id] ?? 0;
            }

            $included->save();

            PolicyService::whereIn('policy_id', $policyIds)
                ->where('service_id', $included->service_id)
                ->update(['included' => $included->amount ?? $included->events]);
        }

        // Show success toast
        $this->dispatch('notify',
            type: 'success',
            content:'¡Plan de cobetura almacenado exitosamente!',
            duration: 4000
        );

        //close modal
        $this->dispatch('close-plan-coverage-modal');
    }

    public function delete($coverageId)
    {
        $pCoverage = PlanCoverage::whereKey($coverageId)->first();
        if ($pCoverage) {
            PlanCoverage::whereKey($coverageId)->delete();
            PolicyService::where('service_id', $pCoverage->service_id)
                ->whereHas('policy', function ($query) use ($pCoverage) {
                    $query->where('plan_id', $pCoverage->plan_id);
                })
            ->delete();
        }

        $this->loadCoverageAndServices();
    }

    private function loadCoverageAndServices()
    {
        $plan = $this->planId ? Plan::find($this->planId) : null;

        if (! $plan) {
            $this->coverage = [];
            $this->services = [];
            $this->values = [];
            return;
        }

        $allowedCategory = $plan->allowedServiceCategory();

        $this->coverage = PlanCoverage::with('service:id,name,type,category')
            ->where('plan_id', $this->planId)
            ->get();

        $this->services = Service::query()
            ->where('status', 'Active')
            ->forCategory($allowedCategory)
            ->whereDoesntHave('coverage', fn ($query) =>
                $query->where('plan_id', $this->planId)
            )
            ->get();

        $this->initializeValues();
    }

    private function initializeValues(): void
    {
        $this->values = [];

        foreach ($this->coverage as $included)
        {
            $value = match ($included->service?->type) {
                'Amount' => $included->amount,
                'Event'  => $included->events,
                default  => null,
            };

            $this->values[$included->id] = $value !== null ? (string) $value : '0';
        }
    }
}
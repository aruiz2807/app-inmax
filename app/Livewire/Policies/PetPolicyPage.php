<?php

namespace App\Livewire\Policies;

use App\Livewire\Forms\PetPolicyForm;
use App\Models\Plan;
use App\Models\Policy;
use App\Models\User;
use App\Services\Policies\PetPolicyRegistrationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

class PetPolicyPage extends Component
{
    use WithFileUploads;

    public PetPolicyForm $form;
    public ?int $policyId = null;
    public $plans = [];
    public $policies = [];
    public $sales_agents = [];

    #[Layout('layouts.app')]
    public function render()
    {
        return view('livewire.policies.pet-policy-page');
    }

    public function mount(?int $policyId = null): void
    {
        if ($policyId) {
            $this->policyId = $policyId;
            $this->form->set(Policy::with('user')->findOrFail($policyId));
        }

        $this->plans = Plan::query()
            ->where('type', 'Pet')
            ->where('status', 'Active')
            ->orderBy('name')
            ->get();

        $this->policies = Policy::query()
            ->with(['user:id,name,company_id', 'user.company:id,name'])
            ->whereNull('parent_policy_id')
            ->where('type', '!=', 'Pet')
            ->where('status', '!=', 'Cancelled')
            ->orderBy('number')
            ->get();

        if (Auth::user()?->profile === 'Sales') {
            $this->form->sales_user = Auth::id();
        } elseif (! $this->policyId) {
            $this->form->sales_user = null;
        }

        $this->sales_agents = User::query()
            ->where('profile', 'Sales')
            ->select('id', 'name')
            ->orderBy('name')
            ->get();
    }

    public function save(PetPolicyRegistrationService $registrationService): void
    {
        if ($this->policyId) {
            $this->form->update($this->policyId);
            $content = '¡Membresía de mascota almacenada exitosamente!';
        } else {
            try {
                $this->form->store($registrationService);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages([
                    'form.parent_policy' => $exception->getMessage(),
                ]);
            }

            $content = '¡Membresía de mascota creada exitosamente!';
        }

        $this->dispatch(
            'notify',
            type: 'success',
            content: $content,
            duration: 4000
        );

        $this->dispatch('close-policy-modal');
        $this->dispatch('pg:eventRefresh-policiesTable');
        $this->resetForm();
    }

    public function resetForm(): void
    {
        $this->form->reset();
        $this->policyId = null;
    }
}

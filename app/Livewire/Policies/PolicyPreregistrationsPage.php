<?php

namespace App\Livewire\Policies;

use App\Models\Plan;
use App\Models\Policy;
use App\Models\PolicyPreregistration;
use App\Models\User;
use App\Services\Auth\PolicyPreregistrationService;
use App\Services\Policies\GroupPolicyCapacityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

class PolicyPreregistrationsPage extends Component
{
    use WithPagination;

    public string $preregistrationType = PolicyPreregistration::TYPE_INDIVIDUAL_POLICY;

    public string $preregistrationPhone = '';

    public ?string $preregistrationPlan = null;

    public ?string $preregistrationParentPolicy = null;

    public ?string $preregistrationSalesUser = null;

    public string $preregistrationCompanyName = '';

    public string $preregistrationCompanyType = 'PF';

    public string $preregistrationCompanyLegalName = '';

    public string $preregistrationCompanyRfc = '';

    public int|string $preregistrationMembers = 10;

    public ?string $lastPreregistrationUrl = null;

    public ?string $lastPreregistrationPhone = null;

    public ?string $lastPreregistrationReference = null;

    public ?string $lastPreregistrationExpiresAt = null;

    public ?int $preregistrationId = null;

    public ?int $preregistrationToCancelId = null;

    public string $preregistrationToCancelPhone = '';

    public string $filterPreregistrationPhone = '';
    public string $filterPreregistrationSalesUser = '';

    public string $filterPreregistrationPlan = '';

    public string $filterPreregistrationType = '';

    public string $filterPreregistrationStatus = '';

    public int $preregistrationPerPage = 10;

    public Collection $preregistrationPlans;

    public Collection $preregistrationGroupPlans;

    public Collection $preregistrationFilterPlans;

    public Collection $preregistrationParentPolicies;

    public Collection $preregistrationGroupPolicies;

    public Collection $preregistrationSalesAgents;

    public bool $shouldOpenPrefilledPreregistrationModal = false;

    public bool $preregistrationAllowDuplicatePhone = false;

    public ?string $preregistrationDuplicatePhoneWarning = null;

    public bool $isMobileDevice = false;

    public function mount(): void
    {
        $this->isMobileDevice = $this->detectMobileDevice();
        $this->loadPreregistrationOptions();
        $this->applyRequestPrefill();
    }

    protected function detectMobileDevice(): bool
    {
        $forcedDevice = request()->query('device');

        if ($forcedDevice === 'mobile') {
            return true;
        }

        if ($forcedDevice === 'desktop') {
            return false;
        }

        $userAgent = strtolower((string) request()->userAgent());

        return preg_match('/android|webos|iphone|ipad|ipod|blackberry|iemobile|opera mini|mobile/i', $userAgent) === 1;
    }

    #[Layout('layouts.app')]
    public function render()
    {
        $view = $this->isMobileDevice
            ? 'livewire.policies.policy-preregistrations-page-mobile'
            : 'livewire.policies.policy-preregistrations-page';

        return view($view, [
            'preregistrations' => $this->preregistrationsQuery()->paginate($this->preregistrationPerPage),
        ]);
    }

    public function savePreregistration(PolicyPreregistrationService $service): void
    {
        $isEditing = $this->preregistrationId !== null;
        $phoneRules = ['required', 'digits:10'];

        if ($this->preregistrationType !== PolicyPreregistration::TYPE_INDIVIDUAL_POLICY) {
            $phoneRules[] = Rule::unique('users', 'phone');
            $phoneRules[] = Rule::unique('policy_preregistrations', 'phone')->ignore($this->preregistrationId);
        }

        $validated = $this->validate([
            'preregistrationType' => ['required', Rule::in([
                PolicyPreregistration::TYPE_INDIVIDUAL_POLICY,
                PolicyPreregistration::TYPE_GROUP_OWNER,
                PolicyPreregistration::TYPE_GROUP_MEMBER,
            ])],
            'preregistrationPhone' => $phoneRules,
            'preregistrationPlan' => [
                Rule::requiredIf(in_array($this->preregistrationType, [
                    PolicyPreregistration::TYPE_INDIVIDUAL_POLICY,
                    PolicyPreregistration::TYPE_GROUP_OWNER,
                ], true)),
                'nullable',
            ],
            'preregistrationParentPolicy' => [
                Rule::requiredIf($this->preregistrationType === PolicyPreregistration::TYPE_GROUP_MEMBER),
                'nullable',
            ],
            'preregistrationSalesUser' => ['required', 'exists:users,id'],
            'preregistrationCompanyName' => [
                Rule::requiredIf($this->preregistrationType === PolicyPreregistration::TYPE_GROUP_OWNER),
                'nullable',
                'string',
                'max:100',
            ],
            'preregistrationCompanyType' => [
                Rule::requiredIf($this->preregistrationType === PolicyPreregistration::TYPE_GROUP_OWNER),
                'nullable',
                Rule::in(['PF', 'PM', 'PFA']),
            ],
            'preregistrationCompanyLegalName' => [
                Rule::requiredIf($this->preregistrationType === PolicyPreregistration::TYPE_GROUP_OWNER),
                'nullable',
                'string',
                'max:100',
            ],
            'preregistrationCompanyRfc' => [
                Rule::requiredIf($this->preregistrationType === PolicyPreregistration::TYPE_GROUP_OWNER),
                'nullable',
                'string',
                'min:12',
                'max:13',
            ],
            'preregistrationMembers' => [
                Rule::requiredIf($this->preregistrationType === PolicyPreregistration::TYPE_GROUP_OWNER),
                'nullable',
                'integer',
                'min:1',
                'max:99',
            ],
        ], [
            'preregistrationPhone.unique' => 'Ya existe un registro con ese teléfono.',
            'preregistrationPhone.required' => 'El teléfono es obligatorio.',
            'preregistrationPhone.digits' => 'El teléfono debe contener 10 digitos.',
            'preregistrationParentPolicy.required' => 'Selecciona la membresía colectiva.',
            'preregistrationPlan.required' => 'Selecciona el plan.',
            'preregistrationCompanyName.required' => 'El nombre del colectivo es obligatorio.',
            'preregistrationCompanyType.required' => 'Selecciona el tipo de persona.',
            'preregistrationCompanyLegalName.required' => 'La razon social es obligatoria.',
            'preregistrationCompanyRfc.required' => 'El RFC es obligatorio.',
            'preregistrationMembers.required' => 'La cantidad de miembros es obligatoria.',
        ]);

        $phoneConflict = null;

        if ($this->preregistrationType === PolicyPreregistration::TYPE_INDIVIDUAL_POLICY) {
            $phoneConflict = $service->detectPhoneConflict(
                $validated['preregistrationPhone'],
                $this->preregistrationId
            );

            if ($phoneConflict['has_conflict'] && ! $this->preregistrationAllowDuplicatePhone) {
                $this->preregistrationDuplicatePhoneWarning = $this->buildDuplicatePhoneWarning($phoneConflict);

                $this->dispatch(
                    'notify',
                    type: 'warning',
                    content: $this->preregistrationDuplicatePhoneWarning,
                    duration: 6000
                );

                return;
            }
        }

        $salesUser = $this->resolveSalesUser((int) $validated['preregistrationSalesUser']);
        $planId = $this->resolvePreregistrationPlanId($validated);
        $parentPolicyId = filled($validated['preregistrationParentPolicy'])
            ? (int) $validated['preregistrationParentPolicy']
            : null;
        $collectiveData = $this->resolveCollectiveData($validated);

        try {
            if (! $isEditing) {
                $result = $service->createInvitation(
                    $salesUser,
                    $validated['preregistrationPhone'],
                    $planId,
                    $parentPolicyId,
                    $validated['preregistrationType'],
                    $collectiveData,
                    allowDuplicatePhone: $this->preregistrationAllowDuplicatePhone,
                );
            } else {
                $preregistration = $this->resolveManagedPreregistration($this->preregistrationId);
                $result = $service->updateInvitation(
                    $preregistration,
                    $salesUser,
                    $validated['preregistrationPhone'],
                    $planId,
                    $parentPolicyId,
                    $validated['preregistrationType'],
                    $collectiveData,
                    allowDuplicatePhone: $this->preregistrationAllowDuplicatePhone,
                );
            }
        } catch (InvalidArgumentException $exception) {
            $field = match (true) {
                str_contains($exception->getMessage(), 'teléfono') => 'preregistrationPhone',
                str_contains($exception->getMessage(), 'lugares disponibles') => 'preregistrationParentPolicy',
                str_contains($exception->getMessage(), 'colectiva') => 'preregistrationParentPolicy',
                str_contains($exception->getMessage(), 'principal') => 'preregistrationParentPolicy',
                str_contains($exception->getMessage(), 'tipo de persona') => 'preregistrationCompanyType',
                str_contains($exception->getMessage(), 'razon social') => 'preregistrationCompanyLegalName',
                str_contains($exception->getMessage(), 'RFC') => 'preregistrationCompanyRfc',
                str_contains($exception->getMessage(), 'cantidad de miembros') => 'preregistrationMembers',
                str_contains($exception->getMessage(), 'nombre del colectivo') => 'preregistrationCompanyName',
                str_contains($exception->getMessage(), 'cobertura') => 'preregistrationPlan',
                default => 'preregistrationPhone',
            };

            throw ValidationException::withMessages([
                $field => $exception->getMessage(),
            ]);
        }

        $this->lastPreregistrationUrl = $result['url'];
        $this->lastPreregistrationPhone = $validated['preregistrationPhone'];
        $this->lastPreregistrationReference = ($collectiveData['company_name'] ?? null)
            ?: $result['preregistration']->company_name
            ?: $result['preregistration']->plan?->name
            ?: $result['preregistration']->type_label;
        $this->lastPreregistrationExpiresAt = $result['expires_at']->format('d/m/Y H:i');

        $content = match (true) {
            ($result['whatsapp']['ok'] ?? false) => $isEditing
                ? 'Preregistro actualizado y enlace reenviado por WhatsApp.'
                : 'Preregistro creado y enlace enviado por WhatsApp.',
            ($result['whatsapp']['attempted'] ?? false) => $isEditing
                ? 'Preregistro actualizado. No se pudo enviar WhatsApp, enlace disponible para prueba.'
                : 'Preregistro creado. No se pudo enviar WhatsApp, enlace disponible para prueba.',
            default => $isEditing
                ? 'Preregistro actualizado. Falta configurar WhatsApp, enlace disponible para prueba.'
                : 'Preregistro creado. Falta configurar WhatsApp, enlace disponible para prueba.',
        };

        $this->dispatch(
            'notify',
            type: 'success',
            content: $content,
            duration: 4000
        );

        $this->dispatch('close-preregistration-modal');
        $this->resetPreregistrationForm();
        $this->resetPage();
    }

    public function editPreregistration(int $preregistrationId): void
    {
        $preregistration = $this->resolveManagedPreregistration($preregistrationId);

        if (! $preregistration->canBeManaged()) {
            $this->dispatch(
                'notify',
                type: 'error',
                content: 'Solo puedes editar preregistros activos o vencidos que no hayan sido usados.',
                duration: 4000
            );

            return;
        }

        $this->preregistrationId = $preregistration->id;
        $this->preregistrationType = $preregistration->preregistration_type;
        $this->preregistrationPhone = $preregistration->phone;
        $this->preregistrationPlan = (string) $preregistration->plan_id;
        $this->preregistrationParentPolicy = $preregistration->parent_policy_id
            ? (string) $preregistration->parent_policy_id
            : null;
        $this->preregistrationSalesUser = (string) $preregistration->sales_user_id;
        $this->preregistrationCompanyName = (string) $preregistration->company_name;
        $this->preregistrationCompanyType = $preregistration->company_type ?: 'PF';
        $this->preregistrationCompanyLegalName = (string) $preregistration->company_legal_name;
        $this->preregistrationCompanyRfc = (string) $preregistration->company_rfc;
        $this->preregistrationMembers = $preregistration->members ?: 10;
        $this->clearDuplicatePhoneWarning();

        $this->resetErrorBag();
        $this->dispatch('open-preregistration-modal');
    }

    public function resend(int $preregistrationId)
    {
        $service = app(PolicyPreregistrationService::class);
        $preregistration = $this->resolveManagedPreregistration($preregistrationId);

        $salesUser = $this->resolveSalesUser($preregistration->sales_user_id);
        $planId = $preregistration->plan_id;
        $parentPolicyId = filled($preregistration->parent_policy_id)
            ? (int) $preregistration->parent_policy_id
            : null;
        $collectiveData = [];

        try {
            $result = $service->updateInvitation(
                $preregistration,
                $salesUser,
                $preregistration->phone,
                $planId,
                $parentPolicyId,
                $preregistration->preregistration_type,
                $collectiveData,
                allowDuplicatePhone: $this->preregistrationAllowDuplicatePhone,
            );
        } catch (InvalidArgumentException $exception) {
            $field = match (true) {
                str_contains($exception->getMessage(), 'teléfono') => 'preregistrationPhone',
                str_contains($exception->getMessage(), 'lugares disponibles') => 'preregistrationParentPolicy',
                str_contains($exception->getMessage(), 'colectiva') => 'preregistrationParentPolicy',
                str_contains($exception->getMessage(), 'principal') => 'preregistrationParentPolicy',
                str_contains($exception->getMessage(), 'tipo de persona') => 'preregistrationCompanyType',
                str_contains($exception->getMessage(), 'razon social') => 'preregistrationCompanyLegalName',
                str_contains($exception->getMessage(), 'RFC') => 'preregistrationCompanyRfc',
                str_contains($exception->getMessage(), 'cantidad de miembros') => 'preregistrationMembers',
                str_contains($exception->getMessage(), 'nombre del colectivo') => 'preregistrationCompanyName',
                str_contains($exception->getMessage(), 'cobertura') => 'preregistrationPlan',
                default => 'preregistrationPhone',
            };

            throw ValidationException::withMessages([
                $field => $exception->getMessage(),
            ]);
        }

        $this->lastPreregistrationUrl = $result['url'];
        $this->lastPreregistrationPhone = $preregistration->phone;
        $this->lastPreregistrationReference = ($preregistration->company_name ?? null)
            ?: $result['preregistration']->company_name
            ?: $result['preregistration']->plan?->name
            ?: $result['preregistration']->type_label;
        $this->lastPreregistrationExpiresAt = $result['expires_at']->format('d/m/Y H:i');

        $isEditing = isset($preregistration);
        $content = match (true) {
            ($result['whatsapp']['ok'] ?? false) => $isEditing
                ? 'Preregistro actualizado y enlace reenviado por WhatsApp.'
                : 'Preregistro creado y enlace enviado por WhatsApp.',
            ($result['whatsapp']['attempted'] ?? false) => $isEditing
                ? 'Preregistro actualizado. No se pudo enviar WhatsApp, enlace disponible para prueba.'
                : 'Preregistro creado. No se pudo enviar WhatsApp, enlace disponible para prueba.',
            default => $isEditing
                ? 'Preregistro actualizado. Falta configurar WhatsApp, enlace disponible para prueba.'
                : 'Preregistro creado. Falta configurar WhatsApp, enlace disponible para prueba.',
        };

        $preregistration->created_at = now();
        $preregistration->save();

        $this->dispatch(
            'notify',
            type: 'success',
            content: $content,
            duration: 4000
        );

        $this->dispatch('close-preregistration-modal');
        $this->resetPreregistrationForm();
        $this->resetPage();

    }

    public function promptPreregistrationCancellation(int $preregistrationId): void
    {
        $preregistration = $this->resolveManagedPreregistration($preregistrationId);

        if (! $preregistration->canBeManaged()) {
            $this->dispatch(
                'notify',
                type: 'error',
                content: 'Ese preregistro ya no se puede cancelar.',
                duration: 4000
            );

            return;
        }

        $this->preregistrationToCancelId = $preregistration->id;
        $this->preregistrationToCancelPhone = $preregistration->phone;
        $this->dispatch('open-preregistration-cancel-modal');
    }

    public function cancelPreregistration(PolicyPreregistrationService $service): void
    {
        if (! $this->preregistrationToCancelId) {
            return;
        }

        try {
            $preregistration = $this->resolveManagedPreregistration($this->preregistrationToCancelId);
            $service->cancelInvitation($preregistration, Auth::user());
        } catch (InvalidArgumentException $exception) {
            $this->dispatch(
                'notify',
                type: 'error',
                content: $exception->getMessage(),
                duration: 4000
            );

            return;
        }

        $this->dispatch(
            'notify',
            type: 'success',
            content: 'Preregistro cancelado correctamente.',
            duration: 4000
        );

        $this->dispatch('close-preregistration-cancel-modal');
        $this->preregistrationToCancelId = null;
        $this->preregistrationToCancelPhone = '';

        if ($this->preregistrationId === $preregistration->id) {
            $this->resetPreregistrationForm();
        }
    }

    public function resetPreregistrationForm(): void
    {
        $this->resetValidation([
            'preregistrationType',
            'preregistrationPhone',
            'preregistrationPlan',
            'preregistrationParentPolicy',
            'preregistrationSalesUser',
            'preregistrationCompanyName',
            'preregistrationCompanyType',
            'preregistrationCompanyLegalName',
            'preregistrationCompanyRfc',
            'preregistrationMembers',
        ]);

        $this->preregistrationId = null;
        $this->preregistrationType = PolicyPreregistration::TYPE_INDIVIDUAL_POLICY;
        $this->preregistrationPhone = '';
        $this->preregistrationPlan = null;
        $this->preregistrationParentPolicy = null;
        $this->preregistrationCompanyName = '';
        $this->preregistrationCompanyType = 'PF';
        $this->preregistrationCompanyLegalName = '';
        $this->preregistrationCompanyRfc = '';
        $this->preregistrationMembers = 10;
        $this->clearDuplicatePhoneWarning();
        $this->preregistrationSalesUser = Auth::user()?->profile === 'Sales'
            ? (string) Auth::id()
            : null;
    }

    public function clearPreregistrationFilters(): void
    {
        $this->filterPreregistrationPhone = '';
        $this->filterPreregistrationSalesUser = '';
        $this->filterPreregistrationPlan = '';
        $this->filterPreregistrationType = '';
        $this->filterPreregistrationStatus = '';
        $this->preregistrationPerPage = 10;
        $this->resetPage();
    }

    public function updatingFilterPreregistrationPhone(): void
    {
        $this->resetPage();
    }

    public function updatingFilterPreregistrationSalesUser(): void
    {
        $this->resetPage();
    }

    public function updatingFilterPreregistrationPlan(): void
    {
        $this->resetPage();
    }

    public function updatingFilterPreregistrationType(): void
    {
        $this->resetPage();
    }

    public function updatingFilterPreregistrationStatus(): void
    {
        $this->resetPage();
    }

    public function updatingPreregistrationPerPage(): void
    {
        $this->resetPage();
    }

    public function maybeOpenPrefilledPreregistrationModal(): void
    {
        if (! $this->shouldOpenPrefilledPreregistrationModal) {
            return;
        }

        $this->shouldOpenPrefilledPreregistrationModal = false;
        $this->dispatch('open-preregistration-modal');
    }

    #[Computed]
    public function selectedGroupPolicy(): ?Policy
    {
        if ($this->preregistrationType !== PolicyPreregistration::TYPE_GROUP_MEMBER || ! $this->preregistrationParentPolicy) {
            return null;
        }

        return $this->preregistrationGroupPolicies->firstWhere('id', (int) $this->preregistrationParentPolicy);
    }

    #[Computed]
    public function selectedGroupPolicyCapacity(): ?array
    {
        if (! $this->selectedGroupPolicy) {
            return null;
        }

        return app(GroupPolicyCapacityService::class)->summary(
            $this->selectedGroupPolicy,
            $this->preregistrationId
        );
    }

    public function updatedPreregistrationType(string $value): void
    {
        $this->clearDuplicatePhoneWarning();

        if ($value === PolicyPreregistration::TYPE_GROUP_MEMBER) {
            $this->preregistrationPlan = $this->selectedGroupPolicy?->plan_id
                ? (string) $this->selectedGroupPolicy->plan_id
                : null;

            return;
        }

        $this->preregistrationParentPolicy = null;

        if ($value === PolicyPreregistration::TYPE_GROUP_OWNER) {
            $this->preregistrationParentPolicy = null;
        }
    }

    public function updatedPreregistrationPhone(): void
    {
        $this->clearDuplicatePhoneWarning();
    }

    public function updatedPreregistrationParentPolicy(?string $value): void
    {
        if ($this->preregistrationType !== PolicyPreregistration::TYPE_GROUP_MEMBER) {
            return;
        }

        $groupPolicy = $value
            ? $this->preregistrationGroupPolicies->firstWhere('id', (int) $value)
            : null;

        $this->preregistrationPlan = $groupPolicy?->plan_id
            ? (string) $groupPolicy->plan_id
            : null;
    }

    public function confirmDuplicatePreregistrationPhone(PolicyPreregistrationService $service): void
    {
        if ($this->preregistrationDuplicatePhoneWarning === null) {
            return;
        }

        $this->preregistrationAllowDuplicatePhone = true;
        $this->savePreregistration($service);
    }

    public function clearDuplicatePhoneWarning(): void
    {
        $this->preregistrationAllowDuplicatePhone = false;
        $this->preregistrationDuplicatePhoneWarning = null;
    }

    private function buildDuplicatePhoneWarning(array $phoneConflict): string
    {
        $parts = [];

        if (($phoneConflict['user_count'] ?? 0) > 0) {
            $parts[] = ($phoneConflict['user_count'] === 1 ? '1 usuario' : $phoneConflict['user_count'].' usuarios');
        }

        if (($phoneConflict['preregistration_count'] ?? 0) > 0) {
            $parts[] = ($phoneConflict['preregistration_count'] === 1 ? '1 preregistro' : $phoneConflict['preregistration_count'].' preregistros');
        }

        $existingText = count($parts) === 1
            ? $parts[0].' existente'
            : implode(' y ', $parts).' existentes';

        return 'Este teléfono ya tiene '.$existingText.'. ¿Deseas continuar?';
    }

    private function loadPreregistrationOptions(): void
    {
        $this->preregistrationPlans = Plan::query()
            ->where('status', 'Active')
            ->where('type', 'Individual')
            ->orderBy('name')
            ->get(['id', 'name']);

        $this->preregistrationGroupPlans = Plan::query()
            ->where('status', 'Active')
            ->where('type', 'Group')
            ->orderBy('name')
            ->get(['id', 'name']);

        $this->preregistrationFilterPlans = Plan::query()
            ->where('status', 'Active')
            ->whereIn('type', ['Individual', 'Group'])
            ->orderBy('name')
            ->get(['id', 'name']);

        $user = Auth::user();

        $this->preregistrationParentPolicies = Policy::query()
            ->with(['user:id,name,company_id', 'user.company:id,name'])
            ->whereNull('parent_policy_id')
            ->when($user?->profile === 'Sales', function (Builder $query) use ($user) {
                $query->where('sales_user_id', $user->id);
            })
            ->whereHas('plan', function ($query) {
                $query->where('type', 'Individual');
            })
            ->orderBy('number')
            ->get();

        $this->preregistrationGroupPolicies = Policy::query()
            ->with(['plan:id,name', 'user:id,name,company_id', 'user.company:id,name'])
            ->whereNull('parent_policy_id')
            ->where('type', 'Group')
            ->where('status', '!=', 'Cancelled')
            ->when($user?->profile === 'Sales', function (Builder $query) use ($user) {
                $query->where('sales_user_id', $user->id);
            })
            ->orderBy('number')
            ->get();

        $this->preregistrationSalesAgents = User::query()
            ->where('profile', 'Sales')
            ->orderBy('name')
            ->get(['id', 'name']);

        if ($user?->profile === 'Sales') {
            $this->preregistrationSalesUser = (string) $user->id;
        }
    }

    private function preregistrationsQuery(): Builder
    {
        $user = Auth::user();

        return PolicyPreregistration::query()
            ->with([
                'plan:id,name',
                'policy:id,policy_preregistration_id,number',
                'salesUser:id,name',
                'parentPolicy:id,number',
            ])
            ->when($user?->profile === 'Sales', function (Builder $query) use ($user) {
                $query->where('sales_user_id', $user->id);
            })
            ->when(filled($this->filterPreregistrationPhone), function (Builder $query) {
                $query->where('phone', 'like', '%'.trim($this->filterPreregistrationPhone).'%');
            })
            ->when(filled($this->filterPreregistrationSalesUser), function (Builder $query) {
                $query->where('sales_user_id', $this->filterPreregistrationSalesUser);
            })
            ->when(filled($this->filterPreregistrationPlan), function (Builder $query) {
                $query->where('plan_id', $this->filterPreregistrationPlan);
            })
            ->when(filled($this->filterPreregistrationType), function (Builder $query) {
                $query->where('preregistration_type', $this->filterPreregistrationType);
            })
            ->when(filled($this->filterPreregistrationStatus), function (Builder $query) {
                match ($this->filterPreregistrationStatus) {
                    'active' => $query->whereNull('cancelled_at')
                        ->whereNull('used_at')
                        ->where('expires_at', '>', now()),
                    'expired' => $query->whereNull('cancelled_at')
                        ->whereNull('used_at')
                        ->where('expires_at', '<=', now()),
                    'used' => $query->whereNotNull('used_at'),
                    'cancelled' => $query->whereNotNull('cancelled_at'),
                    default => null,
                };
            })
            ->latest();
    }

    private function resolveManagedPreregistration(int $preregistrationId): PolicyPreregistration
    {
        return PolicyPreregistration::query()
            ->when(Auth::user()?->profile === 'Sales', function (Builder $query) {
                $query->where('sales_user_id', Auth::id());
            })
            ->findOrFail($preregistrationId);
    }

    private function resolveSalesUser(int $salesUserId): User
    {
        $query = User::query()
            ->whereKey($salesUserId)
            ->where('profile', 'Sales');

        if (Auth::user()?->profile === 'Sales') {
            $query->whereKey(Auth::id());
        }

        return $query->firstOrFail();
    }

    private function resolvePreregistrationPlanId(array $validated): ?int
    {
        if ($validated['preregistrationType'] === PolicyPreregistration::TYPE_GROUP_MEMBER) {
            $groupPolicy = $this->selectedGroupPolicy;

            if (! $groupPolicy) {
                throw ValidationException::withMessages([
                    'preregistrationParentPolicy' => 'Selecciona una membresía colectiva valida.',
                ]);
            }

            return (int) $groupPolicy->plan_id;
        }

        if ($validated['preregistrationType'] === PolicyPreregistration::TYPE_GROUP_OWNER) {
            return (int) $validated['preregistrationPlan'];
        }

        return (int) $validated['preregistrationPlan'];
    }

    private function applyRequestPrefill(): void
    {
        $requestedType = request()->query('type');

        if (in_array($requestedType, [
            PolicyPreregistration::TYPE_INDIVIDUAL_POLICY,
            PolicyPreregistration::TYPE_GROUP_OWNER,
            PolicyPreregistration::TYPE_GROUP_MEMBER,
        ], true)) {
            $this->preregistrationType = $requestedType;
        }

        $requestedParentPolicy = request()->query('parent_policy');

        if ($this->preregistrationType === PolicyPreregistration::TYPE_GROUP_MEMBER && filled($requestedParentPolicy)) {
            $groupPolicy = $this->preregistrationGroupPolicies->firstWhere('id', (int) $requestedParentPolicy);

            if ($groupPolicy) {
                $this->preregistrationParentPolicy = (string) $groupPolicy->id;
                $this->preregistrationPlan = (string) $groupPolicy->plan_id;
                $this->shouldOpenPrefilledPreregistrationModal = request()->query('open') === '1';
            }
        }
    }

    private function resolveCollectiveData(array $validated): array
    {
        if ($validated['preregistrationType'] !== PolicyPreregistration::TYPE_GROUP_OWNER) {
            return [];
        }

        return [
            'company_name' => $validated['preregistrationCompanyName'],
            'company_type' => $validated['preregistrationCompanyType'],
            'company_legal_name' => $validated['preregistrationCompanyLegalName'],
            'company_rfc' => strtoupper((string) $validated['preregistrationCompanyRfc']),
            'members' => (int) $validated['preregistrationMembers'],
        ];
    }
}

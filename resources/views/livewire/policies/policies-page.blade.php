<div>
    <x-slot name="header">
        {{ __('app.policies') }}
    </x-slot>

    <div>
        <x-ui.card size="full">
            <x-ui.heading class="flex items-center justify-between mb-4" level="h3" size="sm">
                <span>Catalogo de membresías</span>

                @if(auth()->user()->profile === 'Admin')
                <x-ui.modal.trigger id="policy-modal" wire:click="resetForm">
                    <x-ui.button color="teal" icon="plus-circle">
                        Registrar membresías
                    </x-ui.button>
                </x-ui.modal.trigger>
                @endif
            </x-ui.heading>
            <p>Registre y administre las membresías de los clientes</p>
        </x-ui.card>
    </div>

    @if ($lastPinSetupUrl)
        <div class="pt-2">
            <x-ui.card size="full">
                <x-ui.heading level="h3" size="sm">
                    Ultimo enlace de activacion PIN
                </x-ui.heading>

                <p class="text-sm mt-2">
                    Usuario: <span class="font-semibold">{{ $lastPinSetupName }}</span>
                    ({{ $lastPinSetupPhone }})
                </p>

                <a href="{{ $lastPinSetupUrl }}" class="ui-link block mt-2 break-all" target="_blank" rel="noopener noreferrer">
                    {{ $lastPinSetupUrl }}
                </a>
            </x-ui.card>
        </div>
    @endif

    <div class="pt-2">
        <x-ui.card size="full">
            <div class="flex gap-2 mb-4 border-b border-neutral-200">
                <button
                    type="button"
                    wire:click="setTab('inactive')"
                    @class([
                        'px-4 py-2 text-sm font-medium transition-colors',
                        'border-b-2 border-teal-600 text-teal-600' => $tab === 'inactive',
                        'text-neutral-600 hover:text-neutral-900' => $tab !== 'inactive',
                    ])
                >
                    Inactivas
                </button>

                <button
                    type="button"
                    wire:click="setTab('active')"
                    @class([
                        'px-4 py-2 text-sm font-medium transition-colors',
                        'border-b-2 border-teal-600 text-teal-600' => $tab === 'active',
                        'text-neutral-600 hover:text-neutral-900' => $tab !== 'active',
                    ])
                >
                    Activas
                </button>

                <button
                    type="button"
                    wire:click="setTab('cancelled')"
                    @class([
                        'px-4 py-2 text-sm font-medium transition-colors',
                        'border-b-2 border-teal-600 text-teal-600' => $tab === 'cancelled',
                        'text-neutral-600 hover:text-neutral-900' => $tab !== 'cancelled',
                    ])
                >
                    Canceladas
                </button>

                <button
                    type="button"
                    wire:click="setTab('all')"
                    @class([
                        'px-4 py-2 text-sm font-medium transition-colors',
                        'border-b-2 border-teal-600 text-teal-600' => $tab === 'all',
                        'text-neutral-600 hover:text-neutral-900' => $tab !== 'all',
                    ])
                >
                    Todas
                </button>
            </div>

            <livewire:policies.policies-table :tab="$tab" :key="'policies-table-'.$tab" />
        </x-ui.card>
    </div>

    <x-ui.modal
        id="policy-modal"
        animation="fade"
        width="2xl"
        heading="{{ $policyId ? 'Editar membresía' : 'Nueva membresía' }}"
        description="Ingrese la siguiente informacion para registrar la membresía"
        x-on:close-policy-modal.window="$data.close()"
        x-on:open-policy-modal.window="$data.open()"
        x-on:modal-closed.window="if ($event.detail.id === 'policy-modal') { $wire.resetForm() }"
    >
        @if(!$policyType)
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <x-ui.card
                    wire:click="selectType('Individual')"
                    class="cursor-pointer hover:border-blue-500 transition-all group flex flex-col items-center justify-center p-6 !rounded-2xl shadow-sm"
                >
                    <div class="text-slate-700 group-hover:text-blue-600 transition-colors mb-3">
                        <svg class="w-12 h-12 md:w-16 md:h-16" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                            <path d="M17.982 18.725A7.488 7.488 0 0012 15.75a7.488 7.488 0 00-5.982 2.975m11.963 0a9 9 0 10-11.963 0m11.963 0A8.966 8.966 0 0112 21a8.966 8.966 0 01-5.982-2.275M15 9.75a3 3 0 11-6 0 3 3 0 016 0z" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </div>
                    <span class="text-sm md:text-lg font-bold text-slate-800">Individual</span>
                </x-ui.card>

                <x-ui.card
                    wire:click="selectType('Group')"
                    class="cursor-pointer hover:border-blue-500 transition-all group flex flex-col items-center justify-center p-6 !rounded-2xl shadow-sm"
                >
                    <div class="text-slate-700 group-hover:text-blue-600 transition-colors mb-3">
                        <svg class="w-12 h-12 md:w-16 md:h-16" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                            <path d="M18 18.72a9.094 9.094 0 003.741-.479 3 3 0 00-4.682-2.72m.94 3.198l.001.031c0 .225-.012.447-.037.666A11.944 11.944 0 0112 21c-2.17 0-4.207-.576-5.963-1.584A6.062 6.062 0 016 18.719m12 0a5.971 5.971 0 00-.941-3.197m0 0A5.995 5.995 0 0012 12.75a5.995 5.995 0 00-5.058 2.772m0 0a3 3 0 00-4.681 2.72 8.986 8.986 0 003.74.477m.94-3.197a5.971 5.971 0 00-.94 3.197M15 6.75a3 3 0 11-6 0 3 3 0 016 0zm6 3a2.25 2.25 0 11-4.5 0 2.25 2.25 0 014.5 0zm-13.5 0a2.25 2.25 0 11-4.5 0 2.25 2.25 0 014.5 0z" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </div>
                    <span class="text-sm md:text-lg font-bold text-slate-800">Grupal</span>
                </x-ui.card>

                <x-ui.card
                    wire:click="selectType('Pet')"
                    class="cursor-pointer hover:border-blue-500 transition-all group flex flex-col items-center justify-center p-6 !rounded-2xl shadow-sm"
                >
                    <div class="text-slate-700 group-hover:text-blue-600 transition-colors mb-3">
                        <svg class="w-12 h-12 md:w-16 md:h-16" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
                        </svg>
                    </div>
                    <span class="text-sm md:text-lg font-bold text-slate-800">Mascotas</span>
                </x-ui.card>
            </div>
        @endif

        @if($policyType === 'Individual')
            <livewire:policies.individual-policy-page :policyId="$policyId" :newMember="$newMember" :key="$policyId" />
        @endif

        @if($policyType === 'Group')
            <livewire:policies.group-policy-page :policyId="$policyId" :key="$policyId" />
        @endif

        @if($policyType === 'Pet')
            <livewire:policies.pet-policy-page :policyId="$policyId" :key="'pet-'.$policyId" />
        @endif

        @if(!$policyType)
            <div class="w-full flex justify-end gap-3 pt-4">
                <x-ui.button x-on:click="$data.close();" icon="x-mark" variant="outline">
                    Cancel
                </x-ui.button>
            </div>
        @endif
    </x-ui.modal>

    @include('livewire.policies.activation-modal')
    @include('livewire.policies.deactivation-modal')
    @include('livewire.policies.cancel-modal')
    @include('livewire.policies.status-modal')
</div>

<div>
    <form wire:submit="save">
        <x-ui.fieldset label="Información de la mascota">
            <x-ui.field>
                <x-ui.avatar size="xl" icon="heart" color="teal" :src="$form->attachment ? $form->attachment->temporaryUrl() : $form->photo" circle class="mb-1 ml-4"/>
                <input type="file" wire:model="form.attachment" placeholder="Seleccione una foto" class="block w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-md file:border-0 file:text-sm file:font-medium file:bg-gray-100 file:text-gray-700 hover:file:bg-gray-200"/>
                <x-ui.error name="form.attachment" />
            </x-ui.field>

            <x-ui.field required>
                <x-ui.label>Nombre de la mascota</x-ui.label>
                <x-ui.input wire:model="form.name" name="name" placeholder="Ej. Firulais" />
                <x-ui.error name="form.name" />
            </x-ui.field>

            <x-ui.field required>
                <x-ui.label>Raza / Especie</x-ui.label>
                <x-ui.input wire:model="form.pet_race" name="pet_race" placeholder="Ej. Perro, Gato, Mestizo..." />
                <x-ui.error name="form.pet_race" />
            </x-ui.field>
        </x-ui.fieldset>

        <x-ui.fieldset label="Información de la membresía" class="mt-2">
            <x-ui.field required>
                <x-ui.label>Membresía principal</x-ui.label>
                <x-ui.select
                    placeholder="Buscar membresía titular..."
                    icon="wallet"
                    :class="$policyId ? 'pointer-events-none opacity-50' : ''"
                    searchable
                    wire:model="form.parent_policy">
                        @foreach($policies as $policy)
                            <x-ui.select.option value="{{ $policy->id }}">
                                {{ $policy->number }} - {{ $policy->user->name }}{{ $policy->user->company ? ' - ' . $policy->user->company->name : '' }}
                            </x-ui.select.option>
                        @endforeach
                </x-ui.select>
                <x-ui.error name="form.parent_policy" />
            </x-ui.field>

            <x-ui.field required>
                <x-ui.label>Plan</x-ui.label>
                <x-ui.select
                    placeholder="Buscar plan de mascotas..."
                    icon="wallet"
                    searchable
                    wire:model="form.plan">
                        @foreach($plans as $plan)
                            <x-ui.select.option value="{{ $plan->id }}">
                                {{ $plan->name }}
                            </x-ui.select.option>
                        @endforeach
                </x-ui.select>
                <x-ui.error name="form.plan" />
            </x-ui.field>

            @if(auth()->user()->profile === 'Sales')
                <x-ui.field>
                    <x-ui.label>Promotor</x-ui.label>
                    <x-ui.input :value="auth()->user()->name" readonly copyable="false" />
                </x-ui.field>
            @else
                <x-ui.field>
                    <x-ui.label>Promotor</x-ui.label>
                    <x-ui.select
                        placeholder="Buscar promotor..."
                        icon="wallet"
                        searchable
                        wire:model="form.sales_user">
                            @foreach($sales_agents as $agent)
                                <x-ui.select.option value="{{ $agent->id }}">
                                    {{ $agent->name }}
                                </x-ui.select.option>
                            @endforeach
                    </x-ui.select>
                    <x-ui.error name="form.sales_user" />
                </x-ui.field>
            @endif
        </x-ui.fieldset>

        <div class="w-full flex justify-end gap-3 pt-4">
            <x-ui.button x-on:click="$data.close();" icon="x-mark" variant="outline">
                Cancel
            </x-ui.button>

            <x-ui.button type="submit" icon="check" variant="primary" color="teal">
                Guardar
            </x-ui.button>
        </div>
    </form>
</div>

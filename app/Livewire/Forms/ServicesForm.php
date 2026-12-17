<?php

namespace App\Livewire\Forms;

use App\Enums\DoctorType;
use App\Enums\ServiceCategory;
use App\Models\Service;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Validate;
use Livewire\Form;

class ServicesForm extends Form
{
    #[Validate('required|string|max:100')]
    public $name = '';

    #[Validate('required')]
    public $type = 'Event';

    #[Validate('required')]
    public $category = 'Standard';

    #[Validate('required')]
    public $price = 0;
    
    public $cost = 0;

    protected function rules(): array
    {
        return [
            'category' => ['required', new Enum(ServiceCategory::class)],
        ];
    }

    /**
    * Store the service in the DB.
    */
    public function store()
    {
        $this->validate();

        Service::create($this->only(['name', 'type', 'category', 'price', 'cost']));
    }

    /**
    * Sets the service to edit.
    */
    public function set(Service $service)
    {
        $this->name = $service->name;
        $this->type = $service->type;
        $this->category = $service->category instanceof ServiceCategory
            ? $service->category->value
            : ($service->category ?: ServiceCategory::Standard->value);
        $this->price = $service->price;
        $this->cost = $service->cost;
    }

    /**
    * Updates the service in the DB.
    */
    public function update($serviceId)
    {
        $this->validate();

        $service = Service::findOrFail($serviceId);
        $currentCategory = $service->category instanceof ServiceCategory
            ? $service->category->value
            : ($service->category ?: ServiceCategory::Standard->value);

        if ($currentCategory !== $this->category) {
            $hasIncompatibleDoctors = $service->doctors()
                ->when(
                    $this->category === ServiceCategory::Pet->value,
                    fn ($q) => $q->where('doctors.type', '!=', DoctorType::Pet->value),
                    fn ($q) => $q->where('doctors.type', DoctorType::Pet->value)
                )
                ->exists();

            $hasIncompatiblePlans = $service->coverage()
                ->whereHas('plan', fn ($q) => $this->category === ServiceCategory::Pet->value
                    ? $q->where('type', '!=', 'Pet')
                    : $q->where('type', 'Pet')
                )
                ->exists();

            if ($hasIncompatibleDoctors || $hasIncompatiblePlans) {
                throw ValidationException::withMessages([
                    'form.category' => 'No se puede cambiar la clasificación porque el servicio ya está asignado a planes o proveedores de otro tipo.',
                ]);
            }
        }

        $service->update([
            'name' => $this->name,
            'type' => $this->type,
            'category' => $this->category,
            'price' => empty($this->price) ? 0 : $this->price,
            'cost' => empty($this->cost) ? 0 : $this->cost,
        ]);
    }
}

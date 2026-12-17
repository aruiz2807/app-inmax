<?php

namespace App\Livewire\Doctors;

use App\Models\Doctor;
use App\Models\Service;
use App\Models\DoctorService;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\Attributes\On;

class DoctorServicesModal extends Component
{
    public ?int $doctorId = null;
    public ?int $serviceId = null;

    public $services = [];
    public $doctorServices = [];

    public function render()
    {
        return view('livewire.doctors.doctor-services-modal');
    }

    public function mount()
    {
        $this->services = [];
    }

    #[On('editServices')]
    public function editServices($doctorId)
    {
        $this->doctorId = $doctorId;
        $this->serviceId = null;
        $this->resetValidation();

        $this->loadDoctorServices();

        $this->dispatch('open-doctor-services-modal');
    }

    public function addService()
    {
        if (! $this->serviceId || ! $this->doctorId) {
            return;
        }

        $doctor = Doctor::findOrFail($this->doctorId);
        $allowedCategory = $doctor->type->allowedServiceCategory();

        $service = Service::query()
            ->whereKey($this->serviceId)
            ->where('status', 'Active')
            ->forCategory($allowedCategory)
            ->first();

        if (! $service) {
            throw ValidationException::withMessages([
                'serviceId' => 'El servicio seleccionado no corresponde al tipo de proveedor.',
            ]);
        }

        DoctorService::firstOrCreate([
            'doctor_id' => $this->doctorId,
            'service_id' => $service->id,
        ]);

        $this->serviceId = null;
        $this->resetValidation();
        $this->loadDoctorServices();
    }

    public function updateServices()
    {
        // Show success toast
        $this->dispatch('notify',
            type: 'success',
            content:'¡Servicios otorgados almacenados exitosamente!',
            duration: 4000
        );

        //close modal
        $this->dispatch('close-doctor-services-modal');
    }

    public function delete($doctorServiceId)
    {
        DoctorService::whereKey($doctorServiceId)->delete();

        $this->loadDoctorServices();
    }

    private function loadDoctorServices()
    {
        $doctor = $this->doctorId ? Doctor::find($this->doctorId) : null;

        if (! $doctor) {
            $this->doctorServices = [];
            $this->services = [];
            return;
        }

        $allowedCategory = $doctor->type->allowedServiceCategory();

        $this->doctorServices = DoctorService::with('service:id,name,type,category')
            ->where('doctor_id', $this->doctorId)
            ->get();

        $this->services = Service::query()
            ->where('status', 'Active')
            ->forCategory($allowedCategory)
            ->whereDoesntHave('doctorServices', fn ($query) =>
                $query->where('doctor_id', $this->doctorId)
            )
            ->get();
    }
}
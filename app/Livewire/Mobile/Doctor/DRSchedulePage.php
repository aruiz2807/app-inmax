<?php

namespace App\Livewire\Mobile\Doctor;

use App\Enums\DoctorType;
use App\Livewire\Mobile\Doctor\DRScheduleConfirmationPage;
use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\Doctor;
use App\Models\Office;
use App\Models\Parameter;
use App\Models\PolicyService;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Computed;
use Livewire\Component;

class DRSchedulePage extends Component
{
    public $appointment;

    public $selectedDate;
    public $selectedTime;

    public $selectedDoctor;
    public $selectedOffice;
    public $selectedServices = [];
    public $unregisteredServices = [];
    public $newUnregisteredService = '';
    public $serviceSearch = '';
    public $servicesLimit = 20;

    public $user;
    public $doctor;

    public $doctors;
    public $offices;

    public bool $isMobileDevice = true;

    public function render()
    {
        $view = $this->isMobileDevice
            ? 'livewire.mobile.doctor.schedule-page'
            : 'livewire.doctor.schedule-page';

        $layout = $this->isMobileDevice ? 'layouts.mobile' : 'layouts.app';


        return view($view)->layout($layout);
    }

    public function mount($appointment)
    {
        $this->isMobileDevice = $this->detectMobileDevice();
        $desktopVersionEnabled = Parameter::where('type', 'SITE')->where('key', 'Doctor_VersionDesktop')->first()->value == 'Activa';
        !$desktopVersionEnabled ? $this->isMobileDevice = true : '';

        $this->appointment = Appointment::findOrFail($appointment);
        $doctorsQuery = Doctor::where('status', 'Active');
        $paramSpecialty = Parameter::where('type', 'MG')->where('key', 'Especialidad')->first();

        $currentDoctor = Auth::user()?->doctor;
        $currentDoctorType = $currentDoctor?->type;
        if (in_array($currentDoctorType, [DoctorType::Provider], true)) {
            $doctorsQuery->where(function ($query) use ($paramSpecialty, $currentDoctor) {
                $query->where(function ($doctorQuery) use ($paramSpecialty) {
                    $doctorQuery->where('type', DoctorType::Doctor)
                        ->where('specialty_id', $paramSpecialty->value);
                });

                if ($currentDoctor?->id) {
                    $query->orWhere('id', $currentDoctor->id);
                }
            });
        }

        $this->doctors = $doctorsQuery->get();
        $this->user = $this->appointment->user;

        $this->selectedDate = $this->availableDates[0]['id'];
        $this->selectedTime = $this->availableHours[0]['id'] ?? null;
    }

    protected function detectMobileDevice()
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

    public function updatedSelectedDoctor($value)
    {
        $this->reset([
            'selectedServices',
            'unregisteredServices',
            'serviceSearch',
            'servicesLimit',
        ]);

        $this->doctor = Doctor::find($value);
        $this->offices = $this->doctor?->offices ?? collect();
        $this->selectedOffice = null;
    }

    public function updatedServiceSearch()
    {
        $this->servicesLimit = 20;
    }

    public function loadMoreServices()
    {
        $this->servicesLimit += 20;
    }

    public function addUnregisteredService()
    {
        $this->validate([
            'newUnregisteredService' => 'required|string|max:255',
        ]);

        $this->unregisteredServices[] = $this->newUnregisteredService;
        $this->newUnregisteredService = '';

        $this->dispatch('close-custom-service-modal');
    }

    public function removeUnregisteredService($index)
    {
        unset($this->unregisteredServices[$index]);
        $this->unregisteredServices = array_values($this->unregisteredServices);
    }

    public function schedule()
    {
        $this->validate([
            'selectedServices' => 'required_without:unregisteredServices|array',
            'unregisteredServices' => 'required_without:selectedServices|array',
            'selectedDoctor' => 'required|exists:doctors,id',
        ], [
            'selectedServices.required_without' => 'Debe seleccionar al menos un servicio.',
            'unregisteredServices.required_without' => 'Debe seleccionar al menos un servicio.',
            'selectedDoctor.required' => 'Debe seleccionar un doctor.',
        ]);

        if (empty($this->selectedServices) && empty($this->unregisteredServices)) {
            $this->addError('selectedServices', 'Debe seleccionar al menos un servicio.');
            $this->dispatch('notify',
                type: 'error',
                content: 'Debe seleccionar al menos un servicio.',
                duration: 4000
            );
            return;
        }

        if(!$this->selectedDoctor) {
            $this->addError('selectedDoctor', 'Debe seleccionar un doctor.');
            $this->dispatch('notify',
                type: 'error',
                content: 'Debe seleccionar un doctor.',
                duration: 4000
            );
            return;
        }

        $doctorHasOffices = Doctor::find($this->selectedDoctor)?->offices()->exists();
        if(!$this->selectedOffice && $doctorHasOffices) {
            $this->addError('selectedOffice', 'Debe seleccionar un consultorio.');
            $this->dispatch('notify',
                type: 'error',
                content: 'Debe seleccionar un consultorio.',
                duration: 4000
            );
            return;
        }

        $doctor = Doctor::find($this->selectedDoctor);
        // Fetch Medico General specialty 
        $paramSpecialty = Parameter::where('type', 'MG')->where('key', 'Especialidad')->first();

        $appointment = Appointment::create([
            'user_id' => $this->appointment->user->id,
            'doctor_id' => $this->selectedDoctor,
            'office_id' => $this->selectedOffice,
            'requested_by_user_id' => Auth::user()->id,
            'date' => $this->selectedDate,
            'time' => $this->selectedTime,
            'status' => \App\Enums\AppointmentStatus::BOOKED,
            //'status' => $doctor->specialty->id == $paramSpecialty->value ? \App\Enums\AppointmentStatus::BOOKED : \App\Enums\AppointmentStatus::REQUESTED,
        ]);

        foreach($this->servicesData as $service)
        {
            AppointmentService::create([
                'appointment_id' => $appointment->id,
                'service_id' => $service['id'] ?? null,
                'unregistered_service' => $service['unregistered_service'] ?? null,
                'covered' => 0,
            ]);
        }

        session()->flash('appointment_confirmation_id', $appointment->id);

        return $this->redirect(DRScheduleConfirmationPage::class);
    }

    #[Computed]
    public function services()
    {
        if (!$this->selectedDoctor) {
            return collect();
        }

        $allServices = Doctor::with('doctorServices.service')
            ->find($this->selectedDoctor)
            ?->doctorServices
            ->map(fn($ds) => $ds->service)
            ->filter()
            ->values() ?? collect();

        $filtered = $allServices;
        if ($this->serviceSearch) {
            $normalizedSearch = Str::lower(Str::ascii($this->serviceSearch));
            
            $filtered = $allServices->filter(function($s) use ($normalizedSearch) {
                return Str::contains(
                    Str::lower(Str::ascii($s->name)), 
                    $normalizedSearch
                );
            });
        }

        // Always include currently selected services
        $selected = $allServices->whereIn('id', $this->selectedServices);

        return $filtered->take($this->servicesLimit)->merge($selected)->unique('id')->values();
    }

    #[Computed]
    public function servicesData()
    {
        if (!$this->user) {
            return [];
        }

        if (empty($this->selectedServices) && empty($this->unregisteredServices)) {
            return [];
        }

        $policyId = $this->user->policy->type === 'Member'
            ? $this->user->policy->parent_policy_id
            : $this->user->policy->id;

        $data = collect();

        if (!empty($this->selectedServices)) {
            $services = Service::whereIn('id', $this->selectedServices)->get();

            $data = $services->map(function ($service) use ($policyId) {
                $isCovered = PolicyService::where('policy_id', $policyId)
                    ->where('service_id', $service->id)
                    ->whereColumn('used', '<', 'included')
                    ->exists();
                    
                $hasCoupon = PolicyService::query()
                    ->where('policy_id', $policyId)
                    ->whereHas('coupon', function ($query) use ($service) {
                        $query->where('service_id', $service->id);
                    })
                    ->whereColumn('used', '<', 'included')
                ->exists();

                $coveredMode = $isCovered ? 'by service' : false;
                if ($hasCoupon) {
                    $coveredMode = 'by coupon';
                }

                return [
                    'id' => $service->id,
                    'unregistered_service' => null,
                    'name' => $service->name,
                    'included' => $coveredMode,
                ];
            });
        }

        foreach ($this->unregisteredServices as $index => $unregistered) {
            $data->push([
                'id' => null,
                'unregistered_service' => $unregistered,
                'name' => $unregistered,
                'included' => false, // Custom services are not covered by default
                'index' => $index,
            ]);
        }
        
        return $data->toArray();
    }

    public function getAvailableDatesProperty()
    {
        $dates = [];
        $date = Carbon::now();

        // CASO EXCEPCIONAL
        $inmaxOffices = [1,2];
        $discardedDays = [];
        if (in_array($this->selectedOffice, $inmaxOffices)) {
            $discardedDays = [
                '2026-10-12',
                '2026-11-16', 
                '2026-12-25', 
                '2027-01-01', 
                '2027-02-01', 
                '2027-03-15', 
                '2027-05-01', 
                '2027-09-16', 
                '2027-10-12', 
                '2027-11-15', 
                '2027-12-25', 
                '2028-01-01'
            ];
        }

        while (count($dates) < 15) {
            if (!$date->isSunday() && !in_array($date->format('Y-m-d'), $discardedDays)) {
                $dates[] = [
                    'id'    => $date->format('Y-m-d'),
                    'day'   => $date->isoFormat('ddd'),
                    'num'   => $date->format('d'),
                    'month' => $date->isoFormat('MMM'),
                ];
            }
            
            $date->addDay();
        }

        return $dates;
    }

    public function getAvailableHoursProperty()
    {
        if (!$this->selectedDate) {
            return [];
        }

        $doctor = Doctor::find($this->selectedDoctor);
        $paramSpecialty = Parameter::where('type', 'MG')->where('key', 'Especialidad')->first();
        $isMedicoGeneral = $doctor?->specialty_id == $paramSpecialty?->value;
        $isSaturday = Carbon::parse($this->selectedDate)->isSaturday();

        $usedSlots = [];
        $endHour = 22; // 10 PM

        if (Carbon::parse($this->selectedDate)->isToday()) {
            $startHour = now()->addHours(2)->hour;
        }
        else {
            $startHour = 7;
        }

        $slots = [];

        if ($startHour >= 7 && $startHour <= 22) {
            $startTime = Carbon::createFromTime($startHour, 0);
            $endTime = Carbon::createFromTime($endHour, 0);

            while ($startTime <= $endTime) {
                $slots[] = $startTime->format('h:i A');

                $startTime->addMinutes(30);
            }
        }

        if($isMedicoGeneral && $this->selectedOffice)
        {
            $usedSlots = Appointment::whereDate('date', $this->selectedDate)
                ->where('office_id', $this->selectedOffice)
                ->where('status', \App\Enums\AppointmentStatus::BOOKED)
                ->pluck('time')
                ->map(fn ($time) => Carbon::parse($time)->format('H:i'))
                ->toArray();

            if ($isSaturday) {
                $slots = array_filter($slots, function($slot) use ($startHour) {
                    $hour = Carbon::createFromFormat('h:i A', $slot)->hour;
                    return $hour >= $startHour && $hour <= 13; // 1 PM on Saturdays
                });
            } else {
                $slots = Office::find($this->selectedOffice)->officeHours
                ->filter(function ($item) use ($startHour) {
                    $hour = Carbon::createFromFormat('h:i A', $item->slot)->hour;
                    return $hour >= $startHour;
                })
                ->sortBy(fn ($item) => Carbon::createFromFormat('h:i A', $item->slot))
                ->pluck('slot')
                ->toArray();
            }

            
        }

        return collect($slots)
            ->map(function ($slot) use ($usedSlots) {

                $normalized = Carbon::createFromFormat('h:i A', $slot)->format('H:i');

                if (in_array($normalized, $usedSlots)) {
                    return null;
                }

                return [
                    'id' => $normalized,
                    'time' => $slot,
                ];

            })
            ->filter()
            ->values()
            ->toArray();
    }
}

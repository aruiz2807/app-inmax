<?php

namespace App\Livewire\Appointments;

use App\Enums\DoctorType;
use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\Doctor;
use App\Models\Office;
use App\Models\Parameter;
use App\Models\Policy;
use App\Models\Service;
use App\Models\User;
use App\Models\PolicyService;
use App\Services\Appointments\AppointmentRequestNotificationService;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class AppointmentFormPage extends Component
{
    public $appointment;

    public $selectedDate;
    public $selectedTime;

    public $selectedUser;
    public $selectedDoctor;
    public $selectedOffice;
    public $selectedServices = [];
    public $unregisteredServices = [];
    public $newUnregisteredService = '';

    public $user;
    public $doctor;

    public $doctors;
    public $policies;
    public $offices;

    #[Layout('layouts.app')]
    public function render()
    {
        return view('livewire.appointments.appointment-form-page');
    }

    public function mount($appointmentId)
    {
        $this->policies = Policy::where('status', 'Active')->get();
        $this->doctors = Doctor::where('status', 'Active')->get();

        if ($appointmentId)
        {
            $this->set($appointmentId);
        }
        else
        {
            $this->selectedDate = $this->availableDates[0]['id'];
            $this->selectedTime = $this->availableHours[0]['id'] ?? null;
        }
    }

    public function updatedSelectedUser($value)
    {
        $this->user = User::with('policy')->find($value);
        $isPetUser = $this->user?->policy?->type === 'Pet';

        $this->doctors = Doctor::where('status', 'Active')
            ->when(
                $isPetUser,
                fn ($query) => $query->where('type', DoctorType::Pet->value),
                fn ($query) => $query->where('type', '!=', DoctorType::Pet->value)
            )
            ->get();

        if ($this->selectedDoctor && ! $this->doctors->contains('id', (int) $this->selectedDoctor)) {
            $this->selectedDoctor = null;
            $this->doctor = null;
            $this->selectedServices = [];
            $this->offices = collect();
            $this->selectedOffice = null;
        }

        $availableIds = collect($this->availableHours)->pluck('id')->all();
        if (! in_array($this->selectedTime, $availableIds, true)) {
            $this->selectedTime = $availableIds[0] ?? null;
        }
    }

    public function updatedSelectedDate()
    {
        $this->selectedTime = null;
    }

    public function updatedSelectedDoctor($value)
    {
        $this->reset([
            'selectedServices',
        ]);

        $this->doctor = Doctor::find($value);
        $this->offices = $this->doctor?->offices ?? collect();
        $this->selectedOffice = null;
    }

    #[On('reset-appointment-form')]
    public function clear()
    {
        $this->reset([
            'appointment',
            'selectedUser',
            'selectedDoctor',
            'selectedOffice',
            'selectedServices',
            'unregisteredServices',
            'newUnregisteredService',
            'selectedDate',
            'selectedTime',
            'user',
            'doctor',
            'offices',
        ]);
        $this->resetValidation();

        $this->selectedDate = $this->availableDates[0]['id'];
        $this->selectedTime = $this->availableHours[0]['id'] ?? null;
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

    public function schedule(AppointmentRequestNotificationService $appointmentNotificationService)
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
            return;
        }

        if(!$this->selectedDoctor) {
            $this->addError('selectedDoctor', 'Debe seleccionar un doctor.');
            return;
        }

        $doctorHasOffices = Doctor::find($this->selectedDoctor)?->offices()->exists();
        if(!$this->selectedOffice && $doctorHasOffices) {
            $this->addError('selectedOffice', 'Debe seleccionar un consultorio.');
            return;
        }

        $notificationResult = null;

        if($this->appointment)
        {
            $this->appointment->update([
                'date' => $this->selectedDate,
                'time' => $this->selectedTime,
            ]);

            AppointmentService::where('appointment_id', $this->appointment->id)->delete();

            foreach($this->servicesData as $service)
            {
                AppointmentService::create([
                    'appointment_id' => $this->appointment->id,
                    'service_id' => $service['id'] ?? null,
                    'unregistered_service' => $service['unregistered_service'] ?? null,
                    'covered' => 0,
                ]);
            }
        }
        else
        {
            $doctor = Doctor::find($this->selectedDoctor);
            // Fetch Medico General specialty 
            $paramSpecialty = Parameter::where('type', 'MG')->where('key', 'Especialidad')->first();

            $appointment = Appointment::create([
                'user_id' => $this->selectedUser,
                'doctor_id' => $this->selectedDoctor,
                'office_id' => $this->selectedOffice,
                'requested_by_user_id' => Auth::user()->id,
                'date' => $this->selectedDate,
                'time' => $this->selectedTime,
                'status' => \App\Enums\AppointmentStatus::BOOKED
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

            $notificationResult = $appointmentNotificationService->send($appointment);
        }

        $successMessage = '¡Cita almacenada exitosamente!';

        if ($notificationResult !== null) {
            $successMessage = match (true) {
                $notificationResult['ok'] => 'Cita almacenada y notificacion enviada por WhatsApp.',
                $notificationResult['attempted'] => 'Cita almacenada, pero no fue posible enviar la notificacion de WhatsApp.',
                default => 'Cita almacenada. La notificacion de WhatsApp no esta configurada.',
            };
        }

        // Show success toast
        $this->dispatch('notify',
            type: 'success',
            content: $successMessage,
            duration: 4000
        );

        //close modal
        $this->dispatch('close-appointment-modal');

        //refresh table data
        $this->dispatch('pg:eventRefresh-appointmentsTable');
    }

    /**
    * Sets the appontment to edit.
    */
    public function set($appointmentId)
    {
        $this->appointment = Appointment::findOrFail($appointmentId);
        $appointmentServices = AppointmentService::where('appointment_id', $this->appointment->id)->get();

        $this->selectedUser = (string) $this->appointment->user->id;
        $this->user = User::find($this->selectedUser);

        if($this->appointment->doctor_id)
        {
            $this->selectedDoctor = (string) $this->appointment->doctor_id;
            $this->doctor = Doctor::find($this->selectedDoctor);
            $this->offices = $this->doctor->offices;
        }
        else
        {
            $this->offices = Office::all();
        }

        $this->selectedOffice = (string) $this->appointment->office_id;
        $this->selectedDate = $this->appointment->date->format('Y-m-d');
        $this->selectedTime = $this->appointment->time->format('H:i');

        $this->selectedServices = $appointmentServices->whereNotNull('service_id')->pluck('service_id')->toArray();
        $this->unregisteredServices = $appointmentServices->whereNull('service_id')->pluck('unregistered_service')->toArray();
    }

    #[Computed]
    public function services()
    {
        if (!$this->selectedDoctor) {
            return collect();
        }

        return Doctor::with('doctorServices.service')
            ->find($this->selectedDoctor)
            ?->doctorServices
            ->map(fn($ds) => $ds->service)
            ->filter()
            ->values() ?? collect();
    }

    #[Computed]
    public function servicesData()
    {
        if (!$this->selectedUser) {
            return [];
        }

        if (empty($this->selectedServices) && empty($this->unregisteredServices)) {
            return [];
        }

        $user = User::with('policy')->find($this->selectedUser);
        if (!$user?->policy) return [];

        $policyId = $user->policy->type === 'Member'
            ? $user->policy->parent_policy_id
            : $user->policy->id;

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
                        $query->where('service_id', $service->id)
                            ->orWhereHas('services', function ($q) use ($service) {
                                $q->where('services.id', $service->id);
                            });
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
        $isPetAppointment = ($this->user?->is_pet ?? false) || $doctor?->type === DoctorType::Pet;
        $usedSlots = [];
        $minHour = $isPetAppointment ? 9 : 7;
        $endHour = $isPetAppointment ? 18 : 22;
        $slotMinutes = $isPetAppointment ? 60 : 30;

        // Fetch Medico General specialty
        $paramSpecialty = Parameter::where('type', 'MG')->where('key', 'Especialidad')->first();
        $isMedicoGeneral = $doctor?->specialty_id == $paramSpecialty?->value;
        $isSaturday = Carbon::parse($this->selectedDate)->isSaturday();

        if (Carbon::parse($this->selectedDate)->isToday()) {
            $startHour = max($minHour, now()->addHours(2)->hour);
        }
        else {
            $startHour = $minHour;
        }

        $slots = [];

        if ($startHour >= $minHour && $startHour <= $endHour) {
            $startTime = Carbon::createFromTime($startHour, 0);
            $endTime = Carbon::createFromTime($endHour, 0);

            while ($startTime <= $endTime) {
                $slots[] = $startTime->format('h:i A');

                $startTime->addMinutes($slotMinutes);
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

            if($isSaturday) {
                $slots = array_filter($slots, function ($slot) use ($startHour) {
                    $hour = Carbon::createFromFormat('h:i A', $slot)->hour;
                    return $hour >= $startHour && $hour <= 13; // Only show slots from startHour to 1 PM on Saturdays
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

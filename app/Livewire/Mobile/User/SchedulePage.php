<?php

namespace App\Livewire\Mobile\User;

use App\Enums\AppointmentStatus;
use App\Enums\DoctorType;
use App\Enums\ServiceCategory;
use App\Livewire\Mobile\User\ScheduleConfirmationPage;
use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\Doctor;
use App\Models\Office;
use App\Models\Parameter;
use App\Models\PolicyService;
use App\Models\Service;
use App\Services\Appointments\AppointmentRequestNotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

class SchedulePage extends Component
{
    public $selectedOffice;
    public $selectedDoctor;
    public $selectedServices = [];
    public $serviceSearch = '';
    public $servicesLimit = 20;
    public $selectedDate;
    public $selectedTime;
    public $availableOffices = [];
    public $isIncluded;
    public $hasCoupon;
    public $user;
    public $offices;
    public $veterinarians;
    public ?int $mgServiceId = null;

    #[Layout('layouts.mobile')]
    public function render()
    {
        return view('livewire.mobile.user.schedule-page');
    }

    public function mount()
    {
        $this->user = Auth::user();

        $policy_id = $this->user->policy->type === 'Member'
            ? $this->user->policy->parent_policy_id
            : $this->user->policy->id;

        $this->isIncluded = false;
        $this->hasCoupon = false;

        if ($this->user->is_pet) {
            $this->offices = collect();
            $this->selectedOffice = null;
            $this->veterinarians = Doctor::with(['user', 'specialty'])
                ->where('status', 'Active')
                ->where('type', DoctorType::Pet->value)
                ->get();

            $this->selectedDate = $this->availableDates[0]['id'] ?? null;
            $this->selectedTime = null;

            return;
        }

        $this->veterinarians = collect();
        $this->offices = Office::all();

        // Fetch Consulta Medico General param
        $param = Parameter::where('type', 'MG')->where('key', 'Consulta')->first();

        if ($param && ! empty($param->value)) {
            $this->mgServiceId = (int) $param->value;
        }

        if ($this->mgServiceId) {
            $this->isIncluded = PolicyService::query()
                ->where('policy_id', $policy_id)
                ->where('service_id', $this->mgServiceId)
                ->whereColumn('used', '<', 'included')
                ->exists();

            $this->hasCoupon = PolicyService::query()
                ->where('policy_id', $policy_id)
                ->whereHas('coupon', function ($query) {
                    $query->where('service_id', $this->mgServiceId)
                        ->orWhereHas('services', fn ($sq) => $sq->where('services.id', $this->mgServiceId));
                })
                ->whereColumn('used', '<', 'included')
                ->exists();
        }

        $this->selectedOffice = $this->offices->first()?->id ?? 1;
        $this->selectedDate = $this->availableDates[0]['id'] ?? null;
        $this->selectedTime = $this->availableHours[0]['id'] ?? null;
    }

    public function updatedSelectedDoctor($value)
    {
        $this->reset([
            'selectedServices',
            'serviceSearch',
            'servicesLimit',
        ]);
        $this->resetErrorBag(['selectedDoctor', 'selectedServices', 'selectedTime']);

        $this->selectedDate = $this->selectedDate ?: ($this->availableDates[0]['id'] ?? null);
        $this->selectedTime = $this->availableHours[0]['id'] ?? null;
    }

    public function updatedSelectedDate()
    {
        $availableIds = collect($this->availableHours)->pluck('id')->all();

        if (! in_array($this->selectedTime, $availableIds, true)) {
            $this->selectedTime = $availableIds[0] ?? null;
        }
    }

    public function updatedServiceSearch()
    {
        $this->servicesLimit = 20;
    }

    public function loadMoreServices()
    {
        $this->servicesLimit += 20;
    }

    #[Computed]
    public function selectedVeterinarian()
    {
        if (! $this->selectedDoctor) {
            return null;
        }

        return Doctor::with(['user', 'specialty'])
            ->where('status', 'Active')
            ->where('type', DoctorType::Pet->value)
            ->find($this->selectedDoctor);
    }

    #[Computed]
    public function services()
    {
        if (! $this->selectedDoctor) {
            return collect();
        }

        $allServices = Doctor::with('doctorServices.service')
            ->where('status', 'Active')
            ->where('type', DoctorType::Pet->value)
            ->find($this->selectedDoctor)
            ?->doctorServices
            ->map(fn ($ds) => $ds->service)
            ->filter(fn ($service) => $service
                && $service->status === 'Active'
                && $service->category === ServiceCategory::Pet)
            ->values() ?? collect();

        $filtered = $allServices;

        if ($this->serviceSearch) {
            $normalizedSearch = Str::lower(Str::ascii($this->serviceSearch));

            $filtered = $allServices->filter(function ($service) use ($normalizedSearch) {
                return Str::contains(
                    Str::lower(Str::ascii($service->name)),
                    $normalizedSearch
                );
            });
        }

        $selected = $allServices->whereIn('id', $this->selectedServices);

        return $filtered->take($this->servicesLimit)->merge($selected)->unique('id')->values();
    }

    #[Computed]
    public function servicesData()
    {
        if (! $this->user?->policy || ! $this->selectedDoctor || empty($this->selectedServices)) {
            return [];
        }

        $policyId = $this->user->policy->type === 'Member'
            ? $this->user->policy->parent_policy_id
            : $this->user->policy->id;

        $allowedServiceIds = Doctor::with('doctorServices.service')
            ->where('status', 'Active')
            ->where('type', DoctorType::Pet->value)
            ->find($this->selectedDoctor)
            ?->doctorServices
            ->map(fn ($ds) => $ds->service)
            ->filter(fn ($service) => $service
                && $service->status === 'Active'
                && $service->category === ServiceCategory::Pet)
            ->pluck('id')
            ->all() ?? [];

        $validSelectedIds = array_values(array_intersect(
            array_map('intval', (array) $this->selectedServices),
            array_map('intval', $allowedServiceIds)
        ));

        if (empty($validSelectedIds)) {
            return [];
        }

        return Service::whereIn('id', $validSelectedIds)
            ->get()
            ->map(function (Service $service) use ($policyId) {
                $isCovered = PolicyService::where('policy_id', $policyId)
                    ->where('service_id', $service->id)
                    ->whereColumn('used', '<', 'included')
                    ->exists();

                $hasCoupon = PolicyService::query()
                    ->where('policy_id', $policyId)
                    ->whereHas('coupon', function ($query) use ($service) {
                        $query->where('service_id', $service->id)
                            ->orWhereHas('services', fn ($sq) => $sq->where('services.id', $service->id));
                    })
                    ->whereColumn('used', '<', 'included')
                    ->exists();

                $coveredMode = $isCovered ? 'by service' : false;
                if (! $isCovered && $hasCoupon) {
                    $coveredMode = 'by coupon';
                }

                return [
                    'id' => $service->id,
                    'name' => $service->name,
                    'included' => $coveredMode,
                ];
            })
            ->values()
            ->toArray();
    }

    public function getAvailableOfficesProperty()
    {
        if ($this->user?->is_pet) {
            return [];
        }

        return Office::all()->map(function ($office) {
            return [
                'id'      => $office->id,
                'name'    => $office->name,
                'address' => $office->address,
            ];
        })->toArray();
    }

    public function getAvailableDatesProperty()
    {
        $dates = [];

        // CASO EXCEPCIONAL
        $inmaxOffices = [1, 2];
        $discardedDays = [];
        if (! $this->user?->is_pet && in_array($this->selectedOffice, $inmaxOffices)) {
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
                '2028-01-01',
            ];
        }

        if (! $this->user->policy?->start_date || $this->user->policy->start_date->isBefore(today())) {
            $date = Carbon::now();
        } else {
            $date = $this->user->policy->start_date->copy();
        }

        while (count($dates) < 15) {
            $date->addDay();

            if (! $date->isSunday() && ! in_array($date->format('Y-m-d'), $discardedDays)) {
                $dates[] = [
                    'id'    => $date->format('Y-m-d'),
                    'day'   => $date->isoFormat('ddd'),
                    'num'   => $date->format('d'),
                    'month' => $date->isoFormat('MMM'),
                ];
            }
        }

        return $dates;
    }

    public function getAvailableHoursProperty()
    {
        if (! $this->selectedDate) {
            return [];
        }

        if (Carbon::parse($this->selectedDate)->isToday()) {
            $startHour = now()->addHours(2)->hour;
        } else {
            $startHour = 7;
        }

        if ($this->user?->is_pet) {
            if (! $this->selectedDoctor) {
                return [];
            }

            $petStartHour = Carbon::parse($this->selectedDate)->isToday()
                ? max(9, now()->addHours(2)->hour)
                : 9;
            $endHour = 18;
            $slots = [];

            if ($petStartHour <= $endHour) {
                $startTime = Carbon::createFromTime($petStartHour, 0);
                $endTime = Carbon::createFromTime($endHour, 0);

                while ($startTime <= $endTime) {
                    $slots[] = $startTime->format('h:i A');
                    $startTime->addHour();
                }
            }

            $usedSlots = Appointment::whereDate('date', $this->selectedDate)
                ->where('doctor_id', $this->selectedDoctor)
                ->where('status', AppointmentStatus::BOOKED)
                ->pluck('time')
                ->map(fn ($time) => Carbon::parse($time)->format('H:i'))
                ->toArray();

            return collect($slots)
                ->map(function ($slot) use ($usedSlots) {
                    $normalized = Carbon::createFromFormat('h:i A', $slot)->format('H:i');

                    if (in_array($normalized, $usedSlots, true)) {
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

        $isSaturday = Carbon::parse($this->selectedDate)->isSaturday();

        $usedSlots = Appointment::whereDate('date', $this->selectedDate)
            ->where('office_id', $this->selectedOffice)
            ->where('status', AppointmentStatus::BOOKED)
            ->pluck('time')
            ->map(fn ($time) => Carbon::parse($time)->format('H:i'))
            ->toArray();

        $office = $this->selectedOffice ? Office::find($this->selectedOffice) : null;
        if (! $office) {
            return [];
        }

        $slots = $office->officeHours
            ->sortBy(fn ($item) => Carbon::createFromFormat('h:i A', $item->slot))
            ->pluck('slot')
            ->toArray();

        if ($isSaturday) {
            $slots = array_filter($slots, function ($slot) use ($startHour) {
                $hour = Carbon::createFromFormat('h:i A', $slot)->hour;
                return $hour >= $startHour && $hour <= 13; // Only show slots from startHour to 1 PM on Saturdays
            });
        }

        return collect($slots)
            ->filter(function ($slot) use ($usedSlots) {
                $normalized = Carbon::createFromFormat('h:i A', $slot)->format('H:i');

                return ! in_array($normalized, $usedSlots);
            })
            ->map(function ($slot) {
                $normalized = Carbon::createFromFormat('h:i A', $slot)->format('H:i');

                return [
                    'id' => $normalized,
                    'time' => $slot,
                ];
            })
            ->filter(function ($item) use ($startHour) {
                $hour = Carbon::createFromFormat('H:i', $item['id'])->hour;
                return $hour >= $startHour;
            })
            ->values()
            ->toArray();
    }

    public function schedule(AppointmentRequestNotificationService $appointmentNotificationService)
    {
        if ($this->user?->is_pet) {
            return $this->schedulePetAppointment($appointmentNotificationService);
        }

        $lock = Cache::lock("appointment-schedule:{$this->selectedOffice}:{$this->selectedDate}:{$this->selectedTime}", 10);

        if (! $lock->get()) {
            return;
        }

        try {
            $existingAppointment = Appointment::query()
                ->where('office_id', $this->selectedOffice)
                ->whereDate('date', $this->selectedDate)
                ->whereTime('time', $this->selectedTime)
                ->where('status', AppointmentStatus::BOOKED)
                ->first();

            if ($existingAppointment) {
                if ($existingAppointment->user_id === Auth::id()) {
                    session()->flash('appointment_confirmation_id', $existingAppointment->id);

                    return $this->redirect(ScheduleConfirmationPage::class);
                }

                $this->addError('selectedTime', 'El horario seleccionado ya no está disponible.');

                return;
            }

            $appointment = Appointment::create([
                'user_id' => Auth::id(),
                'office_id' => $this->selectedOffice,
                'date' => $this->selectedDate,
                'time' => $this->selectedTime,
                'status' => AppointmentStatus::BOOKED,
            ]);

            AppointmentService::create([
                'appointment_id' => $appointment->id,
                'service_id' => $this->mgServiceId,
                'covered' => 0,
            ]);

            session()->flash('appointment_confirmation_id', $appointment->id);

            return $this->redirect(ScheduleConfirmationPage::class);
        } finally {
            $lock->release();
        }
    }

    protected function schedulePetAppointment(AppointmentRequestNotificationService $appointmentNotificationService)
    {
        $veterinarian = $this->selectedDoctor
            ? Doctor::with('doctorServices.service')
                ->where('status', 'Active')
                ->where('type', DoctorType::Pet->value)
                ->find($this->selectedDoctor)
            : null;

        $allowedServiceIds = $veterinarian
            ? $veterinarian->doctorServices
                ->map(fn ($ds) => $ds->service)
                ->filter(fn ($service) => $service
                    && $service->status === 'Active'
                    && $service->category === ServiceCategory::Pet)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        $validPetSlots = collect(range(9, 18))
            ->map(fn (int $hour) => sprintf('%02d:00', $hour))
            ->all();

        $this->validate([
            'selectedDoctor' => [
                'required',
                Rule::exists('doctors', 'id')
                    ->where('status', 'Active')
                    ->where('type', DoctorType::Pet->value),
            ],
            'selectedServices' => ['required', 'array', 'min:1'],
            'selectedServices.*' => ['integer', Rule::in($allowedServiceIds)],
            'selectedDate' => ['required', 'date'],
            'selectedTime' => ['required', 'string', Rule::in($validPetSlots)],
        ], [
            'selectedDoctor.required' => 'Debe seleccionar un veterinario.',
            'selectedDoctor.exists' => 'El veterinario seleccionado no es válido.',
            'selectedServices.required' => 'Debe seleccionar al menos un servicio.',
            'selectedServices.min' => 'Debe seleccionar al menos un servicio.',
            'selectedServices.*.in' => 'El servicio seleccionado no pertenece al veterinario elegido.',
            'selectedDate.required' => 'Debe seleccionar una fecha.',
            'selectedTime.required' => 'Debe seleccionar un horario.',
            'selectedTime.in' => 'El horario seleccionado no es válido.',
        ]);

        $lock = Cache::lock("appointment-schedule:doctor:{$this->selectedDoctor}:{$this->selectedDate}:{$this->selectedTime}", 10);

        if (! $lock->get()) {
            return;
        }

        try {
            $existingAppointment = Appointment::query()
                ->where('doctor_id', $this->selectedDoctor)
                ->whereDate('date', $this->selectedDate)
                ->whereTime('time', $this->selectedTime)
                ->where('status', AppointmentStatus::BOOKED)
                ->first();

            if ($existingAppointment) {
                if ($existingAppointment->user_id === Auth::id()) {
                    session()->flash('appointment_confirmation_id', $existingAppointment->id);

                    return $this->redirect(ScheduleConfirmationPage::class);
                }

                $this->addError('selectedTime', 'El horario seleccionado ya no está disponible.');

                return;
            }

            $appointment = Appointment::create([
                'user_id' => Auth::id(),
                'doctor_id' => $this->selectedDoctor,
                'office_id' => null,
                'requested_by_user_id' => Auth::id(),
                'date' => $this->selectedDate,
                'time' => $this->selectedTime,
                'status' => AppointmentStatus::BOOKED,
            ]);

            foreach ($this->servicesData as $service) {
                AppointmentService::create([
                    'appointment_id' => $appointment->id,
                    'service_id' => $service['id'],
                    'covered' => 0,
                ]);
            }

            $appointmentNotificationService->send($appointment);

            session()->flash('appointment_confirmation_id', $appointment->id);

            return $this->redirect(ScheduleConfirmationPage::class);
        } finally {
            $lock->release();
        }
    }
}

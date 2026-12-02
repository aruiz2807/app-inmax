<?php

namespace App\Livewire\Mobile\User;

use App\Livewire\Mobile\User\ScheduleConfirmationPage;
use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\Doctor;
use App\Models\Office;
use App\Models\Parameter;
use App\Models\PolicyService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;
use Livewire\Attributes\Layout;

class SchedulePage extends Component
{
    public $selectedOffice;
    public $selectedDate;
    public $selectedTime;
    public $availableOffices = [];
    public $isIncluded;
    public $hasCoupon;
    public $user;
    public $offices;
    public ?int $mgServiceId = null;

    #[Layout('layouts.mobile')]
    public function render()
    {
        return view('livewire.mobile.user.schedule-page');
    }

    public function mount()
    {
        $this->user = Auth::user();
        $this->offices = Office::all();

        if($this->user->policy->type === 'Member')
        {
            $policy_id  = $this->user->policy->parent_policy_id;
        }
        else
        {
            $policy_id  = $this->user->policy->id;
        }

        // Fetch Consulta Medico General param
        $param = Parameter::where('type', 'MG')->where('key', 'Consulta')->first();

        if ($param && !empty($param->value)) 
        {
            $this->mgServiceId = (int) $param->value;
        }

        $this->isIncluded = false;
        $this->hasCoupon = false;

        if ($this->mgServiceId) {
            $this->isIncluded = PolicyService::query()
                ->where('policy_id', $policy_id)
                ->where('service_id', $this->mgServiceId)  
                ->whereColumn('used', '<', 'included')
                ->exists();
        }

        if ($this->mgServiceId) {
            $this->hasCoupon = PolicyService::query()
                ->where('policy_id', $policy_id)
                ->whereHas('coupon', function ($query) {
                    $query->where('service_id', $this->mgServiceId);
                })
                ->whereColumn('used', '<', 'included')
                ->exists();
        }

        $this->selectedOffice = 1;
        $this->selectedDate = $this->availableDates[0]['id'];
        $this->selectedTime = $this->availableHours[0]['id'] ?? null;
    }

    public function getAvailableOfficesProperty()
    {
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
        
        if($this->user->policy->start_date->isBefore(today()))
        {
            $date = Carbon::now();
        }
        else
        {
            $date = $this->user->policy->start_date;
        }

        while (count($dates) < 15) {
            $date->addDay();

            if (!$date->isSunday() && !in_array($date->format('Y-m-d'), $discardedDays)) {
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
        if (!$this->selectedDate) {
            return [];
        }
        $isSaturday = Carbon::parse($this->selectedDate)->isSaturday();

        if (Carbon::parse($this->selectedDate)->isToday()) {
            $startHour = now()->addHours(2)->hour;
        }
        else {
            $startHour = 7;
        }

        $usedSlots = Appointment::whereDate('date', $this->selectedDate)
            ->where('office_id', $this->selectedOffice)
            ->where('status', \App\Enums\AppointmentStatus::BOOKED)
            ->pluck('time')
            ->map(fn ($time) => Carbon::parse($time)->format('H:i'))
            ->toArray();

        $slots = Office::find($this->selectedOffice)->officeHours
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

                return !in_array($normalized, $usedSlots);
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

    public function schedule()
    {
        $lock = Cache::lock("appointment-schedule:{$this->selectedOffice}:{$this->selectedDate}:{$this->selectedTime}", 10);

        if (! $lock->get()) {
            return;
        }

        try {
            $existingAppointment = Appointment::query()
                ->where('office_id', $this->selectedOffice)
                ->whereDate('date', $this->selectedDate)
                ->whereTime('time', $this->selectedTime)
                ->where('status', \App\Enums\AppointmentStatus::BOOKED)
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
                'status' => \App\Enums\AppointmentStatus::BOOKED,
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
}

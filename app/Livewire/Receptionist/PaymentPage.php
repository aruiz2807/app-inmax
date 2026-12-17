<?php

namespace App\Livewire\Receptionist;

use App\Enums\AppointmentStatus;
use App\Enums\DoctorType;
use App\Livewire\Concerns\WithAppointmentServiceAdditions;
use App\Models\Appointment;
use App\Models\AppointmentNote;
use App\Models\AppointmentService;
use App\Models\DoctorService;
use App\Models\Parameter;
use App\Models\PolicyService;
use App\Models\Service;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

class PaymentPage extends Component
{
    use WithAppointmentServiceAdditions;
    use WithFileUploads;

    public Appointment $appointment;

    public string $subtotal = '0.00';

    public string $user_payment = '0.00';

    public string $commision = '0.00';

    public string $total = '0.00';

    public string $payment_method = '';

    public ?string $payment_reference = null;

    public $payment_attachment = null;

    public bool $hasCouponAvailable = false;

    public bool $paymentSaved = false;

    public string $paymentSuccessMessage = '';

    public Collection $availableCoupons;

    public array $selectedCouponIds = [];

    public float $couponDiscountValue = 0;

    public bool $canManageServices = false;

    public bool $canCapturePrices = false;

    public bool $requiresResultsConfirmation = false;

    public array $servicesToComplete = [];

    public array $servicePrices = [];

    /** Services added by the receptionist that are not stored until the payment is confirmed, keyed by temporary negative id. */
    public array $pendingServices = [];

    /**
     * Desglose financiero por servicio, calculado en calculateTotals() con la misma fórmula del appointment.
     * Es privada a propósito: Livewire no la serializa, y confirmPayment() siempre llama a calculateTotals()
     * justo antes de persistir. Formato: [appointment_service.id => [subtotal, coupon_discount, user_payment, commission, total]].
     */
    private array $serviceFinancials = [];

    #[Layout('layouts.app')]
    public function render()
    {
        return view('livewire.receptionist.payment-page');
    }

    public function mount(Appointment $appointment): void
    {
        $this->availableCoupons = collect();

        $this->appointment = $appointment->load(['user.policy', 'doctor.user', 'doctor.specialty', 'services.service:id,name']);

        if (! Auth::user()->staffDoctors()->whereKey($this->appointment->doctor_id)->exists()) {
            throw new AuthorizationException;
        }

        $this->subtotal = $this->formatMoney($this->appointment->subtotal);
        $this->user_payment = $this->formatMoney($this->appointment->user_payment);
        $this->commision = $this->formatMoney($this->appointment->commission);
        $this->total = $this->formatMoney($this->appointment->total);
        $this->payment_method = (string) ($this->appointment->payment_method ?? '');
        $this->payment_reference = $this->appointment->payment_reference;

        $this->canManageServices = $this->appointment->status === AppointmentStatus::BOOKED;
        $this->canCapturePrices = is_null($this->appointment->user_payment)
            && in_array($this->appointment->status, [AppointmentStatus::COMPLETED, AppointmentStatus::RESULTS_PENDING], true);

        // Los proveedores generan estudios cuyos resultados pueden subirse despues; los doctores no.
        $this->requiresResultsConfirmation = ($this->canManageServices || $this->canCapturePrices)
            && ($this->appointment->doctor?->type?->isProviderLike() ?? false);

        if ($this->canManageServices || $this->canCapturePrices) {
            foreach ($this->appointment->services as $service) {
                $this->servicesToComplete[$service->id] = ! $this->canManageServices
                    && $service->status === AppointmentStatus::COMPLETED->value;
                $this->servicePrices[$service->id] = $this->defaultServicePrice($service);
            }

            $this->syncSubtotalWithServices();
        }

        $this->checkCouponAvailability();
        $this->calculateTotals();
    }

    /**
     * Prefill a service's price with the previously captured amount, or fall back to the doctor/service default price.
     */
    private function defaultServicePrice(AppointmentService $service): string
    {
        if ($service->subtotal !== null) {
            return number_format((float) $service->subtotal, 2, '.', '');
        }

        if (! $service->service_id) {
            return '';
        }

        $price = $this->getServicePrice($service->service_id);

        return $price > 0 ? number_format($price, 2, '.', '') : '';
    }

    public function updated($name, $value): void
    {
        if (str_starts_with($name, 'servicesToComplete.') || str_starts_with($name, 'servicePrices.')) {
            // Al desmarcar un servicio, checkCouponAvailability() -> normalizeSelectedCouponIds()
            // descarta los cupones que ya no tienen servicios realizados.
            $this->syncSubtotalWithServices();
            $this->checkCouponAvailability();

            if (str_starts_with($name, 'servicesToComplete.') && $value) {
                $appointmentServiceId = (int) substr($name, strlen('servicesToComplete.'));
                $service = $this->appointment->services->firstWhere('id', $appointmentServiceId);

                if ($service?->service_id) {
                    $this->selectFirstCouponForService((int) $service->service_id);
                }
            }

            $this->calculateTotals();
        } elseif (str_starts_with($name, 'selectedCouponIds')) {
            $this->normalizeSelectedCouponIds();
            $this->calculateTotals();
        }
    }

    /**
     * Livewire re-queries the appointment on every request, so pending (unsaved) services must be re-attached.
     */
    public function hydrate(): void
    {
        $this->attachPendingServices();
    }

    private function attachPendingServices(): void
    {
        if (empty($this->pendingServices)) {
            return;
        }

        $persisted = $this->appointment->services->filter(fn ($service) => $service->exists);

        $pending = collect($this->pendingServices)->map(function (array $data, $tempId) {
            $service = (new AppointmentService)->forceFill([
                'id' => (int) $tempId,
                'appointment_id' => $this->appointment->id,
                'service_id' => $data['service_id'],
                'unregistered_service' => $data['unregistered_service'],
                'covered' => $data['covered'],
                'status' => AppointmentStatus::COMPLETED->value,
            ]);
            $service->setRelation('appointment', $this->appointment);

            return $service;
        })->values();

        $this->appointment->setRelation('services', $persisted->concat($pending)->values());
    }

    /**
     * Keep a newly selected service in memory; it is only stored once the payment is confirmed.
     */
    public function registerNewService(array $serviceData): void
    {
        if (! $this->canManageServices) {
            return;
        }

        $tempId = min(array_merge([0], array_keys($this->pendingServices))) - 1;

        $this->pendingServices[$tempId] = [
            'service_id' => $serviceData['id'] ?? null,
            'unregistered_service' => $serviceData['unregistered_service'] ?? null,
            'covered' => ! empty($serviceData['included']) ? 1 : 0,
        ];

        $this->attachPendingServices();

        $pendingService = $this->appointment->services->firstWhere('id', $tempId);

        $this->servicesToComplete[$tempId] = true;
        $this->servicePrices[$tempId] = $this->defaultServicePrice($pendingService);
    }

    /**
     * Reload the appointment services collection and recalculate totals.
     */
    public function refreshAppointmentServices(): void
    {
        $this->appointment->load('services.service:id,name');
        $this->attachPendingServices();
        $this->syncSubtotalWithServices();
        $this->calculateTotals();
    }

    /**
     * Store the pending services and remap their temporary ids to the persisted ones.
     */
    private function persistPendingServices(): void
    {
        foreach ($this->pendingServices as $tempId => $data) {
            $created = AppointmentService::create([
                'appointment_id' => $this->appointment->id,
                'service_id' => $data['service_id'],
                'unregistered_service' => $data['unregistered_service'],
                'covered' => $data['covered'],
                'status' => AppointmentStatus::COMPLETED->value,
            ]);

            $this->servicesToComplete[$created->id] = $this->servicesToComplete[$tempId] ?? true;
            $this->servicePrices[$created->id] = $this->servicePrices[$tempId] ?? '';
            unset($this->servicesToComplete[$tempId], $this->servicePrices[$tempId]);
        }

        $this->pendingServices = [];
        $this->appointment->load('services.service:id,name');
    }

    /**
     * Sum the doctor's price for every service marked as completed and use it as the account subtotal.
     */
    private function syncSubtotalWithServices(): void
    {
        if (! $this->canManageServices && ! $this->canCapturePrices) {
            return;
        }

        $this->subtotal = $this->formatMoney($this->calculateServicesSubtotal());
    }

    /**
     * Sum the price captured per service for every service marked as completed.
     */
    private function calculateServicesSubtotal(): float
    {
        return $this->appointment->services->reduce(function ($carry, $service) {
            if (! $this->isServiceCompleted($service)) {
                return $carry;
            }

            $price = $this->parseMoney($this->servicePrices[$service->id] ?? 0);

            return $carry + $price;
        }, 0.0);
    }

    private function getDoctorPrices(array $serviceIds)
    {
        return DoctorService::where('doctor_id', $this->appointment->doctor_id)
            ->whereIn('service_id', $serviceIds)
            ->pluck('price', 'service_id');
    }

    /**
     * Get the price of a single service, falling back to the service's default price.
     */
    private function getServicePrice(int $serviceId): float
    {
        $price = $this->getDoctorPrices([$serviceId])[$serviceId]
            ?? Service::where('id', $serviceId)->value('price')
            ?? 0;

        return (float) $price;
    }

    private function getCouponServiceAmount(int $serviceId): float
    {
        $service = $this->appointment->services->firstWhere('service_id', $serviceId);

        if (! $service || ! $this->isServiceCompleted($service)) {
            return 0;
        }

        if ($service->subtotal !== null) {
            return (float) $service->subtotal;
        }

        $capturedPrice = $this->servicePrices[$service->id] ?? null;

        return $capturedPrice !== null && $capturedPrice !== ''
            ? $this->parseMoney($capturedPrice)
            : $this->getServicePrice($serviceId);
    }

    public function updatedSubtotal(): void
    {
        $this->calculateTotals();
    }

    public function updatedSelectedCouponId(): void
    {
        $this->calculateTotals();
    }

    public function save(): void
    {
        if (($this->canManageServices || $this->canCapturePrices) && ! collect($this->servicesToComplete)->contains(true)) {
            $this->addError('servicesToComplete', 'Debe marcar al menos un servicio como realizado.');

            return;
        }

        $allServicesCovered = $this->allCompletedServicesCovered();

        if ($this->parseMoney($this->subtotal) <= 0 && ! $allServicesCovered) {
            $this->addError('subtotal', 'Ingrese un monto valido.');

            return;
        }

        $this->validatePaymentFields();

        $this->dispatch('open-payment-modal');
    }

    public function confirmPayment(?bool $willUploadResultsLater = null)
    {
        $isClosingAccount = $this->canManageServices || $this->canCapturePrices;

        if ($isClosingAccount && ! collect($this->servicesToComplete)->contains(true)) {
            $this->addError('servicesToComplete', 'Debe marcar al menos un servicio como realizado.');

            return;
        }

        // Si el proveedor debe confirmar la carga de resultados, no se procede hasta obtener la respuesta.
        if ($isClosingAccount && $this->requiresResultsConfirmation && $willUploadResultsLater === null) {
            return;
        }

        $this->validatePaymentFields();

        $subtotal = $this->parseMoney($this->subtotal);
        $allServicesCovered = $this->allCompletedServicesCovered();

        if ($subtotal <= 0 && ! $allServicesCovered) {
            $this->addError('subtotal', 'Ingrese un monto valido.');

            return;
        }

        if ($isClosingAccount) {
            $this->persistPendingServices();
            $this->persistServicesCompletion();
        }

        // Debe ir antes de persistServiceFinancials(): llena $serviceFinancials y los totales del appointment.
        $this->calculateTotals();

        if ($isClosingAccount) {
            $this->redeemPolicyServices();
        }

        if ((float) $this->appointment->coupon_discount <= 0) {
            foreach ($this->selectedCouponBenefits() as $selectedBenefit) {
                $selectedBenefit->increment('used');
                $this->storeRedeemedCoupon($selectedBenefit);
            }
        }

        $attachmentPath = $this->appointment->payment_attachment_path;
        $attachmentName = $this->appointment->payment_attachment_name;

        if ($this->payment_attachment) {
            $attachmentPath = $this->payment_attachment->store('payment-attachments');
            $attachmentName = $this->payment_attachment->getClientOriginalName();
        }

        $updateData = [
            'subtotal' => $subtotal,
            'coupon_discount' => 0,
            'user_payment' => $this->parseMoney($this->user_payment),
            'commission' => $this->parseMoney($this->commision),
            'total' => $this->parseMoney($this->total),
            'payment_method' => $this->payment_method,
            'payment_reference' => $this->payment_reference,
            'payment_attachment_path' => $attachmentPath,
            'payment_attachment_name' => $attachmentName,
        ];

        // Una cita Booked pasa a Completed al cerrar su cuenta; una atendida pendiente de liquidar queda Completed,
        // salvo que el proveedor indique que subira los resultados despues, en cuyo caso queda ResultsPending.
        if ($isClosingAccount) {
            $updateData['status'] = ($this->requiresResultsConfirmation && $willUploadResultsLater === true)
                ? AppointmentStatus::RESULTS_PENDING
                : AppointmentStatus::COMPLETED;
        }

        $this->appointment->update($updateData);
        $this->persistServiceFinancials();

        $totalCouponDiscount = $this->appointment->services->sum('coupon_discount');
        $this->appointment->update(['coupon_discount' => $totalCouponDiscount]);

        $this->dispatch('close-payment-modal');
        $this->paymentSaved = true;
        $this->paymentSuccessMessage = 'Pago realizado con exito.';

        $this->dispatch(
            'notify',
            type: 'success',
            content: $this->paymentSuccessMessage,
            duration: 4000
        );

        $this->dispatch(
            'payment-completed',
            ticketUrl: route('receptionist.payment.ticket', ['appointment' => $this->appointment->id, 'type' => 'member']),
            redirectUrl: route('receptionist.appointments', ['tab' => 'paid'])
        );

        $this->reset('payment_attachment');
    }

    /**
     * Marca el cupón en los servicios realizados que cubre (service_id directo o pivote).
     */
    private function storeRedeemedCoupon($benefit): void
    {
        if (! $benefit->coupon_id) {
            return;
        }

        $serviceIds = $this->couponServiceIds($benefit);

        $completedServices = $this->appointment->services->filter(
            fn ($service) => $this->isServiceCompleted($service)
        );

        if ($serviceIds !== []) {
            $completedServices = $completedServices->whereIn('service_id', $serviceIds);
        }

        foreach ($completedServices as $service) {
            $service->update(['coupon_id' => $benefit->coupon_id]);
        }
    }

    private function validatePaymentFields(): void
    {
        $this->validate([
            'payment_method' => ['required', Rule::in(['CS', 'CC', 'DC', 'TR', 'SI'])],
            'payment_reference' => ['required', 'string', 'max:100'],
            'payment_attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:2048'],
        ], [
            'payment_method.required' => 'Seleccione un metodo de pago.',
            'payment_method.in' => 'Seleccione un metodo de pago valido.',
            'payment_reference.required' => 'Ingrese la referencia de pago.',
            'payment_attachment.mimes' => 'El comprobante debe ser PDF, JPG o PNG.',
            'payment_attachment.max' => 'El comprobante no debe superar 2MB.',
        ]);
    }

    public function checkCouponAvailability(): void
    {
        $this->hasCouponAvailable = false;
        $this->availableCoupons = collect();

        $policy = $this->appointment->user->policy;

        if (! $policy) {
            $this->selectedCouponIds = [];

            return;
        }

        $policyId = $policy->type === 'Member' ? $policy->parent_policy_id : $policy->id;

        $serviceIds = $this->appointment->services
            ->filter(fn ($service) => $this->isServiceCompleted($service))
            ->pluck('service_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $subtotal = $this->parseMoney($this->subtotal);

        if ($serviceIds === []) {
            $this->selectedCouponIds = [];

            return;
        }

        $this->availableCoupons = PolicyService::with('coupon.services')
            ->where('policy_id', $policyId)
            ->whereNotNull('coupon_id')
            ->whereColumn('used', '<', 'included')
            ->orderBy('id')
            ->whereHas('coupon', function ($query) use ($serviceIds, $subtotal) {
                $query->whereHas('doctors', function ($dq) {
                    $dq->where('doctor_id', $this->appointment->doctor_id);
                })
                    ->where(function ($serviceQuery) use ($serviceIds) {
                        $serviceQuery
                            ->whereIn('service_id', $serviceIds)
                            ->orWhereHas('services', function ($sq) use ($serviceIds) {
                                $sq->whereIn('services.id', $serviceIds);
                            })
                            ->orWhere(function ($q) {
                                $q->whereNull('service_id')
                                    ->whereDoesntHave('services');
                            });
                    })
                    ->where(function ($limitMinQuery) use ($subtotal) {
                        $limitMinQuery->where('limit_min', '<=', 0)
                            ->orWhere('limit_min', '<=', $subtotal);
                    })
                    ->where(function ($limitMaxQuery) use ($subtotal) {
                        $limitMaxQuery->where('limit_max', '<=', 0)
                            ->orWhere('limit_max', '>', $subtotal);
                    });
            })
            ->get()
            ->values();

        if ($this->availableCoupons->isNotEmpty()) {
            $this->hasCouponAvailable = true;
        } else {
            $this->selectedCouponIds = [];
        }

        $this->normalizeSelectedCouponIds();
    }

    private function selectFirstCouponForService(int $serviceId): void
    {
        $benefit = $this->availableCoupons->first(
            fn ($benefit) => in_array($serviceId, $this->couponServiceIds($benefit), true)
        );

        if (! $benefit) {
            return;
        }

        $newCovered = $this->completedCouponServiceIds($benefit);

        $this->selectedCouponIds = array_values(array_filter(
            $this->selectedCouponIds,
            function ($selectedId) use ($newCovered) {
                $selectedBenefit = $this->availableCoupons->firstWhere('id', (int) $selectedId);

                if (! $selectedBenefit || $this->isGlobalCoupon($selectedBenefit)) {
                    return false;
                }

                // Se conserva solo si no comparte servicios con el nuevo cupón
                return array_intersect(
                    $this->completedCouponServiceIds($selectedBenefit),
                    $newCovered
                ) === [];
            }
        ));

        $this->selectedCouponIds[] = $benefit->id;
        $this->normalizeSelectedCouponIds();
    }

    private function normalizeSelectedCouponIds(): void
    {
        $selectedIds = [];
        $usedServiceIds = [];

        foreach ($this->selectedCouponIds as $selectedId) {
            $benefit = $this->availableCoupons->firstWhere('id', (int) $selectedId);

            if (! $benefit) {
                continue;
            }

            if ($this->isGlobalCoupon($benefit)) {
                if ($selectedIds === []) {
                    $selectedIds[] = $benefit->id;
                }

                break;
            }

            $covered = $this->completedCouponServiceIds($benefit);

            // Ningún servicio cubierto está realizado, o ya lo usa otro cupón
            if ($covered === [] || array_intersect($covered, $usedServiceIds) !== []) {
                continue;
            }

            $selectedIds[] = $benefit->id;
            $usedServiceIds = array_merge($usedServiceIds, $covered);
        }

        $this->selectedCouponIds = $selectedIds;
    }

    private function selectedCouponBenefits(): Collection
    {
        $selectedIds = array_map('intval', $this->selectedCouponIds);

        return $this->availableCoupons
            ->filter(function ($benefit) use ($selectedIds) {
                if (! in_array((int) $benefit->id, $selectedIds, true)) {
                    return false;
                }

                return $this->isGlobalCoupon($benefit)
                    || $this->completedCouponServiceIds($benefit) !== [];
            })
            ->values();
    }

    public function canSelectCoupon(int $benefitId): bool
    {
        $benefit = $this->availableCoupons->firstWhere('id', $benefitId);

        if (! $benefit || in_array($benefitId, $this->selectedCouponIds)) {
            return (bool) $benefit;
        }

        $isGlobal = $this->isGlobalCoupon($benefit);
        $covered = $this->completedCouponServiceIds($benefit);

        if (! $isGlobal && $covered === []) {
            return false;
        }

        foreach ($this->selectedCouponBenefits() as $selectedBenefit) {
            if ($isGlobal || $this->isGlobalCoupon($selectedBenefit)) {
                return false;
            }

            if (array_intersect($covered, $this->completedCouponServiceIds($selectedBenefit)) !== []) {
                return false;
            }
        }

        return true;
    }

    /** IDs de servicios que cubre el beneficio (service_id directo o pivote). */
    private function couponServiceIds($benefit): array
    {
        $coupon = $benefit?->coupon;

        return $coupon ? $coupon->serviceIds() : [];
    }

    /** Servicios que cubre el cupón Y que están realizados en la cita. */
    private function completedCouponServiceIds($benefit): array
    {
        return array_values(array_filter(
            $this->couponServiceIds($benefit),
            fn ($id) => $this->hasCompletedCouponService($id)
        ));
    }

    /** Cupón sin ningún servicio asignado: aplica a todo y es exclusivo. */
    private function isGlobalCoupon($benefit): bool
    {
        return $this->couponServiceIds($benefit) === [];
    }

    private function hasCompletedCouponService(int $serviceId): bool
    {
        return $this->appointment->services->contains(
            fn ($service) => (int) $service->service_id === $serviceId
                && $this->isServiceCompleted($service)
        );
    }

    private function calculateTotals(): void
    {
        $this->checkCouponAvailability();

        $this->serviceFinancials = [];

        $doctor = $this->appointment->doctor;

        if (! $doctor) {
            $totalSubtotal = 0;
            foreach ($this->appointment->services as $service) {
                if ($this->isServiceCompleted($service)) {
                    $amount = $this->getCouponServiceAmount($service->service_id);
                    $totalSubtotal += $amount;

                    $this->serviceFinancials[$service->id] = [
                        'subtotal' => $amount,
                        'coupon_discount' => 0,
                        'user_payment' => $amount,
                        'commission' => 0,
                        'total' => $amount,
                    ];
                }
            }
            $this->couponDiscountValue = 0;
            $this->user_payment = $this->formatMoney($totalSubtotal);
            $this->commision = '0.00';
            $this->total = $this->formatMoney($totalSubtotal);

            return;
        }

        $doctorCommissionPercent = $doctor->commission / 100;
        $doctorDiscountPercent = $doctor->discount / 100;

        $this->normalizeSelectedCouponIds();
        $selectedBenefits = $this->selectedCouponBenefits();
        $serviceCouponMap = $this->mapCouponsToServices($selectedBenefits);
        $proportionalDiscounts = $this->calculateProportionalAmountCouponDiscounts($selectedBenefits);

        $totalPatientPayment = 0;
        $totalInmaxPays = 0;
        $totalSubtotal = 0;
        $this->couponDiscountValue = 0;

        foreach ($this->appointment->services as $service) {
            if (! $this->isServiceCompleted($service)) {
                continue;
            }

            $servicePrice = $this->getCouponServiceAmount($service->service_id);
            $totalSubtotal += $servicePrice;

            $coupon = $serviceCouponMap[$service->service_id] ?? null;
            $couponDiscount = 0;

            if ($coupon) {
                $benefit = $selectedBenefits->firstWhere('coupon.id', $coupon->id);
                $benefitId = $benefit ? $benefit->id : null;
                $patientCharge = $this->calculatePatientChargeWithCoupon($servicePrice, $coupon, $proportionalDiscounts, $service->service_id, $benefitId);
                $inmaxPays = $this->calculateInmaxPaysWithCoupon($servicePrice, $patientCharge, $coupon, $doctorDiscountPercent);
                $couponDiscount = $servicePrice - $patientCharge;
                $this->couponDiscountValue += $couponDiscount;
            } else {
                $patientCharge = $this->calculatePatientChargeNoCoupon($servicePrice, $doctorDiscountPercent);
                $inmaxPays = 0;
            }

            // Misma fórmula que el total del appointment, aplicada por servicio: la suma de los servicios
            // coincide con el appointment (salvo centavos de redondeo, que persistServiceFinancials() absorbe).
            $serviceCommission = ($patientCharge * $doctorCommissionPercent) - $inmaxPays;

            $this->serviceFinancials[$service->id] = [
                'subtotal' => $servicePrice,
                'coupon_discount' => $couponDiscount,
                'user_payment' => $patientCharge,
                'commission' => $serviceCommission,
                'total' => $patientCharge - $serviceCommission,
            ];

            $totalPatientPayment += $patientCharge;
            $totalInmaxPays += $inmaxPays;
        }

        $this->subtotal = $this->formatMoney($totalSubtotal);
        $this->user_payment = $this->formatMoney($totalPatientPayment);

        $inMaxCommission = ($totalPatientPayment * $doctorCommissionPercent) - $totalInmaxPays;

        $this->commision = $this->formatMoney($inMaxCommission);
        $this->total = $this->formatMoney($totalPatientPayment - $inMaxCommission);
    }

    private function parseMoney(null|string|float|int $value): float
    {
        return (float) str_replace(',', '', (string) ($value ?? 0));
    }

    /**
     * Sum the captured price of completed services covered by the policy (patient owes nothing for these).
     */
    private function calculateCoveredServicesAmount(): float
    {
        return $this->appointment->services->reduce(function ($carry, $service) {
            if (! $this->isServiceCompleted($service) || ! $service->covered) {
                return $carry;
            }

            return $carry + $this->parseMoney($this->servicePrices[$service->id] ?? 0);
        }, 0.0);
    }

    private function allCompletedServicesCovered(): bool
    {
        $completedServices = $this->appointment->services
            ->filter(fn ($service) => $this->isServiceCompleted($service));

        return $completedServices->isNotEmpty()
            && $completedServices->every(fn ($service) => (bool) $service->covered);
    }

    private function isServiceCompleted(AppointmentService $service): bool
    {
        if ($this->canManageServices || $this->canCapturePrices) {
            return (bool) ($this->servicesToComplete[$service->id] ?? false);
        }

        return $service->status === AppointmentStatus::COMPLETED->value;
    }

    private function persistServicesCompletion(): void
    {
        $appointmentServices = $this->appointment->services->keyBy('id');

        foreach ($this->servicesToComplete as $serviceId => $isDone) {
            if (! isset($appointmentServices[$serviceId])) {
                continue;
            }

            $appointmentServices[$serviceId]->update([
                'status' => $isDone ? AppointmentStatus::COMPLETED->value : AppointmentStatus::CANCELLED->value,
            ]);
        }

        // El ticket requiere una nota; las citas Booked aun no tienen una
        AppointmentNote::firstOrCreate(['appointment_id' => $this->appointment->id]);

        $this->appointment->load('services.service:id,name', 'note');
    }

    /**
     * Consume the policy's included-service benefits for every completed service (mirrors DRNotesPage::redeem()).
     */
    private function redeemPolicyServices(): void
    {
        $policy = $this->appointment->user->policy;

        if (! $policy) {
            return;
        }

        $policyId = $policy->type === 'Member' ? $policy->parent_policy_id : $policy->id;

        foreach ($this->appointment->services as $service) {
            if (! $this->isServiceCompleted($service) || ! $service->service_id) {
                continue;
            }

            $benefit = PolicyService::where('policy_id', $policyId)
                ->where('service_id', $service->service_id)
                ->orderByRaw('used < included DESC') // Prioritize ones with remaining space
                ->first();

            if ($benefit) {
                $service->update(['coupon_id' => $benefit->coupon_id]);

                if ($benefit->used < $benefit->included) {
                    $benefit->increment('used');
                } else {
                    $benefit->increment('extra');
                }
            }
        }
    }

    /**
     * Guarda el desglose financiero de cada servicio realizado.
     *
     * Los valores salen de calculateTotals() (misma fórmula que el appointment), así que no se recalcula nada aquí.
     * Cada servicio se redondea a 2 decimales y el residuo de centavos se absorbe en el último servicio
     * para que la suma por servicio sea exactamente igual a los totales del appointment.
     */
    private function persistServiceFinancials(): void
    {
        if (! $this->canManageServices && ! $this->canCapturePrices) {
            return;
        }

        $rows = collect($this->serviceFinancials)->map(fn ($row) => array_map(
            fn ($value) => round($value, 2),
            $row
        ));

        if ($rows->isEmpty()) {
            return;
        }

        $lastId = $rows->keys()->last();
        $targets = [
            'user_payment' => $this->parseMoney($this->user_payment),
            'commission' => $this->parseMoney($this->commision),
            'total' => $this->parseMoney($this->total),
        ];

        foreach ($targets as $column => $target) {
            $diff = round($target - $rows->sum($column), 2);

            if ($diff !== 0.0) {
                $row = $rows[$lastId];
                $row[$column] = round($row[$column] + $diff, 2);
                $rows[$lastId] = $row;
            }
        }

        foreach ($this->appointment->services as $service) {
            if ($rows->has($service->id)) {
                $service->update($rows[$service->id]);
            }
        }
    }

    private function formatMoney(null|string|float|int $value): string
    {
        return number_format($this->parseMoney($value), 2, '.', ',');
    }

    /** IDs de servicios que cubre un cupón (service_id directo o pivote). */
    private function getServiceCouponServiceIds($coupon): array
    {
        return $coupon->serviceIds();
    }

    private function calculateProportionalAmountCouponDiscounts($selectedBenefits): array
    {
        $discounts = []; // Format: [$serviceId][$benefitId] = discountAmount

        foreach ($selectedBenefits as $benefit) {
            $coupon = $benefit->coupon;

            if ($coupon->type !== 'Amount') {
                continue;
            }

            $couponServiceIds = $this->getServiceCouponServiceIds($coupon);
            if (count($couponServiceIds) <= 1) {
                continue;
            }

            $totalPrice = 0;
            $servicePrices = [];

            foreach ($this->appointment->services as $service) {
                if (! $this->isServiceCompleted($service) || ! in_array((int) $service->service_id, $couponServiceIds)) {
                    continue;
                }

                $servicePrice = $this->getCouponServiceAmount($service->service_id);
                $totalPrice += $servicePrice;
                $servicePrices[(int) $service->service_id] = $servicePrice;
            }

            if ($totalPrice > 0) {
                foreach ($servicePrices as $serviceId => $servicePrice) {
                    $proportion = $servicePrice / $totalPrice;
                    $discount = round((float) $coupon->value * $proportion, 2);
                    $discounts[$serviceId][$benefit->id] = $discount;
                }
            }
        }

        return $discounts;
    }

    private function mapCouponsToServices($selectedBenefits): array
    {
        $couponMap = [];

        foreach ($selectedBenefits as $benefit) {
            $coupon = $benefit->coupon;
            $couponServiceIds = $this->getServiceCouponServiceIds($coupon);

            // Map coupon to all its services
            foreach ($couponServiceIds as $serviceId) {
                if (! isset($couponMap[$serviceId])) {
                    $couponMap[$serviceId] = $coupon;
                }
            }
        }

        return $couponMap;
    }

    private function calculatePatientChargeWithCoupon(float $servicePrice, $coupon, ?array $proportionalDiscounts = null, ?int $serviceId = null, ?int $benefitId = null): float
    {
        $discount = 0;

        if ($coupon->type === 'Amount') {
            // Check if this is a multi-service Amount coupon with proportional discount
            $couponServiceIds = $this->getServiceCouponServiceIds($coupon);
            if (count($couponServiceIds) > 1 && $proportionalDiscounts !== null && $serviceId !== null && $benefitId !== null) {
                // Use pre-calculated proportional discount
                $discount = $proportionalDiscounts[$serviceId][$benefitId] ?? (float) $coupon->value;
            } else {
                // Single service or no proportional calculation
                $discount = (float) $coupon->value;
            }
        } elseif ($coupon->type === 'Percentage') {
            $discount = $servicePrice * ((float) $coupon->value / 100);
        } elseif ($coupon->type === 'Service') {
            $discount = $servicePrice;
        }

        return max(0, $servicePrice - $discount);
    }

    private function calculatePatientChargeNoCoupon(float $servicePrice, float $doctorDiscountPercent): float
    {
        return $servicePrice * (1 - $doctorDiscountPercent);
    }

    private function calculateInmaxPaysWithCoupon(float $servicePrice, float $patientCharge, $coupon, float $doctorDiscountPercent): float
    {
        $priceWithDiscount = $servicePrice * (1 - $doctorDiscountPercent);
        $inmaxPaysAmount = $priceWithDiscount - $patientCharge;
        if ($inmaxPaysAmount < 0) {
            $inmaxPaysAmount = 0;
        }

        $inmaxCoveragePercent = (float) ($coupon->inmax_coverage_percent ?? 0) / 100;

        return $inmaxPaysAmount * $inmaxCoveragePercent;
    }
}

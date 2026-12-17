<?php

namespace App\Livewire\Policies;

use App\Models\Policy;
use App\Models\PolicyLegalInformation;
use App\Models\PolicyService;
use App\Models\User;
use App\Services\Auth\PinSetupTokenService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Barryvdh\DomPDF\Facade\Pdf;

class PoliciesPage extends Component
{
    use WithFileUploads;

    #[Url(as: 'tab')]
    public string $tab = 'inactive';

    public ?int $policyId = null;
    public ?string $policyType = null;
    public bool $newMember = false;
    public string $policy_number = '';
    public string $policy_user_name = '';
    public ?string $lastPinSetupUrl = null;
    public ?string $lastPinSetupName = null;
    public ?string $lastPinSetupPhone = null;

    public $payment_method = null;
    public $payment_reference = null;
    public $requires_invoice = false;
    public $payment_attachment = null;
    public $reactivation = false;

    public $percentage = 0;
    public $total_included;
    public $total_used;
    public $total_extra;
    public $services = [];
    public $policy_type;
    public $icon;

    public function setTab(string $tab): void
    {
        if (! in_array($tab, ['all', 'active', 'inactive', 'cancelled'], true)) {
            return;
        }

        $this->tab = $tab;
    }

    #[Layout('layouts.app')]
    public function render()
    {
        return view('livewire.policies.policies-page');
    }

    #[On('editPolicy')]
    public function edit(int $policyId): void
    {
        $policy = Policy::query()->findOrFail($policyId);

        $this->policyType = $policy->plan->type;
        $this->policyId = $policyId;

        $this->dispatch('open-policy-modal');
    }

    #[On('addMember')]
    public function addMember(int $policyId): void
    {
        $this->policyType = 'Individual';
        $this->policyId = $policyId;
        $this->newMember = true;

        $this->dispatch('open-policy-modal');
    }

    #[On('showStatus')]
    public function showStatus(int $policyId): void
    {
        $policy = Policy::query()->findOrFail($policyId);
        $this->policy_number = $policy->number;
        $this->policy_user_name = $policy->user->name;

        $policyId = $policy->type === 'Member' 
            ? $policy->parent_policy_id 
            : $policy->id;
        
            $this->services = PolicyService::with([
                'service', 
                'coupon',
            ])
            ->where('policy_id', $policyId)
            ->get();

        $sum = PolicyService::where('policy_id', $policyId)
            ->selectRaw('SUM(included) as total_included, SUM(used) as total_used, SUM(extra) as total_extra')
            ->first();

        $this->policy_type = match ($policy->type) {
            'Individual' => 'Individual',
            'Pet' => 'Mascotas',
            default => 'Colectiva',
        };
        $this->icon = match ($policy->type) {
            'Individual' => 'user',
            'Pet' => 'heart',
            default => 'user-group',
        };
        $this->total_included = $sum->total_included ?? 0;
        $this->total_used = $sum->total_used ?? 0;
        $this->total_extra = $sum->total_extra ?? 0;
        $this->percentage = $this->total_included > 0 ? round(($this->total_used / $this->total_included) * 100) : 0;

        $this->dispatch('open-status-modal');
    }

    #[On('activatePolicy')]
    public function activate(int $policyId): void
    {
        $policy = Policy::query()->findOrFail($policyId);

        $this->policyId = $policyId;
        $this->policy_number = $policy->number;
        $this->policy_user_name = $policy->user->name;
        $this->payment_method = $policy->payment_method;
        $this->payment_reference = $policy->payment_reference;
        $this->requires_invoice = $policy->payment_requires_invoice ? ['1'] : [];

        if($policy->payment_method){
            $this->reactivation = true;
        }

        $this->dispatch('open-activation-modal');
    }

    #[On('deactivatePolicy')]
    public function deactivate(int $policyId): void
    {
        $policy = Policy::query()->findOrFail($policyId);

        $this->policyId = $policyId;
        $this->policy_number = $policy->number;
        $this->policy_user_name = $policy->user->name;

        $this->dispatch('open-deactivation-modal');
    }

    #[On('cancelPolicy')]
    public function cancel(int $policyId): void
    {
        $policy = Policy::query()->findOrFail($policyId);

        $this->policyId = $policyId;
        $this->policy_number = $policy->number;
        $this->policy_user_name = $policy->user->name;

        $this->dispatch('open-cancel-modal');
    }

    public function confirmActivation(PinSetupTokenService $tokenService): void
    {
        $policy = Policy::query()->findOrFail($this->policyId);

        if ($policy->status === 'Active') {
            $this->dispatch(
                'notify',
                type: 'info',
                content: 'La membresía ya estaba activa. No se envio un nuevo enlace de PIN.',
                duration: 4000
            );

            $this->dispatch('close-activation-modal');

            return;
        }

        if(!$this->reactivation)
        {
            $start = Carbon::now();
            $end = Carbon::now()->addYear();
            $path = null;
            $originalName = null;

            if($this->payment_attachment)
            {
                $file = $this->payment_attachment;
                $path = $file->store('attachments');
                $originalName = $file->getClientOriginalName();
            }

            $requiresInvoice = is_array($this->requires_invoice)
                ? in_array('1', $this->requires_invoice, true)
                : filter_var($this->requires_invoice, FILTER_VALIDATE_BOOLEAN);

            $policy->update([
                'status' => 'Active',
                'start_date' => $start,
                'end_date' => $end,
                'payment_method' => $this->payment_method,
                'payment_reference' => $this->payment_reference,
                'payment_file_path' => $path,
                'payment_file_name' => $originalName,
                'payment_requires_invoice' => $requiresInvoice,
            ]);

            if ($policy->type === 'Pet') {
                $basePhone = $policy->user->clean_phone;
                $primaryUser = User::query()
                    ->where('phone', $basePhone)
                    ->orWhere('phone', "{$basePhone}-01")
                    ->first() ?? $policy->parentPolicy?->user ?? $policy->user;

                if ($primaryUser->pin_set_at) {
                    $policy->user->forceFill([
                        'pin' => $primaryUser->pin,
                        'pin_set_at' => $primaryUser->pin_set_at,
                    ])->save();

                    $content = '¡Membresía de mascota activada exitosamente!';
                } else {
                    $result = $tokenService->generateSetupLink(
                        $primaryUser,
                        Auth::user(),
                        PinSetupTokenService::PURPOSE_ACTIVATION
                    );

                    $this->lastPinSetupUrl = $result['url'];
                    $this->lastPinSetupName = $primaryUser->name;
                    $this->lastPinSetupPhone = $primaryUser->clean_phone;

                    $content = match (true) {
                        ($result['whatsapp']['ok'] ?? false) => 'Membresía de mascota activada y enlace de PIN enviado al titular por WhatsApp.',
                        ($result['whatsapp']['attempted'] ?? false) => 'Membresía de mascota activada. No se pudo enviar WhatsApp, enlace disponible para prueba.',
                        default => 'Membresía de mascota activada. Falta configurar WhatsApp, enlace disponible para prueba.',
                    };
                }
            } else {
                $purpose = $policy->user->pin_set_at
                    ? PinSetupTokenService::PURPOSE_RESET
                    : PinSetupTokenService::PURPOSE_ACTIVATION;

                $result = $tokenService->generateSetupLink($policy->user, Auth::user(), $purpose);

                $this->lastPinSetupUrl = $result['url'];
                $this->lastPinSetupName = $policy->user->name;
                $this->lastPinSetupPhone = $policy->user->clean_phone;

                $content = match (true) {
                    ($result['whatsapp']['ok'] ?? false) => 'Membresía activada y enlace de PIN enviado por WhatsApp.',
                    ($result['whatsapp']['attempted'] ?? false) => 'Membresía activada. No se pudo enviar WhatsApp, enlace disponible para prueba.',
                    default => 'Membresía activada. Falta configurar WhatsApp, enlace disponible para prueba.',
                };
            }
        }
        else
        {
            $policy->update([
                'status' => 'Active',
            ]);

            $content = '¡Membresía reactivada exitosamente!';
        }

        $this->dispatch(
            'notify',
            type: 'success',
            content: $content,
            duration: 4000
        );

        $this->payment_method = null;
        $this->payment_reference = null;
        $this->payment_attachment = null;
        $this->requires_invoice = null;

        $this->dispatch('close-activation-modal');
        $this->dispatch('pg:eventRefresh-policiesTable');
    }

    public function confirmDeactivation(): void
    {
        $policy = Policy::query()->findOrFail($this->policyId);

        $policy->update([
            'status' => 'Inactive',
        ]);

        $this->dispatch(
            'notify',
            type: 'success',
            content: '¡Membresía desactivada exitosamente!',
            duration: 4000
        );

        $this->dispatch('close-deactivation-modal');
        $this->dispatch('pg:eventRefresh-policiesTable');
    }

    public function confirmCancel(): void
    {
        $policy = Policy::query()->findOrFail($this->policyId);

        $policy->update([
            'status' => 'Cancelled',
            'end_date' => Carbon::now(),
        ]);

        $this->dispatch(
            'notify',
            type: 'success',
            content: '¡Membresía cancelada exitosamente!',
            duration: 4000
        );

        $this->dispatch('close-cancel-modal');
        $this->dispatch('pg:eventRefresh-policiesTable');
    }

    #[On('printPolicy')]
    public function print(int $policyId)
    {
        $legalInfo = PolicyLegalInformation::where('policy_id', $policyId)->first();
        $policy = Policy::find($policyId);

        $pdf = Pdf::loadView('pdf.contract', [
            'policy' => $policy,
            'info' => $legalInfo,
        ])->setPaper('legal', 'portrait');

        return response()->streamDownload(
            fn () => print($pdf->output()),
            "contract-{$policyId}.pdf"
        );
    }

    #[On('printPolicyTicket')]
    public function printTicket(int $policyId)
    {
        $policy = Policy::query()
            ->with(['user:id,name,company_id', 'user.company:id,name', 'plan:id,name,price', 'sales_user:id,name'])
            ->findOrFail($policyId);

        $paymentMethodMap = [
            'CS' => 'Efectivo',
            'CC' => 'Tarjeta de credito',
            'DC' => 'Tarjeta de debito',
            'TR' => 'Transferencia',
            'SI' => 'Sistema interno',
        ];

        $pdf = Pdf::loadView('pdf.policy-ticket', [
            'policy' => $policy,
            'contactEmail' => \App\Models\Parameter::where('type', 'RS')->where('key', 'Email')->value('value') ?? 'contacto@inmax.mx',
            'paymentMethodLabel' => $policy->payment_method ? ($paymentMethodMap[$policy->payment_method] ?? $policy->payment_method) : 'No registrado',
            'planPrice' => number_format((float) ($policy->plan?->price ?? 0), 2),
        ])->setPaper([0, 0, 226, 567], 'portrait');

        return response()->streamDownload(
            fn () => print($pdf->output()),
            "policy-ticket-{$policyId}.pdf"
        );
    }

    public function selectType(string $type): void
    {
        $this->policyType = in_array(strtolower($type), ['pet', 'pets'], true)
            ? 'Pet'
            : $type;
    }

    public function resetForm(): void
    {
        $this->policyId = null;
        $this->policyType = null;
        $this->newMember = false;
        $this->requires_invoice = null;
    }
}

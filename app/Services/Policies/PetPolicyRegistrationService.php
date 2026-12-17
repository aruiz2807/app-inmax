<?php

namespace App\Services\Policies;

use App\Models\Plan;
use App\Models\PlanBenefit;
use App\Models\PlanCoverage;
use App\Models\Policy;
use App\Models\PolicyService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PetPolicyRegistrationService
{
    /**
     * Create a pet policy linked to a root parent policy, generating its User record,
     * dummy email, suffixed phone, suffixed membership number, and included services.
     *
     * @param  array{
     *     name: string,
     *     pet_race: string,
     *     parent_policy_id: int,
     *     plan_id: int,
     *     sales_user_id?: int|null,
     *     path?: string|null
     * }  $payload
     */
    public function create(array $payload): Policy
    {
        return DB::transaction(function () use ($payload) {
            $parentPolicy = Policy::query()
                ->with('user')
                ->whereKey($payload['parent_policy_id'])
                ->whereNull('parent_policy_id')
                ->where('type', '!=', 'Pet')
                ->where('status', '!=', 'Cancelled')
                ->lockForUpdate()
                ->first();

            if (! $parentPolicy || ! $parentPolicy->user) {
                throw new InvalidArgumentException('La membresía principal seleccionada debe ser una membresía titular válida.');
            }

            $plan = Plan::query()
                ->whereKey($payload['plan_id'])
                ->where('type', 'Pet')
                ->where('status', 'Active')
                ->first();

            if (! $plan) {
                throw new InvalidArgumentException('Seleccione un plan de mascotas activo.');
            }

            $basePhone = $parentPolicy->user->clean_phone;
            $nextPhoneSuffix = $this->resolveNextPhoneSuffix($basePhone);
            $finalPhone = "{$basePhone}-{$nextPhoneSuffix}";

            $primaryUser = User::query()
                ->where('phone', $basePhone)
                ->orWhere('phone', "{$basePhone}-01")
                ->first() ?? $parentPolicy->user;

            $pin = $primaryUser?->pin;
            $dummyEmail = $this->generateDummyEmail($basePhone, $nextPhoneSuffix);
            $contactEmail = $parentPolicy->user->contact_email ?? $parentPolicy->user->email;

            $user = User::query()->create([
                'name' => $payload['name'],
                'profile' => 'User',
                'email' => $dummyEmail,
                'contact_email' => $contactEmail,
                'phone' => $finalPhone,
                'pet_race' => $payload['pet_race'],
                'company_id' => $parentPolicy->user->company_id,
                'password' => Hash::make($basePhone),
                'pin' => $pin,
                'pin_set_at' => $pin ? ($primaryUser->pin_set_at ?? now()) : null,
                'profile_photo_path' => $payload['path'] ?? null,
            ]);

            $policy = Policy::query()->create([
                'user_id' => $user->id,
                'sales_user_id' => $payload['sales_user_id'] ?? null,
                'plan_id' => $plan->id,
                'parent_policy_id' => $parentPolicy->id,
                'number' => $this->buildPetPolicyNumber($parentPolicy),
                'type' => 'Pet',
                'status' => 'Inactive',
            ]);

            $coverages = PlanCoverage::query()
                ->where('plan_id', $plan->id)
                ->get();

            foreach ($coverages as $coverage) {
                PolicyService::query()->create([
                    'policy_id' => $policy->id,
                    'service_id' => $coverage->service_id,
                    'coupon_id' => null,
                    'included' => $coverage->amount ?? $coverage->events ?? 0,
                ]);
            }

            $benefits = PlanBenefit::query()
                ->where('plan_id', $plan->id)
                ->get();

            foreach ($benefits as $benefit) {
                PolicyService::query()->create([
                    'policy_id' => $policy->id,
                    'service_id' => null,
                    'coupon_id' => $benefit->coupon_id,
                    'included' => $benefit->events ?? 0,
                ]);
            }

            return $policy->load(['user', 'parentPolicy.user', 'plan']);
        });
    }

    private function resolveNextPhoneSuffix(string $basePhone): string
    {
        $existingPhones = User::query()
            ->where('phone', $basePhone)
            ->orWhere('phone', 'like', $basePhone . '-%')
            ->pluck('phone');

        $maxSuffix = $existingPhones->map(function (string $phone) {
            $parts = explode('-', $phone, 2);
            if (! isset($parts[1])) {
                return 1;
            }

            return ctype_digit($parts[1]) ? (int) $parts[1] : 0;
        })->max() ?? 0;

        $next = max($existingPhones->count() + 1, $maxSuffix + 1);

        return str_pad((string) $next, 2, '0', STR_PAD_LEFT);
    }

    private function generateDummyEmail(string $basePhone, string $suffix): string
    {
        $candidate = "pet.{$basePhone}.{$suffix}@pets.inmax.local";

        while (User::query()->where('email', $candidate)->exists()) {
            $token = Str::lower(Str::random(6));
            $candidate = "pet.{$basePhone}.{$suffix}.{$token}@pets.inmax.local";
        }

        return $candidate;
    }

    private function buildPetPolicyNumber(Policy $parentPolicy): string
    {
        $childNumbers = Policy::query()
            ->where('parent_policy_id', $parentPolicy->id)
            ->pluck('number');

        $prefix = $parentPolicy->number . '-';
        $maxChildIndex = $childNumbers->map(function (string $number) use ($prefix) {
            if (! str_starts_with($number, $prefix)) {
                return 0;
            }

            $tail = substr($number, strlen($prefix));

            return ctype_digit($tail) ? (int) $tail : 0;
        })->max() ?? 0;

        $next = max($childNumbers->count() + 1, $maxChildIndex + 1);
        $suffix = str_pad((string) $next, 2, '0', STR_PAD_LEFT);

        return "{$parentPolicy->number}-{$suffix}";
    }
}

<?php

namespace App\Livewire\Forms;

use App\Models\Policy;
use App\Models\User;
use App\Services\Policies\PetPolicyRegistrationService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Form;

class PetPolicyForm extends Form
{
    public $name = '';
    public $pet_race = '';
    public $plan = null;
    public $parent_policy = null;
    public $sales_user = null;
    public $attachment = null;
    public $photo = '/img/pets.png';

    protected function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'pet_race' => ['required', 'string', 'max:100'],
            'plan' => [
                'required',
                Rule::exists('plans', 'id')
                    ->where('type', 'Pet')
                    ->where('status', 'Active'),
            ],
            'parent_policy' => [
                'required',
                Rule::exists('policies', 'id')
                    ->whereNull('parent_policy_id')
                    ->whereNot('type', 'Pet')
                    ->whereNot('status', 'Cancelled'),
            ],
            'sales_user' => ['nullable', 'exists:users,id'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png'],
        ];
    }

    protected function messages(): array
    {
        return [
            'name.required' => 'El nombre de la mascota es obligatorio.',
            'pet_race.required' => 'La raza o especie de la mascota es obligatoria.',
            'plan.required' => 'Seleccione un plan para mascotas.',
            'plan.exists' => 'Seleccione un plan de mascotas activo.',
            'parent_policy.required' => 'Seleccione la membresía principal.',
            'parent_policy.exists' => 'La membresía principal debe ser una membresía titular válida.',
        ];
    }

    public function store(PetPolicyRegistrationService $registrationService): Policy
    {
        $this->validate();

        $path = $this->attachment ? $this->optimizeAndStoreAttachment() : null;

        return $registrationService->create([
            'name' => trim((string) $this->name),
            'pet_race' => trim((string) $this->pet_race),
            'plan_id' => (int) $this->plan,
            'parent_policy_id' => (int) $this->parent_policy,
            'sales_user_id' => $this->sales_user ? (int) $this->sales_user : null,
            'path' => $path,
        ]);
    }

    public function set(Policy $policy): void
    {
        $this->name = $policy->user->name;
        $this->pet_race = (string) ($policy->user->pet_race ?? '');
        $this->plan = (string) $policy->plan_id;
        $this->parent_policy = (string) $policy->parent_policy_id;
        $this->sales_user = $policy->sales_user_id ? (string) $policy->sales_user_id : null;
        $this->photo = $policy->user->photo_url;
    }

    public function update(int $policyId): void
    {
        $policy = Policy::findOrFail($policyId);
        $user = User::findOrFail($policy->user_id);

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'pet_race' => ['required', 'string', 'max:100'],
            'plan' => [
                'required',
                Rule::exists('plans', 'id')->where('type', 'Pet'),
            ],
            'sales_user' => ['nullable', 'exists:users,id'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png'],
        ]);

        $path = $this->attachment
            ? $this->optimizeAndStoreAttachment()
            : $user->profile_photo_path;

        $user->update([
            'name' => trim((string) $this->name),
            'pet_race' => trim((string) $this->pet_race),
            'profile_photo_path' => $path,
        ]);

        $policy->update([
            'plan_id' => (int) $this->plan,
            'sales_user_id' => $this->sales_user ? (int) $this->sales_user : null,
        ]);
    }

    private function optimizeAndStoreAttachment(): string
    {
        $maxBytes = 2 * 1024 * 1024;
        $originalContent = file_get_contents($this->attachment->getRealPath());
        $sourceImage = $originalContent ? imagecreatefromstring($originalContent) : false;

        if ($sourceImage === false) {
            return $this->attachment->store('profile-photos', 'public');
        }

        $originalWidth = imagesx($sourceImage);
        $originalHeight = imagesy($sourceImage);
        $quality = 85;
        $scale = 1.0;
        $optimizedContent = null;

        while ($scale >= 0.4) {
            $targetImage = $sourceImage;

            if ($scale < 1.0) {
                $newWidth = max(1, (int) round($originalWidth * $scale));
                $newHeight = max(1, (int) round($originalHeight * $scale));

                $targetImage = imagecreatetruecolor($newWidth, $newHeight);
                imagecopyresampled(
                    $targetImage,
                    $sourceImage,
                    0,
                    0,
                    0,
                    0,
                    $newWidth,
                    $newHeight,
                    $originalWidth,
                    $originalHeight
                );
            }

            ob_start();
            imagejpeg($targetImage, null, $quality);
            $candidateContent = ob_get_clean();

            if ($targetImage !== $sourceImage) {
                imagedestroy($targetImage);
            }

            if ($candidateContent !== false) {
                $optimizedContent = $candidateContent;

                if (strlen($candidateContent) <= $maxBytes) {
                    break;
                }
            }

            if ($quality > 45) {
                $quality -= 10;
            } else {
                $scale -= 0.1;
                $quality = 75;
            }
        }

        imagedestroy($sourceImage);

        if (! $optimizedContent) {
            return $this->attachment->store('profile-photos', 'public');
        }

        $path = 'profile-photos/' . Str::uuid() . '.jpg';
        Storage::disk('public')->put($path, $optimizedContent);

        return $path;
    }
}

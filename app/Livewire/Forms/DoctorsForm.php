<?php

namespace App\Livewire\Forms;

use App\Enums\DoctorType;
use App\Models\User;
use App\Models\Doctor;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Attributes\Validate;
use Livewire\Form;
use Illuminate\Support\Facades\DB;

class DoctorsForm extends Form
{
    #[Validate('required')]
    public $type;

    #[Validate('required|string|max:255')]
    public $name = '';

    #[Validate('string|max:255')]
    public $business_name = '';

    #[Validate('required|string|email|max:255|unique:users,contact_email')]
    public $email = '';

    #[Validate('required|string|size:10|unique:users')]
    public $phone = '';

    #[Validate('required')]
    public $specialty = '';

    #[Validate('required_if:type,' . DoctorType::Doctor->value . '|string|max:25')]
    public $license = '';

    #[Validate('required_if:type,' . DoctorType::Doctor->value . '|string|max:100')]
    public $university = '';

    #[Validate('string|size:10')]
    public $contact_phone = '';

    #[Validate('required')]
    public $address = '';

    #[Validate('required|max:2048')]
    public $maps_url = '';

    #[Validate('numeric|min:0|max:100')]
    public $discount = 0;

    #[Validate('numeric|min:0|max:100')]
    public $commission = 0;

    protected function rules()
    {
        return [
            'type' => ['required', new Enum(DoctorType::class)],
            'license' => [
                'nullable',
                'required_if:type,' . DoctorType::Doctor->value,
            ],
            'university' => [
                'nullable',
                'required_if:type,' . DoctorType::Doctor->value,
            ],
        ];
    }

    /**
    * Store the doctor in the DB.
    */
    public function store()
    {
        $this->validate();

        $user = $this->createUser([
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone
        ]);

        Doctor::create([
            'user_id' => $user->id,
            'specialty_id' => $this->specialty,
            'type' => $this->type,
            'business_name' => $this->business_name,
            'license' => $this->license ?? '',
            'contact_phone' => $this->contact_phone,
            'university' => $this->university ?? '',
            'address' => $this->address,
            'maps_url' => $this->maps_url,
            'discount' => $this->discount,
            'commission' => $this->commission,
        ]);
    }

    /**
     * Create the doctor's user.
     *
     * @param  array<string, string>  $input
     */
    public function createUser(array $input): User
    {
        $user = User::create([
            'name' => $input['name'],
            'profile' => 'Doctor',
            'email' => Str::lower($input['email']),
            'contact_email' => Str::lower($input['email']),
            'phone' => $input['phone'],
            // for now, the phone number will be the user's password
            'password' => Hash::make($input['phone']),
        ]);

        $defaultPermissionIds = DB::table('permissions')
            ->whereIn('id', [26, 27])
            ->pluck('id');

        if ($defaultPermissionIds->isNotEmpty()) {
            DB::table('permission_user')->insert(
                $defaultPermissionIds->map(fn ($permissionId) => [
                    'permission_id' => $permissionId,
                    'user_id' => $user->id,
                ])->all()
            );
        }
        
        return $user;
    }

    /**
    * Sets the doctor to edit.
    */
    public function set(Doctor $doctor)
    {
        $this->type = $doctor->type instanceof DoctorType ? $doctor->type->value : $doctor->type;
        $this->name = $doctor->user->name;
        $this->business_name = $doctor->business_name;
        $this->email = $doctor->user->contact_email ?? $doctor->user->email;
        $this->phone = $doctor->user->phone;
        $this->specialty = (string) $doctor->specialty_id;
        $this->license = $doctor->license;
        $this->contact_phone = $doctor->contact_phone;
        $this->university = $doctor->university;
        $this->address = $doctor->address;
        $this->maps_url = $doctor->maps_url;
        $this->discount = $doctor->discount;
        $this->commission = $doctor->commission;
    }

    /**
    * Updates the doctor in the DB.
    */
    public function update($doctorId)
    {
        $doctor = Doctor::findOrFail($doctorId);
        $newType = DoctorType::tryFrom((string) $this->type);

        if (! $newType) {
            throw ValidationException::withMessages([
                'form.type' => 'Seleccione un tipo de proveedor válido.',
            ]);
        }

        if ($doctor->type->allowedServiceCategory() !== $newType->allowedServiceCategory()
            && $doctor->doctorServices()->exists()) {
            throw ValidationException::withMessages([
                'form.type' => 'No se puede cambiar el tipo de proveedor mientras tenga servicios asignados de otra clasificación.',
            ]);
        }

        $user = User::findOrFail($doctor->user_id);

        $user->update([
            'name' => $this->name,
        ]);

        $doctor->update([
            'type' => $newType->value,
            'business_name' => $this->business_name,
            'specialty_id' => $this->specialty,
            'license' => $this->license ?? '',
            'contact_phone' => $this->contact_phone,
            'university' => $this->university ?? '',
            'address' => $this->address,
            'maps_url' => $this->maps_url,
            'discount' => $this->discount,
            'commission' => $this->commission,
        ]);
    }
}

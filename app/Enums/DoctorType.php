<?php

namespace App\Enums;

enum DoctorType: string
{
    case Doctor = 'Doctor';
    case Provider = 'Provider';
    case Pet = 'Pet';

    public function label(): string
    {
        return __('enums.doctor_type.' . $this->value);
    }

    public function isProviderLike(): bool
    {
        return in_array($this, [self::Provider, self::Pet], true);
    }

    public function allowedServiceCategory(): ServiceCategory
    {
        return $this === self::Pet
            ? ServiceCategory::Pet
            : ServiceCategory::Standard;
    }
}

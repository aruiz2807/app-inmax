<?php

namespace App\Enums;

enum PlanType: string
{
    case Individual = 'Individual';
    case Group = 'Group';
    case Pet = 'Pet';

    public function label(): string
    {
        return __('enums.plan_type.' . $this->value);
    }

    public function allowedServiceCategory(): ServiceCategory
    {
        return $this === self::Pet
            ? ServiceCategory::Pet
            : ServiceCategory::Standard;
    }
}

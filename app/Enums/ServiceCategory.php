<?php

namespace App\Enums;

enum ServiceCategory: string
{
    case Standard = 'Standard';
    case Pet = 'Pet';

    public function label(): string
    {
        return __('enums.service_category.' . $this->value);
    }
}

<?php

namespace App\Models;

use App\Enums\PlanType;
use App\Enums\ServiceCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property numeric $price
 * @property string $type
 * @property string $status
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\PlanBenefit> $benefits
 * @property-read int|null $benefits_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan wherePrice($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class Plan extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'price',
        'type',
    ];

    /**
     * Each plan may have one or many plan benefits.
     */
    public function benefits(): HasMany
    {
        return $this->hasMany(PlanBenefit::class);
    }

    /**
     * Each plan may have one or many plan coverages.
     */
    public function coverage(): HasMany
    {
        return $this->hasMany(PlanCoverage::class);
    }

    /**
     * Policies subscribed to this plan.
     */
    public function policies(): HasMany
    {
        return $this->hasMany(Policy::class);
    }

    public function allowedServiceCategory(): ServiceCategory
    {
        return (PlanType::tryFrom((string) $this->type) ?? PlanType::Individual)->allowedServiceCategory();
    }
}

<?php

namespace App\Models\Concerns;

use App\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope('company', function (Builder $builder) {
            $company = app()->bound('currentCompany') ? app('currentCompany') : null;

            if ($company instanceof Company) {
                $builder->where($builder->getModel()->getTable() . '.company_id', $company->id);
            }
        });

        static::creating(function (Model $model) {
            if (! $model->getAttribute('company_id') && app()->bound('currentCompany')) {
                $company = app('currentCompany');
                if ($company instanceof Company) {
                    $model->setAttribute('company_id', $company->id);
                }
            }
        });
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function scopeWithoutCompanyScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope('company');
    }
}

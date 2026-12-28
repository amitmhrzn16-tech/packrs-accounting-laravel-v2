<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'name', 'type', 'parent_id'];

    /** The income category for service charges, by name in any case, made when it is missing. */
    public static function deliveryCharges(string $companyId): self
    {
        return self::named($companyId, 'Delivery charges', 'income');
    }

    /** The category of this name in any case, made when it is missing. */
    public static function named(string $companyId, string $name, string $type): self
    {
        return self::where('company_id', $companyId)->where('type', $type)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first()
            ?? self::create(['company_id' => $companyId, 'name' => $name, 'type' => $type]);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function parent()
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }
}

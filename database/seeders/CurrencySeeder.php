<?php

namespace Database\Seeders;

use App\Models\Currency;
use Illuminate\Database\Seeder;

class CurrencySeeder extends Seeder
{
    public function run(): void
    {
        $currencies = [
            ['code' => 'NPR', 'name' => 'Nepalese Rupee', 'symbol' => 'रू', 'decimals' => 2],
            ['code' => 'USD', 'name' => 'US Dollar',      'symbol' => '$',  'decimals' => 2],
            ['code' => 'INR', 'name' => 'Indian Rupee',   'symbol' => '₹',  'decimals' => 2],
            ['code' => 'EUR', 'name' => 'Euro',           'symbol' => '€',  'decimals' => 2],
            ['code' => 'GBP', 'name' => 'Pound Sterling', 'symbol' => '£',  'decimals' => 2],
            ['code' => 'CNY', 'name' => 'Chinese Yuan',   'symbol' => '¥',  'decimals' => 2],
            ['code' => 'AUD', 'name' => 'Australian Dollar', 'symbol' => 'A$', 'decimals' => 2],
            ['code' => 'CAD', 'name' => 'Canadian Dollar', 'symbol' => 'C$', 'decimals' => 2],
            ['code' => 'JPY', 'name' => 'Japanese Yen',   'symbol' => '¥',  'decimals' => 0],
            ['code' => 'AED', 'name' => 'UAE Dirham',     'symbol' => 'د.إ','decimals' => 2],
            ['code' => 'SGD', 'name' => 'Singapore Dollar','symbol' => 'S$', 'decimals' => 2],
        ];

        foreach ($currencies as $c) {
            Currency::updateOrCreate(['code' => $c['code']], $c + ['is_active' => true]);
        }
    }
}

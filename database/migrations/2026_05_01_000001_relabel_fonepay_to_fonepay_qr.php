<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::table('payment_methods')
            ->where('key', 'fonepay')
            ->where('label', 'Fonepay')
            ->update(['label' => 'Fonepay QR']);
    }

    public function down(): void
    {
        DB::table('payment_methods')
            ->where('key', 'fonepay')
            ->where('label', 'Fonepay QR')
            ->update(['label' => 'Fonepay']);
    }
};

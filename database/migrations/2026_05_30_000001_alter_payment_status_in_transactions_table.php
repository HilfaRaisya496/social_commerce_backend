<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        try {
            Schema::table('transactions', function (Blueprint $table) {
                $table->string('payment_status', 50)->default('pending')->change();
            });
        } catch (\Exception $e) {
            // Fallback ke raw query jika driver database membutuhkan doctrine/dbal atau terjadi kendala
            DB::statement("ALTER TABLE transactions MODIFY COLUMN payment_status VARCHAR(50) NOT NULL DEFAULT 'pending'");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};

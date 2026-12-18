<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('technical_programs', function (Blueprint $table): void {
            $table->text('professional_profile')->nullable();
            $table->text('professional_practice')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('technical_programs', function (Blueprint $table): void {
            $table->dropColumn(['professional_profile', 'professional_practice']);
        });
    }
};

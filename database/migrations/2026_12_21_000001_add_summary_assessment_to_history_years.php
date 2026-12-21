<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_academic_history_years', function (Blueprint $table): void {
            $table->json('summary_assessment')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('student_academic_history_years', function (Blueprint $table): void {
            $table->dropColumn('summary_assessment');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_year_approval_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('academic_year_id')->constrained()->restrictOnDelete();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('path');
            $table->char('sha256', 64);
            $table->timestamps();
            $table->unique(['academic_year_id', 'sha256'], 'academic_year_approval_documents_digest_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academic_year_approval_documents');
    }
};

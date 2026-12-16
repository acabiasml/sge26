<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_archive_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->foreignId('person_id')->nullable()->constrained('people')->restrictOnDelete();
            $table->foreignId('academic_year_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('school_class_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('academic_course_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('curriculum_component_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('category', 40);
            $table->string('title');
            $table->date('document_date');
            $table->unsignedSmallInteger('reference_year');
            $table->string('review_status', 20)->default('pending');
            $table->string('retention_reference')->nullable();
            $table->date('retention_review_on')->nullable();
            $table->boolean('permanent')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
            $table->index(['school_id', 'category', 'reference_year'], 'school_archive_doc_category_index');
            $table->index(['school_id', 'retention_review_on'], 'school_archive_doc_retention_index');
        });

        Schema::create('school_archive_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('document_id')->constrained('school_archive_documents')->restrictOnDelete();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('number');
            $table->string('original_name');
            $table->string('path');
            $table->char('sha256', 64);
            $table->unsignedBigInteger('bytes');
            $table->timestamp('created_at');
            $table->unique(['document_id', 'number']);
        });

        Schema::create('school_archive_checklist_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->foreignId('person_id')->constrained('people')->restrictOnDelete();
            $table->string('category', 40);
            $table->unsignedSmallInteger('reference_year')->default(0);
            $table->string('status', 20);
            $table->string('reference', 500)->nullable();
            $table->timestamps();
            $table->unique(['school_id', 'person_id', 'category', 'reference_year'], 'school_archive_checklist_identity');
        });

        Schema::create('school_archive_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->foreignId('document_id')->nullable()->constrained('school_archive_documents')->restrictOnDelete();
            $table->foreignId('person_id')->nullable()->constrained('people')->restrictOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 24);
            $table->boolean('restricted')->default(false);
            $table->json('details')->nullable();
            $table->timestamp('created_at');
            $table->index(['school_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_archive_events');
        Schema::dropIfExists('school_archive_checklist_items');
        Schema::dropIfExists('school_archive_versions');
        Schema::dropIfExists('school_archive_documents');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('message_id')->constrained('support_messages')->cascadeOnDelete();
            $table->string('path')->unique();
            $table->string('name');
            $table->string('mime_type', 120);
            $table->unsignedInteger('bytes');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_attachments');
    }
};

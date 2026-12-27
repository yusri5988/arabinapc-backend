<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drive_sync_files', function (Blueprint $table) {
            $table->id();
            $table->string('path')->unique();
            $table->boolean('pending')->default(true)->index();
            $table->unsignedBigInteger('revision')->default(0);
            $table->string('signature')->nullable();
            $table->timestamp('verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drive_sync_files');
    }
};

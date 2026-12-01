<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_storage_files', function (Blueprint $table): void {
            $table->id();
            $table->string('disk', 32);
            $table->string('path', 512);
            // Measured by the server when the file is written. Never taken from client input.
            $table->unsignedBigInteger('size_bytes')->default(0);
            // One of App\Support\Storage\StorageSource values.
            $table->string('source', 32);
            // The model that owns the file. Null while an upload is not linked yet.
            $table->nullableMorphs('subject');
            $table->string('original_name', 255)->nullable();
            $table->string('mime', 120)->nullable();
            // Users live on the central connection, so this cannot be a foreign key.
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();

            $table->unique(['disk', 'path']);
            $table->index('source');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_storage_files');
    }
};

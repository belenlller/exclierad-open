<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('interpretations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // Radiologist
            $table->mediumText('text')->nullable();
            $table->boolean('is_current')->nullable()->default(true); // Nullable for MariaDB unique constraint bypass on null values
            $table->integer('version')->default(1);
            $table->integer('status')->default(9); // 9 = En revisión, 11 = Aprobado
            $table->dateTime('approved_at')->nullable();
            $table->timestamps();

            // Unique index to enforce single current interpretation per study and study type.
            // MariaDB allows multiple NULL values for 'is_current', meaning history works, but only one active (1).
            $table->unique(['study_id', 'study_type_id', 'is_current']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('interpretations');
    }
};

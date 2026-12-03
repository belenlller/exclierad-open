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
        Schema::create('study_study_type', function (Blueprint $table) {
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
            
            $table->primary(['study_id', 'study_type_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('study_study_type');
    }
};

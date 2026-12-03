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
        Schema::create('patients', function (Blueprint $table) {
            $table->id();
            $table->string('first_name');
            $table->string('paternal_last_name');
            $table->string('maternal_last_name')->nullable();
            $table->string('gender')->default('Otro');
            $table->date('birth_date');
            $table->string('state')->default('CHIHUAHUA');
            $table->string('municipality');
            $table->string('address')->nullable();
            $table->string('phone_primary');
            $table->string('phone_secondary')->nullable();
            $table->string('occupation')->nullable();
            $table->string('civil_status')->nullable();
            $table->string('email')->nullable();
            $table->string('referred_by')->nullable();
            $table->json('medical_history')->nullable(); // Antecedentes clínicos
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('patients');
    }
};

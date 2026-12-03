<?php

use Database\Seeders\AiModelsSeeder;
use Database\Seeders\AiRechargePackagesSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Migración de DATOS: siembra el catálogo de modelos de IA (con tarifas) y los paquetes de recarga.
 * Va como migración (no como seeder) para que llegue a producción con `migrate --force`, ya que en
 * prod NO se corre DatabaseSeeder (metería datos demo). Reusa los seeders (idempotentes).
 */
return new class extends Migration
{
    public function up(): void
    {
        (new AiModelsSeeder())->run();
        (new AiRechargePackagesSeeder())->run();
    }

    public function down(): void
    {
        // Catálogo de referencia; no se revierte para no romper bitácora/recargas que lo referencian.
    }
};

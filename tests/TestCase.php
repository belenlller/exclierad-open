<?php

namespace Tests;

use App\Models\Setting;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Setting memoiza la tabla en un estático: sin esto, una bandera encendida en una prueba
        // (clinic_live, flags de módulos) se filtraría a la siguiente aunque la BD se revierta.
        Setting::flushCache();
    }
}

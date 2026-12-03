<?php

/*
|--------------------------------------------------------------------------
| Ejemplo FICTICIO de `sedes-iniciales.php` (paquete de marca)
|--------------------------------------------------------------------------
|
| El archivo real de cada instancia vive en su paquete de marca, fuera del repo
| (BRAND_PACKAGE_DIR/sedes-iniciales.php). Lo aplica `php artisan rad:sedes-iniciales` (todo o nada,
| idempotente). Son datos de operación, sin datos de pacientes:
|  - códigos de sede que el RIS pone en el AccessionNumber;
|  - identidad de los equipos (modalidad, fabricante, modelo, estación y serie) para el ligado PACS;
|  - ficha de las sedes que el archivo pide crear.
| Los datos sanitarios de cada sede NO van aquí: se capturan en Catálogos → Unidades.
|
| `matriz` es la unidad principal (la que crea la instalación). Las demás claves son
| sedes: `find` las busca por clave o nombre, `create` las crea si no existen y `label` es su nombre corto
| en los mensajes. `modality` es el código de modalidad de la app (RM, TC, US, RX, MG…). Un equipo se
| identifica por (unidad, estación, modelo). Todo lo de este ejemplo es inventado.
|
*/

return [

    'matriz' => [
        'branch' => [
            'pacs_codes' => 'DMO',
        ],
        'equipment' => [
            ['name' => 'RM Demo 1.5T', 'code' => 'RM-1', 'modality' => 'RM', 'manufacturer' => 'Fabricante Demo',
                'model' => 'Resonador D15', 'station_name' => 'DEMO-RM-01', 'serial_number' => '1001', 'ae_title' => 'DEMO_MR', 'active' => true],
            ['name' => 'TC Demo 64', 'code' => 'TC-1', 'modality' => 'TC', 'manufacturer' => 'Fabricante Demo',
                'model' => 'Tomógrafo D64', 'station_name' => 'DEMO-CT-01', 'serial_number' => '2001', 'active' => true],
            // TC anterior: se da de alta INACTIVA para identificar su archivo.
            ['name' => 'TC Demo 16 (anterior)', 'code' => 'TC-ANT', 'modality' => 'TC', 'manufacturer' => 'Fabricante Demo',
                'model' => 'Tomógrafo D16', 'station_name' => 'DEMO-CT-00', 'serial_number' => '2000', 'active' => false],
            ['name' => 'US Demo A', 'code' => 'US-1', 'modality' => 'US', 'manufacturer' => 'Fabricante Demo',
                'model' => 'Ecógrafo DA', 'station_name' => 'DEMO-US-01', 'serial_number' => null, 'active' => true],
            ['name' => 'US Demo B', 'code' => 'US-2', 'modality' => 'US', 'manufacturer' => 'Fabricante Demo',
                'model' => 'Ecógrafo DA', 'station_name' => 'DEMO-US-02', 'serial_number' => null, 'active' => true],
            ['name' => 'RX Demo digital', 'code' => 'RX-1', 'modality' => 'RX', 'manufacturer' => 'Fabricante Demo',
                'model' => 'Radiógrafo DR', 'station_name' => 'DEMO-DR-01', 'serial_number' => '3001', 'active' => true],
            ['name' => 'Panorámica Demo', 'code' => 'PX-1', 'modality' => 'RX', 'manufacturer' => 'Fabricante Demo',
                'model' => 'Panorámico DP', 'station_name' => 'DEMO-PX-01', 'serial_number' => '4001', 'active' => true],
            ['name' => 'MG Demo', 'code' => 'MG-1', 'modality' => 'MG', 'manufacturer' => 'Fabricante Demo',
                'model' => 'Mastógrafo DM', 'station_name' => 'DEMO-MG-01', 'serial_number' => '5001', 'active' => true],
        ],
    ],

    // Sede que se crea si no existe: agenda, lista de trabajo, interpretación y portal; sin caja.
    'norte' => [
        'label' => 'Norte',
        'create' => true,
        'find' => ['code' => 'NTE', 'name' => 'Sucursal Norte'],
        'branch' => [
            'code' => 'NTE',
            'name' => 'Sucursal Norte',
            'short_name' => 'Norte',
            'address' => 'Av. Ficticia 100, Col. Demostración, Chihuahua, Chih.',
            'phone' => '(614) 000 00 00',
            'logo_path' => 'brands/demo/norte/logo.png',
            'modules' => ['agenda', 'worklist', 'interpretacion', 'portal'],
            'pacs_codes' => 'DNT',
            'active' => true,
            'sort_order' => 20,
        ],
        'equipment' => [
            ['name' => 'RM Demo Norte 1.5T', 'code' => 'RM-NTE', 'modality' => 'RM', 'manufacturer' => 'Fabricante Demo',
                'model' => 'Resonador N15', 'station_name' => 'DEMO-RM-NTE', 'serial_number' => '9001', 'ae_title' => 'NORTEMRI', 'active' => true],
        ],
    ],

    // Sede histórica: ya existe en la base (el archivo no la crea). Inactiva para operar; se consultan
    // sus estudios e interpretaciones aprobadas. Sin portal.
    'historica' => [
        'label' => 'Sede histórica',
        'create' => false,
        'find' => ['code' => 'HIS', 'name' => 'Sede histórica'],
        'branch' => [
            'code' => 'HIS',
            'active' => false,
            'modules' => ['interpretacion'],
            'pacs_codes' => 'DHS',
            'sort_order' => 90,
        ],
        'equipment' => [
            ['name' => 'TC Demo histórica', 'code' => 'TC-HIS', 'modality' => 'TC', 'manufacturer' => 'Fabricante Demo',
                'model' => 'Tomógrafo H64', 'station_name' => 'DEMO-CT-HIS', 'serial_number' => null, 'active' => false],
        ],
    ],

];

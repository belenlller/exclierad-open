<?php

/*
|--------------------------------------------------------------------------
| Terminología por instancia
|--------------------------------------------------------------------------
|
| El código está escrito con el vocabulario de un centro de imagen (radiología): ese es el texto
| por omisión y NO vive aquí. Un perfil solo sustituye los textos que cambian en otro tipo de
| centro, por clave (App\Support\Terms). Sin perfil, todo queda exactamente igual.
|
| TERMINOLOGIA vacío = se deduce del módulo de la instancia: con FEATURE_HEMODIALISIS encendida,
| «hemodialisis»; si no, «radiologia» (sin cambios). Se puede forzar con TERMINOLOGIA=radiologia.
|
*/

return [

    'perfil' => env('TERMINOLOGIA', ''),

    'perfiles' => [

        'radiologia' => [],

        'hemodialisis' => [
            'textos' => [
                // Login (panel de marca).
                'auth.titular' => 'La plataforma clínica para tu unidad de hemodiálisis.',
                'auth.descripcion' => 'Agenda por turnos y puestos, recepción, cobro, nota de sesión y expediente: en un solo lugar, rápido y ordenado.',
                'auth.punto_2' => 'Turnos, puestos y esquemas de sesiones',
                'auth.punto_3' => 'Nota de sesión con firma de enfermería y médico',

                // Lista de trabajo.
                'worklist.estudios_hoy' => 'Sesiones hoy',
                'worklist.para_entrega' => 'Nota cerrada',
                'worklist.doctor_envia' => 'Médico que refiere',
                'worklist.tecnico' => 'Enfermería',
                'worklist.medico_interpreta' => 'Médico de la sesión',
                'worklist.estudios_a_realizar' => 'Servicios (sesión, medicamentos, traslado)',
                'worklist.buscar_estudios' => 'Escriba para buscar servicios…',
                'worklist.guardar_llegada' => 'Guardar · paciente en la unidad',
                'worklist.titulo_lista' => 'Sesiones en lista de trabajo',
                'worklist.nuevo_registro' => 'Nueva sesión',
                'worklist.seleccionado' => 'Sesión seleccionada',
                'worklist.fecha' => 'Fecha de la sesión',
                'worklist.esta_en' => 'está en la unidad',
                'worklist.el_estudio' => 'la sesión',
                'worklist.pendientes' => 'Sesiones pendientes',
                'worklist.pos_titulo' => 'Punto de venta: cobro de sesiones',
                'worklist.col_estudio' => 'Servicio',
                'worklist.hon_tecnico' => 'Hon. enfermería',
                // Avisos, mensajes y textos sueltos de la Lista de trabajo (BM-18).
                'worklist.estudio' => 'Sesión',
                'worklist.el_estudio_inicio' => 'La sesión',
                'worklist.registrado_cobrado' => 'registrada o cobrada',
                'worklist.doctor_envia_min' => 'médico que refiere',
                'worklist.asignables' => 'la enfermería y el médico de la sesión',
                'worklist.asignables_srv' => 'la enfermería y el médico de la sesión asignados',
                'worklist.guardado_ok' => 'Sesión guardada correctamente.',
                'worklist.actualizado_ok' => 'Sesión actualizada correctamente.',
                'worklist.guardar_error' => 'No se pudo guardar la sesión. Inténtalo de nuevo.',
                'worklist.registro_ok' => 'Sesión registrada correctamente.',
                'worklist.registro_error' => 'No se pudo registrar la sesión. Inténtalo de nuevo.',
                'worklist.registrado_ok' => 'Sesión y paciente registrados exitosamente.',
                'worklist.registrar_nuevo' => 'Registrar nueva sesión',
                'worklist.registrar_desc' => 'Alta de paciente y orden de servicios',
                'worklist.sin_registros' => 'No se encontraron sesiones registradas para los filtros seleccionados.',
                'worklist.sin_pagos' => 'No existen pagos vinculados a esta sesión en base de datos.',
                'worklist.sin_caja' => 'La unidad de esta sesión no tiene caja',
                'worklist.pos_desc' => 'Cobro POS de la sesión',

                // Corte de caja y su hoja.
                'corte.sin_pendientes' => 'Sin sesiones pendientes de pago.',
                'corte.col_estudio' => 'Servicio',
                'corte.sus_estudios' => 'sus sesiones',

                // Expediente.
                'expediente.tab_adjuntos' => 'Laboratorio y gabinete',
                'expediente.tab_estudios' => 'Servicios',

                // Catálogo de servicios.
                'catalogo.col_servicio' => 'Servicio',
                'catalogo.col_modalidad' => 'Área',
                'catalogo.col_interpretable' => 'Lleva nota médica',

                // Roles (tarjeta de usuario, listas de usuarios).
                'rol.3' => 'Médico',
                'rol.5' => 'Enfermería',

                // Pacientes.
                'patients.col_estudios' => 'Sesiones',
                'patients.historial' => 'Historial de sesiones',
                'patients.n_estudios' => 'sesiones',

                // Estados del estudio (la sesión): en hemodiálisis «aprobado» es la nota cerrada.
                'estado.3' => 'Nota por entregar',
                'estado.4' => 'Nota entregada',
                'estado.9' => 'Nota en revisión',
                'estado.10' => 'Nota revisada',
                'estado.11' => 'Nota cerrada',

                // Tablero de inicio.
                'widget.estudios_hoy.label' => 'Sesiones hoy',
                'widget.estudios_hoy.desc' => 'Registradas en la fecha actual',
                'widget.citas_hoy.desc' => 'Sesiones agendadas para hoy',
                'widget.cancelados_periodo.label' => 'Sesiones canceladas',
                'widget.estudios_recientes.label' => 'Sesiones recientes',
                'widget.estudios_recientes.desc' => 'Últimas sesiones registradas',
                'widget.estudios_dia.label' => 'Sesiones por día',
                'widget.recaudacion_unidad.label' => 'Recaudación y sesiones por unidad',
                'widget.mis_asignados.label' => 'Mis sesiones asignadas',
                'widget.mis_asignados.desc' => 'Donde soy el médico o la enfermería asignada',
                'widget.mis_asignados.link' => '/hemodialisis',

                // Configuración › Módulos del sistema.
                'sistema.dicom_no_aplica' => 'Desactivado · no aplica en hemodiálisis',

                // Reportes (pantalla y CSV).
                'reportes.directivo_desc' => 'Sesiones y cobro por convenio',
                'reportes.productividad_desc' => 'Sesiones por enfermería y médico',
                'reportes.por_tipo' => 'Sesiones por servicio',
                'reportes.col_tipo' => 'Servicio',
                'reportes.col_estudios' => 'Sesiones',
                'reportes.sin_estudios' => 'Sin sesiones en el periodo',
                'reportes.prod_tecnico' => 'Productividad por enfermería',
                'reportes.col_tecnico' => 'Enfermería',
                'reportes.col_atendidos' => 'Sesiones atendidas',
                'reportes.sin_tecnicos' => 'Sin sesiones asignadas a enfermería',
                'reportes.prod_radiologo' => 'Productividad por médico',
                'reportes.col_radiologo' => 'Médico',
                'reportes.sin_radiologos' => 'Sin sesiones asignadas a médicos',
            ],

            // Reportes de radiología que no aplican: demanda por modalidad y KPIs del Hospital Escuela.
            'reportes_ocultos' => ['modalidad', 'residentes'],

            // Widgets de interpretación, entrega de resultados y docencia: no existen en hemodiálisis.
            'widgets_ocultos' => [
                'pendientes_interpretar', 'interpretados_hoy', 'en_revision', 'para_entrega', 'retrasos',
                'lista_pendientes_interpretar', 'lista_para_entrega', 'productividad_radiologo',
                'demanda_modalidad', 'residentes_activos', 'practicas_por_calificar',
            ],

            // Notas del expediente que no se ofrecen al crear: quirúrgicas y de biopsia.
            'notas_ocultas' => ['pre_operatoria', 'post_operatoria', 'procedimiento_biopsia'],

            // Módulos de radiología que no existen en una unidad de hemodiálisis (menú y rutas `view:`).
            // «Procedimientos» (menu.interpretaciones) y sus pestañas abren el editor de interpretación
            // radiológica: la nota de la sesión vive en Hemodiálisis (BX). Sus rutas responden 404 (middleware radiologia).
            'vistas_ocultas' => ['menu.docencia', 'menu.dicom', 'menu.pacs', 'menu.marketing', 'menu.creditos',
                'menu.interpretaciones', 'proc.interpretacion', 'proc.residente', 'proc.imagenes', 'proc.materiales',
                'proc.solicitud', 'proc.anestesia', 'proc.checklist', 'proc.consentimientos', 'proc.notasqx',
                'proc.enfermeria', 'proc.ingreso', 'proc.preoperatoria', 'proc.evoluciones', 'proc.kardex', 'proc.recetas',
                // Ilustración para paciente (mastografía): es de radiología.
                'proc.ilustracion'],
        ],

    ],

];

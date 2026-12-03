<?php

/*
|--------------------------------------------------------------------------
| Marca (fuente única)
|--------------------------------------------------------------------------
|
| Todo texto, color o logotipo de marca que aparece en pantallas, impresos y correos
| sale de aquí (vía el helper `brand()` / App\Support\Brand). Cada clave se puede
| sobrescribir por instalación con una variable BRAND_* del .env, para montar demos
| con la imagen de cada centro de imagen sin tocar código.
|
| Una variable vacía toma el valor por defecto, salvo BRAND_VENDOR: vacío oculta al
| proveedor. Estos valores por defecto son el ÚNICO lugar del código con el nombre del
| producto o del proveedor (lo vigilan las pruebas de marca).
|
| Nombre del centro: si existe el ajuste `company_name` (Configuración > Empresa), ese
| manda; si no, `clinic_name`.
|
*/

return [

    // Producto (software). Vacío no se permite: sin nombre de producto no hay título.
    'product' => env('BRAND_PRODUCT') ?: 'ExclieRAD',

    // Lema. Vacío = "RIS-PACS de <vendor>" (con el proveedor por defecto: "RIS-PACS de Exclie"),
    // o solo "RIS-PACS" si no hay proveedor.
    'tagline' => env('BRAND_TAGLINE', ''),

    // Proveedor del software. Vacío oculta cualquier "de <proveedor>" / "Con tecnología de".
    'vendor' => env('BRAND_VENDOR', 'Exclie'),

    // Centro de imagen (clínica ficticia del demo por defecto).
    'clinic_name' => env('BRAND_CLINIC_NAME') ?: 'Centro de Imagen Demostración',
    'clinic_short' => env('BRAND_CLINIC_SHORT') ?: 'Centro Demo',

    // Dominio de las cuentas de demostración (se ve en Usuarios y perfiles). Cada demo de
    // prospecto pone el suyo (p. ej. "centro-norte.demo"); ver DemoAccess::email().
    'demo_email_domain' => env('DEMO_EMAIL_DOMAIN') ?: 'exclierad.test',

    // Carpeta del PAQUETE DE MARCA de la instancia, fuera del repo (datos propios del centro que no son
    // variables BRAND_*: sedes-iniciales.php, aviso de privacidad, membretes). Vacío = sin paquete.
    'package_dir' => env('BRAND_PACKAGE_DIR', ''),

    // Imágenes: rutas relativas a public/ (p. ej. "brands/clinica-x/logo.png").
    //  - logo_path: logotipo para FONDO CLARO (PDF de interpretación, recibo, portales). Puede ser
    //    SVG: dompdf lo dibuja como vector (nítido al imprimir).
    //  - logo_dark_path: logotipo para FONDO OSCURO (barra lateral, panel del login). Si falta,
    //    se usa logo_path.
    //  - logo_email_path: el logotipo en PNG para los correos, porque Gmail y Outlook no muestran
    //    SVG. Si falta, se usa logo_path.
    //  - Sin ningún logotipo: logotipo tipográfico (ícono + nombre), sin imagen.
    'logo_path' => env('BRAND_LOGO', env('BRAND_LOGO_PATH', '')),
    'logo_dark_path' => env('BRAND_LOGO_DARK', env('BRAND_LOGO_DARK_PATH', '')),
    'logo_email_path' => env('BRAND_LOGO_EMAIL', ''),
    // Marca compacta (cuadrada) para la barra lateral colapsada, donde el logotipo completo no se
    // lee. Vacío = el logotipo completo, reducido.
    'logo_mark_path' => env('BRAND_LOGO_MARK', ''),
    // Favicon. Vacío = favicon tipográfico (inicial del producto sobre el color primario).
    'favicon_path' => env('BRAND_FAVICON', env('BRAND_FAVICON_PATH', '')),
    // /favicon.ico (navegadores viejos, marcadores, lectores de RSS piden esa ruta fija). Vacío = el
    // favicon.ico junto a BRAND_FAVICON (brands/<empresa>/favicon.ico) si existe; si no, 404 (nunca vacío).
    'favicon_ico_path' => env('BRAND_FAVICON_ICO', ''),

    // Panel de bienvenida del login (lado oscuro): título, párrafo y viñetas separadas por «|».
    // Vacíos = el texto del giro de la instancia (App\Support\Brand::LOGIN_TEXTS): imagen, o
    // hemodiálisis si FEATURE_HEMODIALISIS está encendida (instancia de hemodiálisis, hallazgo M-2 del beta).
    'login_headline' => env('BRAND_LOGIN_HEADLINE', ''),
    'login_intro' => env('BRAND_LOGIN_INTRO', ''),
    'login_features' => env('BRAND_LOGIN_FEATURES', ''),

    // Colores en hex (#rrggbb). Se validan; un valor inválido cae al respaldo (teal-600 / slate-900).
    'color_primary' => env('BRAND_COLOR_PRIMARY') ?: '#0d9488',
    'color_nav' => env('BRAND_COLOR_NAV') ?: '#0f172a',
    // Acento opcional (variable CSS --accent-brand). Vacío = el primario.
    'color_accent' => env('BRAND_COLOR_ACCENT', ''),

    // Leyenda al pie de impresos clínicos (PDF de interpretación, notas, consentimientos). Cada instalación
    // escribe la suya en BRAND_LEGAL_FOOTER; el valor por omisión no afirma cumplimiento de ninguna norma.
    'legal_footer' => env('BRAND_LEGAL_FOOTER') ?: 'Documento clínico generado electrónicamente.',

    // RFC de la razón social (legal_name, abajo) para los impresos de caja (nota de venta, hoja del
    // corte) mientras no haya un emisor activo en Facturapi; con emisor, manda el suyo. Vacío = no se imprime.
    'tax_id' => env('BRAND_TAX_ID', ''),

    // Contacto del centro (impresos y portal). Vacíos = no se imprimen.
    'contact_phone' => env('BRAND_CONTACT_PHONE', ''),
    'contact_email' => env('BRAND_CONTACT_EMAIL', ''),
    'address' => env('BRAND_ADDRESS', ''),

    // Membrete de los impresos clínicos (PDF de interpretación). Vacíos = no se imprimen.
    // Razón social bajo el nombre comercial, horario de atención y sitio web.
    'legal_name' => env('BRAND_LEGAL_NAME', ''),
    'schedule' => env('BRAND_SCHEDULE', ''),
    'website' => env('BRAND_WEBSITE', ''),
    // Lugar de expedición: «<lugar>, a 23 de octubre de 2026». Vacío = solo la fecha.
    'document_place' => env('BRAND_DOCUMENT_PLACE', ''),
    // COFEPRIS, al pie de cada hoja: licencia sanitaria y responsable sanitario con sus cédulas.
    'sanitary_license' => env('BRAND_LICENCIA_SANITARIA', ''),
    'sanitary_responsible' => env('BRAND_RESPONSABLE_SANITARIO', ''),
    // Especialidad del responsable sanitario (p. ej. la de la unidad), junto a su nombre. Vacía = no se imprime.
    'sanitary_responsible_specialty' => env('BRAND_RESPONSABLE_SANITARIO_ESPECIALIDAD', ''),
    'sanitary_responsible_license' => env('BRAND_RESPONSABLE_SANITARIO_CEDULA', ''),
    'sanitary_responsible_specialty_license' => env('BRAND_RESPONSABLE_SANITARIO_CEDULA_ESPECIALIDAD', ''),
    // Aviso de privacidad corto al pie de cada hoja, con la URL del aviso integral. Cada instalación
    // escribe el suyo en BRAND_PRIVACY_NOTICE; el valor por omisión no afirma cumplimiento de ninguna ley.
    'privacy_notice' => env('BRAND_PRIVACY_NOTICE') ?: 'Sus datos personales y de salud son confidenciales.',
    'privacy_url' => env('BRAND_PRIVACY_URL', ''),
    // Aviso simplificado (art. 16 LFPDPPP): lo enlaza el portal de pacientes. Vacío = se usa el integral.
    'privacy_short_url' => env('BRAND_PRIVACY_SHORT_URL', ''),

    // Correo de soporte del sistema (remitente de los correos).
    'support_email' => env('MAIL_FROM_ADDRESS'),

    // Datos geográficos con que se precargan los pacientes nuevos (recepción/agenda); el
    // personal los corrige al verificar datos. El municipio es obligatorio en la tabla.
    'default_state' => env('BRAND_DEFAULT_STATE') ?: 'CIUDAD DE MEXICO',
    'default_municipality' => env('BRAND_DEFAULT_MUNICIPALITY') ?: 'BENITO JUAREZ',

];

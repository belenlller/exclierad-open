<?php

/*
 * Autenticación contra un directorio LDAP o Active Directory (numerales 4 y 74 de la cédula; guía en
 * docs/LDAP.md). Apagada por omisión: cada instalación la enciende en su .env. La contraseña de la
 * cuenta de servicio vive solo en .env (LDAP_BIND_PASSWORD); nunca en el repo ni en pantalla.
 *
 * Marcadores de los filtros: {username} = lo que la persona escribió en «Usuario» (escapado según
 * RFC 4515) y {dn} = DN de la persona encontrada (también escapado).
 */
return [
    'enabled' => (bool) env('LDAP_ENABLED', false),

    'host' => env('LDAP_HOST', ''),
    // ldaps (puerto 636) o starttls (puerto 389). No hay modo sin cifrar: las contraseñas viajan en el bind.
    'encryption' => env('LDAP_ENCRYPTION', 'ldaps'),
    'port' => (int) env('LDAP_PORT', env('LDAP_ENCRYPTION', 'ldaps') === 'starttls' ? 389 : 636),
    // CA que firmó el certificado del directorio (PEM). Vacío = almacén de CAs del sistema. El
    // certificado siempre se verifica (TLS_REQCERT demand).
    'ca_cert' => env('LDAP_CA_CERT', ''),
    'timeout' => (int) env('LDAP_TIMEOUT', 5),

    'base_dn' => env('LDAP_BASE_DN', ''),
    'bind_dn' => env('LDAP_BIND_DN', ''),
    'bind_password' => env('LDAP_BIND_PASSWORD', ''),

    // Active Directory por omisión: cuenta de persona por sAMAccountName y fuera las cuentas
    // deshabilitadas (bit 2 de userAccountControl). Para OpenLDAP, ver docs/LDAP.md.
    'user_filter' => env(
        'LDAP_USER_FILTER',
        '(&(objectClass=user)(objectCategory=person)(sAMAccountName={username})(!(userAccountControl:1.2.840.113556.1.4.803:=2)))'
    ),
    'username_attribute' => env('LDAP_USERNAME_ATTRIBUTE', 'sAMAccountName'),
    'name_attribute' => env('LDAP_NAME_ATTRIBUTE', 'displayName'),
    'email_attribute' => env('LDAP_EMAIL_ATTRIBUTE', 'mail'),
    // Identificador estable de la persona en el directorio: objectGUID (AD) o entryUUID (OpenLDAP).
    'guid_attribute' => env('LDAP_GUID_ATTRIBUTE', 'objectGUID'),

    // Grupos: atributo de la persona (memberOf en AD) y, opcional, búsqueda de grupos que la contienen
    // (OpenLDAP sin overlay memberof): p. ej. (&(objectClass=groupOfNames)(member={dn})).
    'group_attribute' => env('LDAP_GROUP_ATTRIBUTE', 'memberOf'),
    'group_filter' => env('LDAP_GROUP_FILTER', ''),

    // Sincronización programada (ldap:sync) y tope de seguridad: si una corrida desactivaría más de
    // esta fracción de las cuentas del directorio, se detiene sin cambiar nada (filtro mal escrito,
    // base equivocada). Con --force se ignora.
    'sync_hourly' => (bool) env('LDAP_SYNC_HOURLY', true),
    'sync_max_disable_ratio' => (float) env('LDAP_SYNC_MAX_DISABLE_RATIO', 0.5),

    // Intentos fallidos por cuenta del directorio (sin importar la IP) dentro de la ventana, antes de dejar de
    // consultar al directorio por esa cuenta. Debe quedar por debajo del umbral de bloqueo de Active Directory del
    // hospital (suele ser 5 a 10 en 15 a 30 minutos). Revisión de seguridad 2.0, I2; docs/LDAP.md.
    'max_failed_per_account' => (int) env('LDAP_INTENTOS_POR_CUENTA', 3),
    'failed_window_minutes' => (int) env('LDAP_VENTANA_MINUTOS', 15),
];

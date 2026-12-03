<?php

namespace App\Domain\Ldap;

use RuntimeException;

/**
 * El directorio no respondió o la configuración no permite hablar con él de forma segura (sin TLS,
 * CA ilegible, cuenta de servicio rechazada). El acceso falla cerrado: nadie entra por esta vía.
 * El mensaje nunca incluye contraseñas.
 */
class DirectoryUnavailable extends RuntimeException {}

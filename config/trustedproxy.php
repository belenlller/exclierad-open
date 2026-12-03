<?php

/*
 * Proxies de confianza para las cabeceras X-Forwarded-* (middleware TrustProxies de Laravel).
 *
 * En el servidor nginx es el borde y habla con PHP-FPM por FastCGI: REMOTE_ADDR ya es la IP real del
 * cliente, y un X-Forwarded-For o X-Forwarded-Host que llegue desde internet lo escribió el propio cliente.
 * Con '*' (lo de antes) cualquiera falseaba su IP —y se saltaba el limitador del login (C-5) y la
 * bitácora— o el host de los enlaces que arma la app. Por omisión solo se confía en la misma máquina.
 * TRUSTED_PROXIES='*' solo detrás de un balanceador que reescriba esas cabeceras (p. ej. Cloud Run).
 */
return [
    'proxies' => env('TRUSTED_PROXIES', '127.0.0.1,::1'),
];

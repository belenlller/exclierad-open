<?php

use App\Http\Controllers\Colaboracion\CollabSessionController;
use App\Http\Middleware\EnsureCollabEnabled;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

/*
 * Colaboración en tiempo real sobre un estudio (cédula 55 a 59, 63, 64 y 68). docs/COLABORACION.md.
 * Apagada por omisión (COLLAB_ENABLED). Solo personal con sesión; el controlador comprueba en cada petición que
 * el usuario sea anfitrión o invitado y que siga teniendo acceso a las imágenes del estudio (CollabAccess).
 * El canal del WebSocket se autoriza en routes/channels.php. Se carga desde routes/web.php.
 */
// Cada límite lleva su propio prefijo: sin él, todos los `throttle:N,1` de la app comparten el contador del usuario
// y los cambios del visor (hasta 20 por segundo) agotarían el de los mensajes o el del modo.
// Las pantallas del RIS preguntan aquí si la colaboración está encendida: apagada responde {enabled: false} y no
// 404, para no dejar un error en la consola de cada página.
Route::middleware(['auth', 'throttle:60,1,collab-inv'])->withoutMiddleware([HandleInertiaRequests::class])
    ->get('colaboracion/invitaciones', [CollabSessionController::class, 'invitations'])->name('colaboracion.invitations');

Route::middleware(['auth', EnsureCollabEnabled::class])
    ->withoutMiddleware([HandleInertiaRequests::class])
    ->prefix('colaboracion')->name('colaboracion.')->group(function () {
        $c = CollabSessionController::class;
        Route::get('usuarios', [$c, 'users'])->middleware('throttle:30,1,collab-users')->name('users');
        Route::post('/', [$c, 'store'])->middleware('throttle:20,1,collab-new')->name('store');
        Route::get('{session}', [$c, 'show'])->whereUuid('session')->name('show');
        Route::get('{session}/entrar', [$c, 'join'])->whereUuid('session')->name('join');
        Route::post('{session}/invitar', [$c, 'inviteMore'])->whereUuid('session')->middleware('throttle:30,1,collab-invite')->name('invite');
        // Hasta 20 cambios por segundo de una estación (el visor manda a lo más 15 por visor o anotación).
        Route::post('{session}/estado', [$c, 'state'])->whereUuid('session')->middleware('throttle:1200,1,collab-state')->name('state');
        Route::post('{session}/modo', [$c, 'mode'])->whereUuid('session')->middleware('throttle:30,1,collab-mode')->name('mode');
        Route::post('{session}/mensajes', [$c, 'message'])->whereUuid('session')->middleware('throttle:60,1,collab-msg')->name('message');
        Route::post('{session}/voz', [$c, 'voice'])->whereUuid('session')->middleware('throttle:20,1,collab-voice')->name('voice');
        Route::get('{session}/voz/{message}', [$c, 'voiceFile'])->whereUuid('session')->whereNumber('message')->name('voice-file');
        Route::post('{session}/salir', [$c, 'leave'])->whereUuid('session')->name('leave');
        Route::post('{session}/terminar', [$c, 'end'])->whereUuid('session')->name('end');
    });

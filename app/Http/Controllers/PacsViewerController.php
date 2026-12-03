<?php

namespace App\Http\Controllers;

use App\Support\ImagingScope;
use App\Support\PacsViewerGrant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Validador del enlace firmado del visor (guía del gateway §2.3-2.4), servido por Laravel para que
 * funcione igual con el proxy DICOMweb de la app o detrás de un nginx con `auth_request`.
 */
class PacsViewerController extends Controller
{
    /** Marca de una X-Original-URI ilegible o con «..» (authcheck la niega). */
    private const BAD_URI = '\0uri-no-valida';

    /**
     * GET /pacs/ver?t=… — valida firma, caducidad y sesión; deja la cookie `pacs_gw` (HttpOnly,
     * SameSite=Lax, con la misma vida que el enlace) y abre el visor en ese estudio. 401 si el enlace
     * está vencido, alterado o es de otra sesión.
     */
    public function redeem(Request $request, PacsViewerGrant $grants): RedirectResponse|Response
    {
        $grant = (string) $request->query('t', '');
        $payload = $grants->verify($grant, $request->session()->getId());

        if ($payload === null) {
            return response('El enlace del visor no es válido o ya venció. Vuelve a tu resultado y pulsa «Ver imágenes».', 401);
        }
        if (! $grants->stillAuthorized($payload)) {
            return response('No autorizado para ver estas imágenes.', 403);
        }

        $cookie = new Cookie(
            PacsViewerGrant::COOKIE,
            $grant,
            $payload['exp'],
            '/',
            null,
            $request->isSecure() || app()->isProduction(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        );

        $viewer = (string) config('services.pacs.viewer_path', '/ohif/viewer');

        $uids = implode(',', PacsViewerGrant::uidsOf($payload));

        return redirect()->to($viewer.'?StudyInstanceUIDs='.rawurlencode($uids))->withCookie($cookie);
    }

    /**
     * GET /pacs/authcheck — para `auth_request` de nginx (declararla `internal` allá y pasar
     * `X-Original-URI`). 200 si la cookie es válida Y la URI pedida es de ese estudio; 403 si pide
     * otro estudio o un listado del PACS sin StudyInstanceUID; 401 sin cookie válida.
     */
    public function authcheck(Request $request, PacsViewerGrant $grants): Response
    {
        // Solo para nginx (revisión de seguridad 2.0, I8): sin el secreto compartido la ruta no existe, para que
        // no sirva de oráculo a quien la llame desde el navegador.
        $secret = (string) config('services.pacs.authcheck_secret', '');
        if ($secret === '' || ! hash_equals($secret, (string) $request->header('X-Authcheck-Secret', ''))) {
            abort(404);
        }
        if (in_array(self::BAD_URI, $this->studyUidsFrom((string) ($request->header('X-Original-URI') ?? '')), true)) {
            return response('', 403); // ilegible o con «..»: no se adivina qué pediría a Orthanc
        }
        $staff = Auth::guard('web')->user();
        // Médico referente (numerales 14 y 66): con su permiso y solo UID de estudios que él envió.
        if (\App\Support\ReferrerImaging::isReferrer($staff)) {
            $uids = $this->studyUidsFrom((string) ($request->header('X-Original-URI') ?? ''));
            $ok = \App\Support\ReferrerImaging::allows($staff) && $uids !== []
                && collect($uids)->every(fn (string $uid) => \App\Support\ReferrerImaging::allowsUid($staff, $uid));

            return response('', $ok ? 200 : 403);
        }
        if ($staff !== null) {
            return response('', $this->staffMayOpen($staff, (string) ($request->header('X-Original-URI') ?? '')) ? 200 : 403);
        }

        $payload = $grants->verify($request->cookie(PacsViewerGrant::COOKIE), $request->session()->getId());
        if ($payload === null) {
            return response('', 401);
        }
        if (! $grants->stillAuthorized($payload)) {
            return response('', 403);
        }

        $uri = (string) ($request->header('X-Original-URI') ?? '');
        $uids = $this->studyUidsFrom($uri);

        if ($uids !== [] && array_diff($uids, PacsViewerGrant::uidsOf($payload)) !== []) {
            return response('', 403);
        }
        if ($uids === [] && str_contains(parse_url($uri, PHP_URL_PATH) ?? '', 'dicom-web')) {
            return response('', 403); // QIDO sin estudio = listar el PACS
        }

        return response('', 200);
    }

    /**
     * Personal con sesión: la misma regla que el proxy DICOMweb (DicomWebController::assertPacsAccess).
     * Sin `ver-imagenes`, nada; listar el PACS, nunca; un estudio fuera de su sede, no (ImagingScope). Lo
     * que no nombra un estudio ni es DICOMweb (los archivos del visor) pasa con el permiso.
     */
    private function staffMayOpen(\App\Models\User $staff, string $uri): bool
    {
        if (! Gate::forUser($staff)->allows('ver-imagenes')) {
            return false;
        }
        $uids = $this->studyUidsFrom($uri);
        if ($uids === []) {
            return ! str_contains(parse_url($uri, PHP_URL_PATH) ?? '', 'dicom-web');
        }

        return ImagingScope::seesAll($staff)
            || collect($uids)->every(fn (string $uid) => ImagingScope::allowsUid($staff, $uid));
    }

    /**
     * Todos los estudios que nombra la URI: el de la RUTA («/studies/<uid>», nunca uno escrito en la consulta) y
     * los que pida la consulta (StudyInstanceUID, StudyInstanceUIDs o 0020000D). Todos tienen que pasar: antes se
     * tomaba la primera «/studies/…» de la URI completa y `?StudyInstanceUID=<ajeno>&x=/studies/<propio>` pasaba
     * (revisión de seguridad 2.0, I8). Una URI que no se puede leer, o con «..», regresa BAD_URI y se niega.
     *
     * @return list<string>
     */
    private function studyUidsFrom(string $uri): array
    {
        $parts = parse_url($uri);
        $path = rawurldecode((string) ($parts['path'] ?? ''));
        if ($parts === false || str_contains($path, '..') || str_contains($path, '//')) {
            return [self::BAD_URI];
        }
        $uids = [];
        if (preg_match('#/studies/([^/]+)#', $path, $m)) {
            $uids[] = $m[1];
        }

        parse_str((string) ($parts['query'] ?? ''), $query);
        foreach ($query as $key => $value) {
            if (! in_array(strtolower((string) $key), ['studyinstanceuids', 'studyinstanceuid', '0020000d'], true)) {
                continue;
            }
            foreach ((array) $value as $item) {
                if (! is_string($item)) {
                    return [self::BAD_URI];
                }
                foreach (preg_split('/[,\\\\]/', $item) ?: [] as $uid) {
                    $uids[] = trim($uid);
                }
            }
        }

        return array_values(array_unique(array_filter($uids, fn ($u) => $u !== '')));
    }
}

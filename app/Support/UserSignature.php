<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Firma digitalizada del médico (MF-01): la imagen que se estampa en el PDF de interpretación.
 *
 * - Las firmas nuevas van al disco privado `local` (storage/app/private/signatures), nunca al público:
 *   solo las lee el PDF o la ruta autenticada `users.signature.show`.
 * - Las firmas que ya existían (subidas antes de este cambio) viven en el
 *   disco `public` con la misma columna `users.signature_path`; se siguen leyendo de ahí hasta que se
 *   pasen al privado (`rad:firmas-privadas`).
 * - Quitar o reemplazar la firma solo limpia la columna: el archivo anterior no se borra.
 */
final class UserSignature
{
    public const DISK = 'local';

    public const LEGACY_DISK = 'public';

    /** Tamaño máximo en KB. */
    public const MAX_KB = 1024;

    /** Reglas de validación del archivo de firma (PNG o JPG, ≤ 1 MB). */
    public static function rules(): array
    {
        return ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg', 'mimetypes:image/png,image/jpeg', 'max:'.self::MAX_KB];
    }

    public static function messages(string $field = 'signature'): array
    {
        return [
            "{$field}.image" => 'La firma debe ser una imagen PNG o JPG.',
            "{$field}.mimes" => 'La firma debe ser una imagen PNG o JPG.',
            "{$field}.mimetypes" => 'La firma debe ser una imagen PNG o JPG.',
            "{$field}.max" => 'La firma no debe pesar más de 1 MB.',
        ];
    }

    /** Guarda la imagen en el disco privado y la asigna al usuario. Devuelve la ruta relativa. */
    public static function store(User $user, UploadedFile $file, ?Request $request = null): string
    {
        $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension()) === 'png' ? 'png' : 'jpg';
        $path = $file->storeAs('signatures', "u{$user->id}-".Str::random(16).".{$ext}", self::DISK);
        $user->forceFill(['signature_path' => $path])->save();
        self::audit($user, 'USER_SIGNATURE_SET', 'Firma digitalizada cargada', $request);

        return $path;
    }

    /** Quita la firma del usuario (no borra el archivo). */
    public static function remove(User $user, ?Request $request = null): void
    {
        if (! $user->signature_path) {
            return;
        }
        $user->forceFill(['signature_path' => null])->save();
        self::audit($user, 'USER_SIGNATURE_REMOVED', 'Firma digitalizada retirada', $request);
    }

    /** Disco donde está la firma del usuario (privado primero; público si es de antes). */
    public static function disk(?User $user): ?string
    {
        $path = $user?->signature_path;
        if (! $path) {
            return null;
        }
        foreach ([self::DISK, self::LEGACY_DISK] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return $disk;
            }
        }

        return null;
    }

    public static function exists(?User $user): bool
    {
        return self::disk($user) !== null;
    }

    /** Ruta absoluta del archivo (para dompdf) o null si no hay firma utilizable. */
    public static function absolutePath(?User $user): ?string
    {
        $disk = self::disk($user);

        return $disk ? Storage::disk($disk)->path($user->signature_path) : null;
    }

    /**
     * La firma como data URI para dompdf. Con una ruta de archivo, dompdf la rechaza si el almacenamiento vive
     * fuera de su «chroot» (la raíz de la app): releases con `storage` compartido o centros de la red de demo.
     * El data URI no depende de dónde esté el disco. Null si no hay firma utilizable.
     */
    public static function dataUri(?User $user): ?string
    {
        $disk = self::disk($user);
        if (! $disk) {
            return null;
        }
        $bytes = Storage::disk($disk)->get($user->signature_path);
        if ($bytes === null || $bytes === '') {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'image/png';

        return str_starts_with($mime, 'image/') ? 'data:'.$mime.';base64,'.base64_encode($bytes) : null;
    }

    private static function audit(User $user, string $action, string $what, ?Request $request): void
    {
        $request ??= request();
        AuditLog::create([
            'user_id' => $request?->user()?->id,
            'action' => $action,
            'model_type' => User::class,
            'model_id' => $user->id,
            'description' => "{$what} de la cuenta #{$user->id}",
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
        ]);
    }
}

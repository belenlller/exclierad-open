<?php

namespace App\Services;

use App\Models\DocumentSeal;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Sellado criptográfico de documentos clínicos (NOM-004: integridad verificable).
 * - seal(): SHA-256 del payload canónico (JSON con claves ordenadas) encadenado
 *   al sello inmediatamente anterior (prev_hash) → tamper-evident.
 * - verify(): recalcula el hash del documento actual y lo compara con el sellado.
 */
class DocumentSealService
{
    /** Hash canónico: JSON con claves ordenadas y sin flotantes ambiguos. */
    public function contentHash(array $payload): string
    {
        ksort($payload);
        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    public function seal(Model $document, array $payload): DocumentSeal
    {
        $contentHash = $this->contentHash($payload);
        $prev = DocumentSeal::orderByDesc('id')->first();
        $sealedAt = Carbon::now();

        $sealHash = hash('sha256', implode('|', [
            $contentHash,
            $prev?->seal_hash ?? 'GENESIS',
            $document::class,
            $document->getKey(),
            (string) Auth::id(),
            $sealedAt->toIso8601String(),
        ]));

        return DocumentSeal::create([
            'sealable_type' => $document::class,
            'sealable_id' => $document->getKey(),
            'algorithm' => 'sha256',
            'content_hash' => $contentHash,
            'prev_hash' => $prev?->seal_hash,
            'seal_hash' => $sealHash,
            'signed_by' => Auth::id(),
            'sealed_at' => $sealedAt,
        ]);
    }

    /**
     * ¿El payload dado coincide con lo que se selló? Comparación cruda. Para saber si un documento está
     * íntegro (incluida la reasignación por unificación de expedientes) usa SealVerifier::verifyDocument().
     */
    public function verify(Model $document, array $payload): ?bool
    {
        $seal = DocumentSeal::where('sealable_type', $document::class)
            ->where('sealable_id', $document->getKey())
            ->orderByDesc('id')->first();

        if (! $seal) {
            return null; // sin sello (documento previo a esta capacidad)
        }

        return hash_equals($seal->content_hash, $this->contentHash($payload));
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Enlace para que el paciente conteste un cuestionario desde su teléfono. El token es opaco, se guarda
 * solo su hash, caduca y sirve una vez.
 */
class FormInvite extends Model
{
    public const TTL_HOURS = 72;

    protected $fillable = ['form_definition_id', 'study_id', 'token_hash', 'expires_at', 'used_at', 'created_by'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }

    /** Crea la invitación y devuelve [modelo, token en claro]; el token en claro no se guarda. */
    public static function issue(FormDefinition $form, Study $study, ?int $userId): array
    {
        $token = Str::random(48);
        $invite = self::create([
            'form_definition_id' => $form->id,
            'study_id' => $study->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHours(self::TTL_HOURS),
            'created_by' => $userId,
        ]);

        return [$invite, $token];
    }

    public static function findUsable(string $token): ?self
    {
        $invite = self::where('token_hash', hash('sha256', $token))->first();

        return $invite && $invite->used_at === null && $invite->expires_at->isFuture() ? $invite : null;
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(FormDefinition::class, 'form_definition_id');
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}

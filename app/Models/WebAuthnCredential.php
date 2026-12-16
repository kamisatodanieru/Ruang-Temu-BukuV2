<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebAuthnCredential extends Model
{
    protected $table = 'webauthn_credentials';

    /**
     * Hanya label perangkat yang boleh di-mass-assign;
     * materi kriptografi dan user_id wajib ditetapkan secara eksplisit.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'public_key_pem',
        'credential_id_hash',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sign_count' => 'integer',
            'transports' => 'array',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

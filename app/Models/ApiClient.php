<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An external API consumer (e.g. Smartker). The DB stores only the sha256 hash
 * of the token; the plaintext is shown once at creation and never persisted.
 */
class ApiClient extends Model
{
    protected $fillable = ['name', 'token', 'active', 'abilities', 'last_used_at'];

    protected $casts = [
        'active'       => 'boolean',
        'abilities'    => 'array',
        'last_used_at' => 'datetime',
    ];

    /** Hash a plaintext token the way it is stored. */
    public static function hashToken(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /** No abilities (null/empty) or '*' means full access. */
    public function hasAbility(string $ability): bool
    {
        $abilities = $this->abilities ?? [];
        return $abilities === [] || in_array('*', $abilities, true) || in_array($ability, $abilities, true);
    }
}

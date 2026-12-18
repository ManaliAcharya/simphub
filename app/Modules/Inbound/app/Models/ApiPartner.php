<?php

namespace Modules\Inbound\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * A third party allowed to call the SimpHub Public API (/api/v1, client credentials +
 * signed requests). It reads only the clients it was granted, with the scopes it was granted.
 */
class ApiPartner extends Model
{
    use HasUuids;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_REVOKED = 'revoked';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'scopes'       => 'array',
            'ip_allowlist' => 'array',
            'revoked_at'   => 'datetime',
        ];
    }

    public function secrets(): HasMany
    {
        return $this->hasMany(ApiPartnerSecret::class);
    }

    public function keys(): HasMany
    {
        return $this->hasMany(ApiPartnerKey::class);
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(ApiPartnerToken::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(ApiPartnerLog::class);
    }

    /** The SimpHub clients this partner may read. */
    public function clients(): BelongsToMany
    {
        return $this->belongsToMany(Client::class, 'api_partner_clients', 'api_partner_id', 'client_id')->withTimestamps();
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /** @return list<string> */
    public function scopeList(): array
    {
        return array_values(array_filter((array) $this->scopes, 'is_string'));
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopeList(), true);
    }

    /** True when the allowlist is empty or $ip is in it (single IPs or CIDR ranges). */
    public function allowsIp(?string $ip): bool
    {
        $list = array_values(array_filter((array) $this->ip_allowlist, fn ($v) => is_string($v) && trim($v) !== ''));
        if ($list === []) {
            return true;
        }

        return $ip !== null && IpUtils::checkIp($ip, $list);
    }

    /** The active public key with this key id, or null. */
    public function activeKey(string $keyId): ?ApiPartnerKey
    {
        return $this->keys()->where('key_id', $keyId)->whereNull('revoked_at')->first();
    }
}

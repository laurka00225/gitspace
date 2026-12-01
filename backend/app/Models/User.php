<?php

namespace App\Models;

use App\Support\Roles;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $guarded = ['id'];

    protected $hidden = ['password', 'remember_token'];

    private ?array $roleCodes = null;

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_local' => 'boolean',
            'active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function delegate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegate_id');
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(SupportGroup::class);
    }

    public function devices()
    {
        return $this->hasMany(Device::class);
    }

    public function roleCodes(): array
    {
        if ($this->roleCodes === null) {
            $this->roleCodes = $this->roles()->pluck('code')->all();
            $this->roleCodes[] = Roles::DEMANDEUR; // tout agent DGTCP authentifié est demandeur
            $this->roleCodes = array_values(array_unique($this->roleCodes));
        }

        return $this->roleCodes;
    }

    public function flushRoleCache(): void
    {
        $this->roleCodes = null;
        $this->unsetRelation('roles');
    }

    public function hasRole(string ...$codes): bool
    {
        return (bool) array_intersect($codes, $this->roleCodes());
    }

    public function isAgent(): bool
    {
        return $this->hasRole(...Roles::AGENTS);
    }

    public function isManager(): bool
    {
        return $this->hasRole(Roles::RESPONSABLE);
    }

    public function groupIds(): array
    {
        return $this->groups()->pluck('support_groups.id')->all();
    }

    /** Niveau de support le plus élevé du profil. */
    public function supportLevel(): ?string
    {
        return match (true) {
            $this->hasRole(Roles::N3) => 'N3',
            $this->hasRole(Roles::N2, Roles::RESPONSABLE, Roles::ASTREINTE) => 'N2',
            $this->hasRole(Roles::N1) => 'N1',
            default => null,
        };
    }
}

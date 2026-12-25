<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Laravel\Sanctum\HasApiTokens;
use App\Support\StoreContext;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;
    use Notifiable;
    use HasApiTokens;
    use HasRoles;

    protected static function booted(): void
    {
        static::addGlobalScope('store-membership', function (Builder $query): void {
            $storeId = app(StoreContext::class)->id();
            if ($storeId !== null) {
                $query->whereHas('stores', fn (Builder $stores) => $stores->whereKey($storeId));
            }
        });

        static::created(function (User $user): void {
            $storeId = app(StoreContext::class)->id() ?? Store::query()->value('id');
            if ($storeId !== null) {
                $user->stores()->syncWithoutDetaching([$storeId]);
            }
        });
    }

    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class)->where('stores.is_active', true)->withTimestamps();
    }
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'fname',
        'mname',
        'lname',
        'username',
        'gender',
        'phone',
        'email',
        'password',
        'is_active',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }
}

<?php

namespace App\Models\Hub;

use App\Models\Concerns\UsesLandlordDatabase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Someone who gets an email when new training or an event is posted. Every email has an unsubscribe link. */
class HubSubscriber extends Model
{
    use UsesLandlordDatabase;

    protected $table = 'hub_subscribers';

    protected $fillable = ['email', 'name', 'phone', 'source', 'token', 'unsubscribed_at'];

    protected $casts = ['unsubscribed_at' => 'datetime'];

    public function scopeActive(Builder $q): Builder
    {
        return $q->whereNull('unsubscribed_at');
    }

    /** Adds the address if it is new. Someone who unsubscribed stays unsubscribed unless $resubscribe. */
    public static function add(string $email, ?string $name = null, string $source = 'form', bool $resubscribe = false, ?string $phone = null): self
    {
        $email = mb_strtolower(trim($email));
        $sub = static::query()->firstOrNew(['email' => $email]);
        if (! $sub->exists) {
            $sub->fill(['name' => $name, 'phone' => $phone, 'source' => $source, 'token' => Str::random(40)]);
        } else {
            $sub->name = $sub->name ?: $name;
            $sub->phone = $sub->phone ?: $phone;
            if ($resubscribe) {
                $sub->unsubscribed_at = null;
            }
        }
        $sub->save();

        return $sub;
    }
}

<?php

namespace App\Models\Hub;

use App\Models\Concerns\UsesLandlordDatabase;
use Illuminate\Database\Eloquent\Model;

/** One person registered for an event. `attended` is marked by an admin afterwards. */
class HubRegistration extends Model
{
    use UsesLandlordDatabase;

    protected $table = 'hub_registrations';

    protected $fillable = ['event_id', 'name', 'email', 'phone', 'partner_code', 'partner_id', 'reminders', 'attended',
        'day_reminded_at', 'hour_reminded_at', 'token'];

    protected $casts = ['reminders' => 'boolean', 'attended' => 'boolean', 'day_reminded_at' => 'datetime', 'hour_reminded_at' => 'datetime'];

    public function event()
    {
        return $this->belongsTo(HubEvent::class, 'event_id');
    }

    public function partner()
    {
        return $this->belongsTo(\App\Models\Partner::class);
    }
}

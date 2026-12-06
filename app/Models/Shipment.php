<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Shipment extends Model
{
    protected $fillable = [
        'donation_id',
        'ekspedisi',
        'no_resi',
        'origin_destination_id',
        'destination_id',
        'berat_gram',
        'layanan_kurir',
        'estimasi_ongkir',
        'status',
        'last_tracked_at',
        'recipient_phone_last5',
        'last_tracking_attempt_at',
        'tracking_attempt_token',
        'tracking_failure_count',
        'next_tracking_attempt_at',
    ];

    protected $hidden = [
        'recipient_phone_last5',
        'tracking_attempt_token',
    ];

    protected $casts = [
        'origin_destination_id' => 'integer',
        'destination_id' => 'integer',
        'berat_gram' => 'integer',
        'last_tracked_at' => 'datetime',
        'recipient_phone_last5' => 'encrypted',
        'last_tracking_attempt_at' => 'datetime',
        'tracking_failure_count' => 'integer',
        'next_tracking_attempt_at' => 'datetime',
    ];

    public function Donation()
    {
        return $this->belongsTo(Donation::class);
    }
}

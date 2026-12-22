<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockTransfer extends Model
{
    /** Sent stock that has not been accepted, rejected or cancelled yet. */
    public const OPEN = ['in_transit', 'receiving'];

    protected $guarded = ['id'];

    protected $hidden = ['fingerprint', 'created_by'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function lines()
    {
        return $this->hasMany(StockTransferLine::class)->orderBy('position');
    }
}

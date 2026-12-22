<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockTransferLine extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'position' => 'integer', 'serial_tracking' => 'boolean', 'batches' => 'array'];
    }

    public function transfer()
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    /** This item was sent to another branch and could still come back if the transfer is rejected or cancelled. */
    public static function inTransit(int $itemId): bool
    {
        return self::where('item_id', $itemId)
            ->whereHas('transfer', fn ($query) => $query->where('direction', 'out')->whereIn('status', StockTransfer::OPEN))->exists();
    }
}

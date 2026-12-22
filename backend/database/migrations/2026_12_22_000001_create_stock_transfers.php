<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each branch keeps its own record of a transfer; the uuid is the same on both sides.
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('fingerprint', 64)->nullable();
            $table->string('direction', 3);
            $table->string('status', 20);
            $table->string('reference', 60)->nullable()->index();
            $table->string('branch_host');
            $table->string('branch_name');
            $table->string('note', 500)->nullable();
            $table->string('close_reason', 500)->nullable();
            $table->string('sent_by')->nullable();
            $table->string('closed_by')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestampTz('sent_at');
            $table->timestampTz('closed_at')->nullable();
            $table->timestampsTz();
            $table->index(['direction', 'status']);
        });
        DB::statement("ALTER TABLE stock_transfers ADD CONSTRAINT stock_transfers_state_check CHECK ((direction = 'out' AND status IN ('in_transit', 'receiving', 'received', 'rejected', 'cancelled')) OR (direction = 'in' AND status IN ('received', 'rejected')))");
        Schema::create('stock_transfer_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained();
            $table->integer('position');
            // Empty on an incoming transfer that was rejected.
            $table->foreignId('item_id')->nullable()->constrained();
            $table->foreignId('stock_movement_id')->nullable()->constrained('movements');
            $table->string('sku');
            $table->string('barcode', 500)->nullable();
            $table->string('name');
            $table->string('unit');
            $table->boolean('serial_tracking');
            $table->integer('quantity');
            $table->jsonb('batches');
            $table->unique(['stock_transfer_id', 'position']);
            $table->index('item_id');
        });
        DB::statement('ALTER TABLE stock_transfer_lines ADD CONSTRAINT stock_transfer_lines_quantity_check CHECK (quantity > 0)');
    }

    public function down(): void
    {
        if (DB::table('stock_transfers')->exists()) {
            throw new RuntimeException('Stock transfers have been recorded. Keep their history.');
        }
        Schema::dropIfExists('stock_transfer_lines');
        Schema::dropIfExists('stock_transfers');
    }
};

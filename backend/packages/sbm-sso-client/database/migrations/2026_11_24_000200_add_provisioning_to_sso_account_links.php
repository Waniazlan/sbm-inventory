<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Portal issue time (milliseconds) of the last applied create/update/deactivate; older calls are ignored.
        Schema::table('sso_account_links', fn (Blueprint $table) => $table->unsignedBigInteger('provisioned_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('sso_account_links', fn (Blueprint $table) => $table->dropColumn('provisioned_at'));
    }
};

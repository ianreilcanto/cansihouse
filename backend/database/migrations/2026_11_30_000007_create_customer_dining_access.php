<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dining_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dining_table_id')->constrained()->restrictOnDelete();
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('ended_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('opened_at', 6);
            $table->dateTime('ended_at', 6)->nullable();
            $table->unique(['id', 'dining_table_id'], 'dining_session_table_unique');
            $table->index(['dining_table_id', 'ended_at']);
        });

        Schema::table('customer_table_sessions', function (Blueprint $table) {
            $table->dateTime('expires_at', 6)->nullable()->change();
            $table->unsignedBigInteger('dining_session_id')->nullable();
            $table->string('approval_reference', 16)->nullable()->unique();
            $table->dateTime('approved_at', 6)->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreign(['dining_session_id', 'dining_table_id'], 'customer_dining_session_table_fk')
                ->references(['id', 'dining_table_id'])->on('dining_sessions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('customer_table_sessions')->whereNull('expires_at')->exists()) {
            throw new RuntimeException('Cannot roll back while customer sessions without a fixed expiry exist.');
        }
        Schema::table('customer_table_sessions', function (Blueprint $table) {
            $table->dropForeign('customer_dining_session_table_fk');
            $table->dropConstrainedForeignId('approved_by');
            $table->dropUnique(['approval_reference']);
            $table->dropColumn(['dining_session_id', 'approval_reference', 'approved_at']);
            $table->dateTime('expires_at', 6)->nullable(false)->change();
        });
        Schema::dropIfExists('dining_sessions');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_batches', function (Blueprint $table) {
            $table->dropForeign(DB::getDriverName() === 'sqlite' ? ['customer_table_session_id', 'dining_session_id'] : 'batch_customer_dining_fk');
        });
        Schema::table('order_batches', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_table_session_id')->nullable()->change();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreign(['customer_table_session_id', 'dining_session_id'], 'batch_customer_dining_fk')
                ->references(['id', 'dining_session_id'])->on('customer_table_sessions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('order_batches')->whereNull('customer_table_session_id')->orWhereNotNull('submitted_by')->exists()) {
            throw new RuntimeException('Cannot roll back while staff-submitted batches exist.');
        }
        Schema::table('order_batches', function (Blueprint $table) {
            $table->dropForeign(DB::getDriverName() === 'sqlite' ? ['customer_table_session_id', 'dining_session_id'] : 'batch_customer_dining_fk');
            $table->dropConstrainedForeignId('submitted_by');
        });
        Schema::table('order_batches', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_table_session_id')->nullable(false)->change();
            $table->foreign(['customer_table_session_id', 'dining_session_id'], 'batch_customer_dining_fk')
                ->references(['id', 'dining_session_id'])->on('customer_table_sessions')->restrictOnDelete();
        });
    }
};

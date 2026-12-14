<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_waiter_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('waiter_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('batch_id');
            $table->dateTime('assigned_at', 6);
            $table->foreign(['batch_id', 'order_id'], 'waiter_assignment_batch_order_fk')
                ->references(['id', 'order_id'])->on('order_batches')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_waiter_assignments');
    }
};

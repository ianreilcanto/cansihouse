<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number')->unique();
            $table->foreignId('dining_table_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('customer_table_session_id')->nullable();
            $table->string('status');
            $table->char('currency', 3);
            $table->decimal('subtotal', 12, 2);
            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('service_charge', 12, 2)->default(0);
            $table->decimal('tax', 12, 2)->default(0);
            $table->decimal('total', 12, 2);
            $table->text('notes')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('served_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('verified_at', 6)->nullable();
            $table->dateTime('sent_at', 6)->nullable();
            $table->dateTime('served_at', 6)->nullable();
            $table->dateTime('completed_at', 6)->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->foreign(['customer_table_session_id', 'dining_table_id'], 'order_session_table_fk')
                ->references(['id', 'dining_table_id'])->on('customer_table_sessions')->restrictOnDelete();
            $table->index(['status', 'created_at']);
            $table->index(['dining_table_id', 'created_at']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('menu_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('unit_price', 12, 2);
            $table->string('destination');
            $table->unsignedInteger('quantity');
            $table->text('notes')->nullable();
            $table->decimal('line_total', 12, 2);
            $table->string('status');
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->unique(['id', 'order_id'], 'order_item_id_order_unique');
        });

        Schema::create('order_item_modifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('modifier_option_id')->nullable()->constrained()->nullOnDelete();
            $table->string('group_name');
            $table->string('option_name');
            $table->decimal('unit_price_adjustment', 12, 2);
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
        });

        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('old_status')->nullable();
            $table->string('new_status');
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('occurred_at', 6);
            $table->text('reason')->nullable();
        });

        Schema::create('order_item_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id')->constrained()->restrictOnDelete();
            $table->string('old_status')->nullable();
            $table->string('new_status');
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('occurred_at', 6);
            $table->text('reason')->nullable();
        });

        Schema::create('order_edit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('occurred_at', 6);
            $table->text('reason')->nullable();
            $table->json('before');
            $table->json('after');
        });

        Schema::create('preparation_tickets', function (Blueprint $table) {
            $table->id();
            $table->string('ticket_number')->unique();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('station');
            $table->string('state');
            $table->dateTime('sent_at', 6)->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->unique(['id', 'order_id'], 'ticket_id_order_unique');
            $table->index(['station', 'state', 'created_at'], 'ticket_queue_index');
        });

        Schema::create('preparation_ticket_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ticket_id');
            $table->unsignedBigInteger('order_item_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedInteger('quantity');
            $table->json('item_snapshot');
            $table->json('modifier_snapshots');
            $table->text('notes_snapshot')->nullable();
            $table->string('state');
            $table->dateTime('served_at', 6)->nullable();
            $table->foreignId('served_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->foreign(['ticket_id', 'order_id'], 'ticket_item_ticket_order_fk')
                ->references(['id', 'order_id'])->on('preparation_tickets')->restrictOnDelete();
            $table->foreign(['order_item_id', 'order_id'], 'ticket_item_item_order_fk')
                ->references(['id', 'order_id'])->on('order_items')->restrictOnDelete();
            $table->index(['state', 'ticket_id']);
        });

        Schema::create('preparation_ticket_item_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_item_id')->constrained('preparation_ticket_items')->restrictOnDelete();
            $table->string('old_state')->nullable();
            $table->string('new_state');
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('occurred_at', 6);
            $table->text('reason')->nullable();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_item_quantity_check CHECK (quantity > 0)');
            DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_item_amount_check CHECK (unit_price >= 0 AND line_total >= 0)');
            DB::statement('ALTER TABLE preparation_ticket_items ADD CONSTRAINT ticket_item_quantity_check CHECK (quantity > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('preparation_ticket_item_histories');
        Schema::dropIfExists('preparation_ticket_items');
        Schema::dropIfExists('preparation_tickets');
        Schema::dropIfExists('order_edit_logs');
        Schema::dropIfExists('order_item_status_histories');
        Schema::dropIfExists('order_status_histories');
        Schema::dropIfExists('order_item_modifiers');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};

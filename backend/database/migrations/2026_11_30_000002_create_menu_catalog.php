<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('menu_categories')->restrictOnDelete();
            $table->string('slug')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('image_path')->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_visible')->default(true);
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->softDeletes();
            $table->index(['parent_id', 'is_active', 'is_visible', 'sort_order'], 'category_display_index');
        });

        Schema::create('menu_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained('menu_categories')->restrictOnDelete();
            $table->string('code')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('image_path')->nullable();
            $table->decimal('price', 12, 2);
            $table->string('destination');
            $table->integer('sort_order')->default(0);
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_available')->default(true);
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->softDeletes();
            $table->index(['category_id', 'is_active', 'is_available', 'sort_order'], 'item_display_index');
        });

        Schema::create('menu_item_price_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_item_id')->constrained()->restrictOnDelete();
            $table->decimal('old_price', 12, 2);
            $table->decimal('new_price', 12, 2);
            $table->dateTime('effective_at', 6);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
        });

        Schema::create('modifier_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedSmallInteger('min_selections')->default(0);
            $table->unsignedSmallInteger('max_selections');
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->softDeletes();
        });

        Schema::create('modifier_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('modifier_group_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->decimal('price_adjustment', 12, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->softDeletes();
        });

        Schema::create('category_modifier_groups', function (Blueprint $table) {
            $table->foreignId('category_id')->constrained('menu_categories')->restrictOnDelete();
            $table->foreignId('modifier_group_id')->constrained()->restrictOnDelete();
            $table->primary(['category_id', 'modifier_group_id']);
        });

        Schema::create('item_modifier_groups', function (Blueprint $table) {
            $table->foreignId('menu_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('modifier_group_id')->constrained()->restrictOnDelete();
            $table->primary(['menu_item_id', 'modifier_group_id']);
        });

        Schema::create('menu_availability_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->nullable()->constrained('menu_categories')->restrictOnDelete();
            $table->foreignId('menu_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedTinyInteger('weekday');
            $table->time('start_time');
            $table->time('end_time');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('outside_window_display');
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE menu_items ADD CONSTRAINT menu_items_price_check CHECK (price >= 0)');
            DB::statement('ALTER TABLE modifier_groups ADD CONSTRAINT modifier_selections_check CHECK (min_selections <= max_selections)');
            DB::statement('ALTER TABLE menu_availability_rules ADD CONSTRAINT menu_rule_owner_check CHECK ((category_id IS NULL) <> (menu_item_id IS NULL))');
            DB::statement('ALTER TABLE menu_availability_rules ADD CONSTRAINT menu_rule_weekday_check CHECK (weekday BETWEEN 0 AND 6)');
            DB::statement('ALTER TABLE menu_availability_rules ADD CONSTRAINT menu_rule_dates_check CHECK (start_date IS NULL OR end_date IS NULL OR start_date <= end_date)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_availability_rules');
        Schema::dropIfExists('item_modifier_groups');
        Schema::dropIfExists('category_modifier_groups');
        Schema::dropIfExists('modifier_options');
        Schema::dropIfExists('modifier_groups');
        Schema::dropIfExists('menu_item_price_history');
        Schema::dropIfExists('menu_items');
        Schema::dropIfExists('menu_categories');
    }
};

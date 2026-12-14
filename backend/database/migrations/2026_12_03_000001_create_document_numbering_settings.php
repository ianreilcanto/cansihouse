<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_numbering_settings', function (Blueprint $table) {
            $table->id();
            $table->string('bill_prefix', 12)->default('BILL');
            $table->string('receipt_prefix', 12)->default('RCT');
            $table->unsignedTinyInteger('number_digits')->default(6);
            $table->timestamps();
        });
        DB::table('document_numbering_settings')->insert(['created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('document_numbering_settings');
    }
};

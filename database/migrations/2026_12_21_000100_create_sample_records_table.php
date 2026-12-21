<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rows created by the sample content seeder, so `uec:sample:remove` deletes exactly
 * those and never real content. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sample_records', function (Blueprint $table) {
            $table->id();
            $table->string('record_type', 30); // see App\Models\SampleRecord::TYPES
            $table->string('record_key', 40);  // primary key of the sample row
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['record_type', 'record_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sample_records');
    }
};

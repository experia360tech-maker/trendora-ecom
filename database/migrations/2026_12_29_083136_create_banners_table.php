<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('banners', function (Blueprint $table) {
            $table->id();
            $table->string('type', 32);
            $table->string('title', 150);
            $table->string('subtitle')->nullable();
            $table->string('cta', 60)->nullable();
            $table->string('target_type', 32)->default('none');
            $table->text('target_value')->nullable();
            $table->string('desktop_path')->nullable();
            $table->string('mobile_path')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(false);
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->timestamps();
            $table->index(['is_active', 'sort_order', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('banners')->exists()) {
            throw new RuntimeException('Export and remove banners before rolling back.');
        }
        Schema::dropIfExists('banners');
    }
};

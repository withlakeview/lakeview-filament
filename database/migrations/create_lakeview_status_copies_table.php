<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lakeview_status_copies', function (Blueprint $table) {
            $table->string('video_id', 64)->primary();
            $table->string('status');
            $table->string('title')->nullable();
            $table->unsignedInteger('duration')->nullable();
            $table->string('poster_url')->nullable();
            $table->timestamp('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lakeview_status_copies');
    }
};

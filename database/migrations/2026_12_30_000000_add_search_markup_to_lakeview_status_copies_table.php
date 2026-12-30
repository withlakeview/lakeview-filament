<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Status Copy also keeps the shape of the Video and its Search markup, for the public page.
 * The copies that are there stay, with null in these columns until the next check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lakeview_status_copies', function (Blueprint $table) {
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            // Null when the copy was made before this migration: Lakeview was not asked yet.
            $table->boolean('search_listing')->nullable();
            $table->json('search_markup')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lakeview_status_copies', function (Blueprint $table) {
            $table->dropColumn(['width', 'height', 'search_listing', 'search_markup']);
        });
    }
};

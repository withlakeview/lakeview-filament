<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_editor')->default(true);
        });

        Schema::create('lessons', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('video_id')->nullable();
            $table->json('clips')->nullable();
            $table->string('trailer_title')->nullable();
            $table->string('trailer_id')->nullable();
            $table->timestamps();
        });

        Schema::create('chapters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_id')->constrained()->cascadeOnDelete();
            $table->integer('position')->default(0);
            $table->string('title')->nullable();
            $table->string('video_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chapters');
        Schema::dropIfExists('lessons');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_editor');
        });
    }
};

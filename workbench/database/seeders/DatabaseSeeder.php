<?php

declare(strict_types=1);

namespace Workbench\Database\Seeders;

use Illuminate\Database\Seeder;
use Workbench\App\Models\Lesson;
use Workbench\App\Models\User;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        User::factory()->create(['name' => 'Editor', 'email' => 'editor@example.com']);
        User::factory()->viewer()->create(['name' => 'Viewer', 'email' => 'viewer@example.com']);

        Lesson::factory()->create();
        Lesson::factory()->create(['title' => 'Coiling a rope']);
    }
}

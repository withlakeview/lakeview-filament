<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Workbench\App\Models\Lesson;

// The public page of a lesson, as a site shows it to everyone. It holds the example of the README.
Route::get('/lessons/{lesson}', static fn (Lesson $lesson) => view('workbench::lesson', ['lesson' => $lesson]));

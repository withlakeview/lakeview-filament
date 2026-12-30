{{-- The public page of a lesson. The component is the example in the README, "Show the Video on your site". --}}
<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1" />
        <title>{{ $lesson->title }}</title>
    </head>
    <body style="max-width: 48rem; margin: 2rem auto; font-family: sans-serif">
        <h1>{{ $lesson->title }}</h1>

        <x-lakeview::video :id="$lesson->video_id" :title="$lesson->title" />
    </body>
</html>

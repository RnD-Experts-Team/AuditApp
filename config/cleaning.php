<?php

return [
    /*
    | Role names (as they arrive from pizzasys in user_store_roles.role_name) that
    | identify a Store Manager — used to decide who gets notified when a task is
    | created for a store. Adjust to match the real auth role strings.
    */
    'manager_roles' => array_filter(array_map('trim', explode(
        ',',
        env('CLEANING_MANAGER_ROLES', 'Store Manager')
    ))),

    /*
    | Role names that verify cleaning — used to decide who gets notified
    | when a task is marked as completed (they need to come verify it).
    */
    'auditor_roles' => array_filter(array_map('trim', explode(
        ',',
        env('CLEANING_AUDITOR_ROLES', 'Cleaning Specialist')
    ))),

    /*
    | Media (photo + video) handling.
    |
    | Only the things that belong to the MACHINE live here — binary paths, the
    | disk, the queue. Everything the client is meant to decide for himself
    | (how big, how long, how hard to compress, how long to keep) lives in the
    | cleaning_settings table instead, so he can change it from the dashboard
    | without a deploy. See CleaningSetting::DEFAULTS.
    */
    'media' => [
        // Absolute paths, or bare names if they are on PATH. ffmpeg is not in
        // the worker image by default — Dockerfile.worker installs it.
        'ffmpeg'  => env('FFMPEG_PATH', 'ffmpeg'),
        'ffprobe' => env('FFPROBE_PATH', 'ffprobe'),

        // The disk every attachment lives on.
        'disk' => env('CLEANING_MEDIA_DISK', 'public'),

        // Compression runs on its own queue so a 3-minute video can never sit
        // in front of a notification. Point a dedicated worker at it in
        // production: `queue:work --queue=media,default`.
        'queue' => env('CLEANING_MEDIA_QUEUE', 'media'),

        // Hard ceiling for one ffmpeg run, in seconds. The supervisor worker
        // allows 3600; this keeps a corrupt upload from eating all of it.
        'timeout' => (int) env('CLEANING_MEDIA_TIMEOUT', 900),

        // Accepted upload types. Anything else is refused at validation.
        'image_mimes' => ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'],
        'video_mimes' => ['video/mp4', 'video/quicktime', 'video/webm', 'video/x-matroska', 'video/3gpp'],
    ],
];

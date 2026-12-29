<?php

use App\Models\User;

return [
    'connection' => env('CHECKPOINT_QUEUE_CONNECTION'),
    'queue' => env('CHECKPOINT_QUEUE', 'checkpoint'),
    'concurrency' => (int) env('CHECKPOINT_CONCURRENCY', 3),
    'seed_size' => 200,
    'lease_minutes' => 20,
    'defaults' => [
        'roles' => User::ROLES,
        'campaigns' => [],
        'minimum_activity' => 10,
        'days_per_week' => 3,
        'metrics' => [
            User::ROLE_AGENT => ['calls', 'attendance', 'captures', 'sales'],
            User::ROLE_TEAM_LEADER => ['attendance', 'calls', 'captures', 'imports', 'email', 'sales'],
            User::ROLE_ADMIN => ['attendance', 'imports', 'email'],
            User::ROLE_SUPER_ADMIN => ['attendance', 'imports', 'email'],
        ],
        'achievements' => ['century' => 100, 'consistency' => 4, 'growth' => 25],
        'role_achievements' => [],
        'personalities' => ['consistency' => 4, 'growth' => 25, 'connections' => 100, 'operations' => 25],
        'brand' => 'CID Wrapped',
        'aura' => ['#dbfb52', '#ff775e', '#b6a4ff'],
    ],
];

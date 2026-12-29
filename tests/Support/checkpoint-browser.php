<?php

// php tests/Support/checkpoint-browser.php seed
// php -S 127.0.0.1:8887 -t public tests/Support/checkpoint-browser.php
if (! in_array(PHP_SAPI, ['cli', 'cli-server'], true)
    || (PHP_SAPI === 'cli-server' && ! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true))) {
    http_response_code(403);
    exit;
}

$workspace = dirname(__DIR__, 2);
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $publicFile = realpath($workspace.'/public'.$path);
    if ($path !== '/' && $publicFile && str_starts_with($publicFile, realpath($workspace.'/public').DIRECTORY_SEPARATOR) && is_file($publicFile)) {
        return false;
    }
}

require_once $workspace.'/vendor/autoload.php';
$storage = $workspace.'/storage/framework/testing/checkpoint-browser';
$database = $storage.'/fixture.sqlite';
foreach (['app/private', 'app/public', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs'] as $directory) {
    if (! is_dir($storage.'/'.$directory)) {
        mkdir($storage.'/'.$directory, 0700, true);
    }
}
foreach ([
    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_URL' => 'http://127.0.0.1:8887',
    'APP_KEY' => 'base64:'.base64_encode(hash('sha256', 'checkpoint-browser-fixture', true)),
    'APP_CONFIG_CACHE' => $storage.'/no-config.php', 'APP_ROUTES_CACHE' => $storage.'/no-routes.php',
    'APP_TIMEZONE' => 'UTC', 'VICI_REPORT_TIMEZONE' => 'UTC', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database,
    'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'file', 'SESSION_COOKIE' => 'checkpoint_browser_fixture',
    'SESSION_SECURE_COOKIE' => 'false', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null',
    'QUEUE_CONNECTION' => 'sync', 'CHECKPOINT_QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'single',
] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
$app = require $workspace.'/bootstrap/app.php';
$app->useStoragePath($storage);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config([
    'vicidial.auto_bootstrap_on_crm_login' => false,
    'email_campaigns.live_enabled' => false,
    'broadcasting.default' => 'null',
]);
if (! $app->environment('testing') || config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== $database) {
    throw new RuntimeException('Unsafe browser fixture configuration.');
}

if (PHP_SAPI === 'cli-server') {
    $app->handleRequest(Illuminate\Http\Request::capture());

    return;
}
if (($argv[1] ?? '') !== 'seed') {
    exit("Use seed, or run this script as the loopback PHP server router.\n");
}
if (! is_file($database)) {
    touch($database);
}
Illuminate\Support\Facades\Artisan::call('migrate:fresh', ['--force' => true]);
Illuminate\Support\Facades\Cache::flush();
$campaign = App\Models\Campaign::updateOrCreate(['code' => 'mbsales'], ['name' => 'Synthetic campaign', 'is_active' => true]);
foreach (App\Services\TelephonyFeatureService::FEATURE_KEYS as $key) {
    App\Models\SystemSetting::updateOrCreate(['setting_key' => 'telephony_feature_'.$key], ['setting_value' => '0']);
}
$actors = [];
foreach (['agent' => App\Models\User::ROLE_AGENT, 'admin' => App\Models\User::ROLE_SUPER_ADMIN, 'outsider' => App\Models\User::ROLE_TEAM_LEADER] as $alias => $role) {
    $actors[$alias] = App\Models\User::query()->firstOrNew(['username' => 'wrapped-'.$alias]);
    $actors[$alias]->forceFill([
        'name' => 'Synthetic '.ucfirst($alias), 'full_name' => 'Synthetic '.ucfirst($alias),
        'email' => 'wrapped-'.$alias.'@example.invalid', 'password' => 'Wrapped-Fixture-2026!', 'role' => $role,
        'created_at' => '2025-01-01 00:00:00', 'auto_vici_login' => false, 'default_campaign' => 'mbsales',
    ])->save();
}

$agent = $actors['agent'];
foreach ([1 => 4, 2 => 5, 3 => 6, 7 => 8, 8 => 10, 9 => 14] as $month => $volume) {
    for ($index = 1; $index <= $volume; $index++) {
        App\Models\TelephonyCallHistory::query()->updateOrCreate([
            'vicidial_server_id' => 1, 'crm_campaign_id' => $campaign->id,
            'source_table' => 'vicidial_log', 'source_unique_id' => "wrapped-{$month}-{$index}",
        ], [
            'crm_user_id' => $agent->id, 'direction' => 'OUTBOUND', 'human_answered' => $index % 2 === 0,
            'call_started_at' => sprintf('2026-%02d-%02d 11:00:00', $month, $index),
            'phone_number' => 'synthetic-private',
        ]);
    }
}
foreach (['2026-07-06', '2026-07-08', '2026-07-10', '2026-07-13', '2026-07-14', '2026-07-17'] as $day) {
    App\Models\AttendanceLog::query()->firstOrCreate(['user_id' => $agent->id, 'event_type' => 'login', 'event_time' => $day.' 08:00:00']);
}

// Fixture time is fixed so the annual sample is reproducible on any machine.
\Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-12-22 12:00:00', 'UTC'));
\Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-22 12:00:00', 'UTC'));
$settings = config('checkpoint.defaults');
$settings['roles'] = [App\Models\User::ROLE_AGENT];
$settings['minimum_activity'] = 3;
$settings['achievements']['century'] = 20;
$settings['achievements']['consistency'] = 2;
$settings['personalities']['connections'] = 15;
$edition = App\Models\Checkpoint::query()->updateOrCreate(['year' => 2026], [
    'timezone' => 'Asia/Manila', 'cutoff' => '2026-09-30', 'settings' => $settings,
]);
$rollout = app(App\Services\Checkpoint\CheckpointRollout::class);
$rollout->unpublish($edition);
Illuminate\Support\Facades\DB::table('checkpoint_engagements')->where('checkpoint_id', $edition->id)->delete();
$run = $rollout->start($edition);
$rollout->advance($run);
$rollout->advance($run);
$rollout->publish($run);
$rollout->tick();
echo "CID Wrapped browser fixture ready.\n";

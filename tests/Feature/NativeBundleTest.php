<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

it('keeps personal data and agent config out of the Android bundle', function (string $path) {
    expect(config('nativephp.cleanup_exclude_files'))->toContain($path);
})->with(['docs', '.claude', '.mcp.json', 'database/database.sqlite', 'storage/app/private/livewire-tmp']);

it('strips secrets and local build settings from the bundled .env', function (string $key) {
    expect(config('nativephp.cleanup_env_keys'))->toContain($key);
})->with(['APP_KEY', 'APP_PREVIOUS_KEYS', 'TMDB_TOKEN', '*_PASSWORD', 'ANDROID_KEYSTORE_FILE', 'ANDROID_KEY_ALIAS', 'NATIVEPHP_ANDROID_SDK_LOCATION']);

const RELEASE_ENV = "APP_ENV=production\nAPP_DEBUG=false\n";

/**
 * @param  array<string, string>  $files
 */
function checkApk(array $files): int
{
    $bundle = (string) tempnam(sys_get_temp_dir(), 'bundle');
    $apk = (string) tempnam(sys_get_temp_dir(), 'apk');

    try {
        $zip = new ZipArchive();
        $zip->open($bundle, ZipArchive::OVERWRITE);
        foreach (['artisan' => '', '.env' => RELEASE_ENV, ...$files] as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        $zip->open($apk, ZipArchive::OVERWRITE);
        $zip->addFile($bundle, 'assets/laravel_bundle.zip');
        $zip->close();

        return (int) Process::run([base_path('docs/check-apk.sh'), $apk])->exitCode();
    } finally {
        unlink($bundle);
        unlink($apk);
    }
}

it('accepts a clean APK', function () {
    expect(checkApk(['.env.example' => 'TMDB_TOKEN=', 'storage/app/private/.gitignore' => '*']))->toBe(0);
});

it('rejects an APK with personal data or secrets', function (string $file, string $content) {
    expect(checkApk([$file => $content]))->toBe(1);
})->with([
    'library seed' => ['database/seed.sqlite', 'x'],
    'TV Time export' => ['docs/Dati TV Time/user.csv', 'x'],
    'agent config' => ['.claude/settings.json', '{}'],
    'composer credentials' => ['auth.json', '{}'],
    'signing key' => ['credentials/app-release-key.jks', 'x'],
    'leftover upload' => ['storage/app/private/livewire-tmp/a.zip.json', '{}'],
    'TMDB token' => ['.env', RELEASE_ENV.'TMDB_TOKEN=abc'],
    'app key' => ['.env', RELEASE_ENV.'APP_KEY=base64:abc='],
    'previous app keys' => ['.env', RELEASE_ENV.'APP_PREVIOUS_KEYS=base64:abc='],
    'debug mode' => ['.env', "APP_ENV=production\nAPP_DEBUG=true"],
    'local environment' => ['.env', "APP_ENV=local\nAPP_DEBUG=false"],
    'debug mode enabled by a duplicate key' => ['.env', RELEASE_ENV.'APP_DEBUG=true'],
    'missing debug setting' => ['.env', 'APP_ENV=production'],
]);

it('does not approve a file that is not a NativePHP APK', function () {
    expect(Process::run([base_path('docs/check-apk.sh'), base_path('composer.json')])->exitCode())->toBe(2);
});

function guardBuild(string $command, bool $withSeed = true): int
{
    $project = sys_get_temp_dir().'/guard-'.uniqid();
    File::makeDirectory($project.'/database', recursive: true);

    try {
        if ($withSeed) {
            File::put($project.'/database/seed.sqlite', 'x');
        }

        return (int) Process::env(['CLAUDE_PROJECT_DIR' => $project])
            ->input((string) json_encode(['tool_input' => ['command' => $command]]))
            ->run(['bash', base_path('.claude/hooks/guard-release-personal-data.sh')])
            ->exitCode();
    } finally {
        File::deleteDirectory($project);
    }
}

it('blocks a distributable build while the personal library is in place', function (string $command) {
    expect(guardBuild($command))->toBe(2);
})->with([
    'default build type' => 'php artisan native:package android --no-interaction',
    'explicit release' => 'php artisan native:package android --build-type=release',
    'bundle' => 'php artisan native:package android --build-type=bundle',
    'option before the command' => 'php artisan --no-interaction native:package android',
    'pseudo-TTY wrapper' => 'script -qfec "JAVA_HOME=/jdk php artisan native:package android --no-interaction" /dev/null',
    'line continuation' => "php artisan \\\n  native:package android",
    'iOS release' => 'php artisan native:build --release',
]);

it('allows a distributable build once the personal library is moved away', function () {
    expect(guardBuild('php artisan native:package android --no-interaction', withSeed: false))->toBe(0);
});

it('allows development commands with the personal library in place', function (string $command) {
    expect(guardBuild($command))->toBe(0);
})->with(['php artisan native:run android', 'php artisan native:install android', 'php artisan test']);

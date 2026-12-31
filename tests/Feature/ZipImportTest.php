<?php

declare(strict_types=1);

use App\Models\Show;
use App\Models\User;
use App\Models\WatchedEpisode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function recordsCsv(): string
{
    return "key,s_id,series_name,season_number,episode_number,is_archived,is_for_later,followed_at,updated_at\n"
        ."user-series-1,1234,Test Show,,,false,false,,\n"
        ."watch-episode-1,1234,Test Show,1,1,,,,2026-01-01\n";
}

function exportZip(array $files): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'tvt').'.zip';
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();

    $bytes = (string) file_get_contents($path);
    unlink($path);

    return UploadedFile::fake()->createWithContent('export.zip', $bytes);
}

it('imports shows and watches from a tv time zip', function () {
    $user = User::factory()->withoutTmdbToken()->create();

    Livewire::actingAs($user)->test('pages::settings.import')
        ->call('import', 'export.zip', base64_encode(exportZip(['tracking-prod-records-v2.csv' => recordsCsv()])->getContent()))
        ->assertHasNoErrors();

    $show = Show::where('tvdb_id', 1234)->first();
    expect($show)->not->toBeNull()
        ->and($show->name)->toBe('Test Show')
        ->and(WatchedEpisode::where('user_id', $user->id)->count())->toBe(1);
});

it('runs the tmdb sync after import when a token is configured', function () {
    config(['services.tmdb.token' => 'fake-token']);
    Http::fake(['*' => Http::response([], 200)]);

    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::settings.import')
        ->call('import', 'export.zip', base64_encode(exportZip(['tracking-prod-records-v2.csv' => recordsCsv()])->getContent()))
        ->assertHasNoErrors();

    Http::assertSent(fn ($request) => str_contains($request->url(), 'themoviedb.org'));
});

it('saves a per-user tmdb token', function () {
    Http::fake(['*/authentication*' => Http::response(['success' => true], 200)]);
    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::settings.token')
        ->set('tmdbToken', 'a-fake-tmdb-read-access-token')
        ->call('saveToken')
        ->assertHasNoErrors();

    expect($user->fresh()->tmdb_token)->toBe('a-fake-tmdb-read-access-token');
});

it('syncs using the per-user token when no config token is set', function () {
    config(['services.tmdb.token' => null]);
    Http::fake(['*' => Http::response([], 200)]);

    $user = User::factory()->create();
    $user->tmdb_token = 'a-fake-tmdb-read-access-token';
    $user->save();

    Livewire::actingAs($user)->test('pages::settings.import')
        ->call('import', 'export.zip', base64_encode(exportZip(['tracking-prod-records-v2.csv' => recordsCsv()])->getContent()))
        ->assertHasNoErrors();

    Http::assertSent(fn ($request) => str_contains($request->url(), 'themoviedb.org'));
});

it('rejects a zip without the records file', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::settings.import')
        ->call('import', 'export.zip', base64_encode(exportZip(['random.csv' => "a,b\n1,2\n"])->getContent()))
        ->assertHasErrors('archive');

    expect(Show::count())->toBe(0);
});

it('imports the extension json zip from the import page', function () {
    config(['services.tmdb.token' => 'fake']);
    Http::fake(['*' => Http::response([], 200)]);
    $user = User::factory()->create();

    $zip = exportZip([
        'tvtime-series-2026.json' => json_encode([[
            'id' => ['tvdb' => 77], 'title' => 'X',
            'seasons' => [['number' => 1, 'episodes' => [
                ['number' => 1, 'is_watched' => true, 'watched_at' => '2024-01-01T00:00:00Z'],
            ]]],
        ]]),
        'tvtime-movies-2026.json' => json_encode([]),
    ]);

    Livewire::actingAs($user)->test('pages::settings.import')
        ->call('importExtension', 'export.zip', base64_encode($zip->getContent()))
        ->assertHasNoErrors();

    expect(Show::where('tvdb_id', 77)->exists())->toBeTrue()
        ->and(WatchedEpisode::where('user_id', $user->id)->count())->toBe(1);
});

it('keeps the imported data when TMDB is unreachable during the sync', function (string $method, array $files) {
    Http::fake(['*' => Http::failedConnection()]);
    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::settings.import')
        ->call($method, 'export.zip', base64_encode(exportZip($files)->getContent()))
        ->assertHasNoErrors();

    expect(WatchedEpisode::where('user_id', $user->id)->count())->toBe(1);
})->with([
    'tv time zip' => fn (): array => ['import', ['tracking-prod-records-v2.csv' => recordsCsv()]],
    'extension zip' => fn (): array => ['importExtension', ['tvtime-series-2026.json' => json_encode([[
        'id' => ['tvdb' => 77], 'title' => 'X',
        'seasons' => [['number' => 1, 'episodes' => [['number' => 1, 'is_watched' => true]]]],
    ]])]],
]);

<?php

declare(strict_types=1);

use App\Models\Movie;
use App\Models\Show;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('resyncs the library from TMDB and populates providers', function () {
    config(['services.tmdb.token' => 'fake-token']);
    Http::fake([
        '*/tv/500/season/*' => Http::response(['episodes' => [['id' => 1, 'episode_number' => 1, 'name' => 'Ep']]]),
        '*/tv/500/watch/providers*' => Http::response(['results' => ['IT' => [
            'flatrate' => [['provider_name' => 'Netflix', 'logo_path' => '/n.jpg']],
        ]]]),
        '*/tv/500*' => Http::response(['id' => 500, 'name' => 'Synced', 'overview' => 'Trama', 'seasons' => [['season_number' => 1]]]),
        '*/movie/600/watch/providers*' => Http::response(['results' => ['IT' => [
            'flatrate' => [['provider_name' => 'Prime Video', 'logo_path' => '/p.jpg']],
        ]]]),
        '*/movie/600*' => Http::response(['id' => 600, 'title' => 'SyncedMovie', 'overview' => 'TramaFilm']),
        '*' => Http::response([]),
    ]);

    $user = User::factory()->create();
    $show = Show::factory()->create(['tmdb_id' => 500, 'overview' => null]);
    $movie = Movie::factory()->create(['tmdb_id' => 600, 'overview' => null]);

    Livewire::actingAs($user)->test('pages::settings.resync')->call('resync');

    expect($show->fresh()->overview)->toBe('Trama')
        ->and($show->fresh()->providers['flatrate'][0]['name'])->toBe('Netflix')
        ->and($movie->fresh()->providers['flatrate'][0]['name'])->toBe('Prime Video');
});

it('refreshes cached providers on resync and keeps going past titles missing on TMDB', function () {
    config(['services.tmdb.token' => 'fake-token']);
    Http::fake([
        '*/movie/404/watch/providers*' => Http::response(['status_message' => 'Not found'], 404),
        '*/watch/providers*' => Http::response(['results' => ['IT' => [
            'flatrate' => [['provider_name' => 'Netflix', 'logo_path' => null]],
        ]]]),
        '*' => Http::response(['status_message' => 'Not found'], 404),
    ]);

    $user = User::factory()->create();
    $cached = ['link' => null, 'flatrate' => [['name' => 'Old', 'logo_path' => null]]];
    $gone = Movie::factory()->create(['tmdb_id' => 404, 'providers' => $cached, 'providers_synced_at' => now()]);
    $movie = Movie::factory()->create(['tmdb_id' => 600, 'providers' => $cached, 'providers_synced_at' => now()]);
    $untracked = Movie::factory()->create(['tmdb_id' => null, 'providers' => $cached]);

    Livewire::actingAs($user)->test('pages::settings.resync')->call('resync');

    expect($movie->fresh()->providers['flatrate'][0]['name'])->toBe('Netflix')
        ->and($gone->fresh()->providers)->toBe(['link' => null, 'flatrate' => []])
        ->and($untracked->fresh()->providers)->toBe($cached);
});

it('does nothing on resync without a TMDB token', function () {
    $user = User::factory()->withoutTmdbToken()->create();

    Livewire::actingAs($user)->test('pages::settings.resync')
        ->call('resync')
        ->assertHasNoErrors();
});

it('warns and keeps the library untouched when TMDB is unreachable', function () {
    Http::fake(['*' => Http::failedConnection()]);
    $providers = ['link' => null, 'flatrate' => [['name' => 'Netflix', 'logo_path' => null]]];
    $show = Show::factory()->create(['tmdb_id' => 500, 'name' => 'House', 'providers' => $providers]);

    Livewire::actingAs(User::factory()->create())->test('pages::settings.resync')
        ->call('resync')
        ->assertDispatched('toast-show', fn (string $name, array $params): bool => str_contains((string) json_encode($params, JSON_UNESCAPED_UNICODE), 'TMDB non è raggiungibile'));

    expect($show->fresh()->name)->toBe('House')
        ->and($show->fresh()->providers)->toEqual($providers);
});

it('warns and keeps saved providers when the connection drops halfway', function (string $failing) {
    Http::fake([$failing => Http::failedConnection()] + [
        '*/tv/500/season/*' => Http::response(['episodes' => [['id' => 1, 'episode_number' => 1, 'name' => 'Ep', 'overview' => 'Trama']]]),
        '*/tv/500*' => Http::response(['id' => 500, 'name' => 'House', 'overview' => 'Trama', 'seasons' => [['season_number' => 1]]]),
        '*' => Http::response([]),
    ]);
    $providers = ['link' => null, 'flatrate' => [['name' => 'Netflix', 'logo_path' => null]]];
    $show = Show::factory()->create(['tmdb_id' => 500, 'providers' => $providers]);

    Livewire::actingAs(User::factory()->create())->test('pages::settings.resync')
        ->call('resync')
        ->assertDispatched('toast-show', fn (string $name, array $params): bool => str_contains((string) json_encode($params, JSON_UNESCAPED_UNICODE), 'TMDB non è raggiungibile'));

    expect($show->fresh()->providers)->toEqual($providers);
})->with([
    'during episodes' => '*/tv/500/season/*',
    'during providers' => '*/tv/500/watch/providers*',
]);

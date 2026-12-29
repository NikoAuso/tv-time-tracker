<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Utente il cui token è stato cifrato con una chiave che non c'è più.
 */
function userWithLostKey(): User
{
    $user = User::factory()->create();
    $otherKey = new Encrypter(random_bytes(32), 'AES-256-CBC');
    DB::table('users')->where('id', $user->id)
        ->update(['tmdb_token' => $otherKey->encryptString('old-token')]);

    return $user->fresh();
}

it('asks for the token again instead of failing when it cannot be decrypted', function () {
    $user = userWithLostKey();

    $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('token.edit'));
    $this->actingAs($user)->get(route('token.edit'))->assertOk();
});

it('saves a new token over one that cannot be decrypted', function () {
    Http::fake(['*/authentication*' => Http::response(['success' => true], 200)]);
    $user = userWithLostKey();

    Livewire::actingAs($user)->test('pages::settings.token')
        ->set('tmdbToken', str_repeat('b', 40))
        ->call('saveToken')
        ->assertHasNoErrors();

    expect($user->fresh()->tmdb_token)->toBe(str_repeat('b', 40));
});

it('still reads tokens saved by the previous versions', function () {
    $user = User::factory()->create();
    // Stesso formato del cast `encrypted` usato fino alla 1.2.1.
    DB::table('users')->where('id', $user->id)
        ->update(['tmdb_token' => Crypt::encrypt('released-token', false)]);

    expect($user->fresh()->tmdb_token)->toBe('released-token');
});

it('never stores the token in clear text', function () {
    $user = User::factory()->create(['tmdb_token' => 'plain-token']);

    expect(DB::table('users')->where('id', $user->id)->value('tmdb_token'))->not->toContain('plain-token');
});

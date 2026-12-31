<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\Show;
use App\Models\UserMovie;
use App\Models\UserShow;
use App\Support\Payload;

/**
 * Aggiunge alla libreria dell'utente una serie o un film trovato su TMDB,
 * scaricandone i dati (per le serie anche l'elenco episodi).
 */
class TmdbLibrary
{
    public function __construct(private readonly Tmdb $tmdb) {}

    public function addShow(int $tmdbId, ?int $userId = null): ?Show
    {
        $data = $this->tmdb->getShow($tmdbId);
        if ($data === null) {
            return null;
        }

        // Prima di salvare: se la rete cade qui, non resta in catalogo una serie senza episodi.
        $seasons = $this->tmdb->getSeasonsEpisodes($tmdbId, Payload::ints($data['seasons'] ?? null, 'season_number'));

        $show = Show::updateOrCreate(
            ['tmdb_id' => $tmdbId],
            [
                'name' => $data['name'] ?? '',
                'poster_path' => $data['poster_path'] ?? null,
                'overview' => $data['overview'] ?? null,
                'first_air_date' => ($data['first_air_date'] ?? '') ?: null,
                'total_episodes' => $data['number_of_episodes'] ?? null,
                'status' => $data['status'] ?? null,
                'genres' => array_column(Payload::rows($data['genres'] ?? null), 'name'),
            ],
        );

        foreach ($seasons as $seasonNumber => $episodes) {
            foreach ($episodes as $episode) {
                $number = Payload::int($episode['episode_number'] ?? null);
                if ($number === null) {
                    continue;
                }

                Episode::updateOrCreate(
                    [
                        'show_id' => $show->id,
                        'season_number' => (int) $seasonNumber,
                        'episode_number' => $number,
                    ],
                    [
                        'tmdb_id' => $episode['id'] ?? null,
                        'name' => $episode['name'] ?? null,
                        'overview' => $episode['overview'] ?? null,
                        'still_path' => $episode['still_path'] ?? null,
                        'air_date' => ($episode['air_date'] ?? '') ?: null,
                        'runtime' => $episode['runtime'] ?? null,
                    ],
                );
            }
        }

        (new WatchProviders($this->tmdb))->forShow($show);

        if ($userId !== null) {
            UserShow::firstOrCreate(['user_id' => $userId, 'show_id' => $show->id], ['status' => 'watchlist']);
        }

        return $show;
    }

    public function addMovie(int $tmdbId, ?int $userId = null): ?Movie
    {
        $data = $this->tmdb->getMovie($tmdbId);
        if ($data === null) {
            return null;
        }

        $movie = Movie::updateOrCreate(
            ['tmdb_id' => $tmdbId],
            [
                'title' => $data['title'] ?? '',
                'poster_path' => $data['poster_path'] ?? null,
                'overview' => $data['overview'] ?? null,
                'release_date' => ($data['release_date'] ?? '') ?: null,
                'runtime' => $data['runtime'] ?? null,
                'genres' => array_column(Payload::rows($data['genres'] ?? null), 'name'),
            ],
        );

        (new WatchProviders($this->tmdb))->forMovie($movie);

        if ($userId !== null) {
            UserMovie::firstOrCreate(['user_id' => $userId, 'movie_id' => $movie->id], ['status' => 'watchlist']);
        }

        return $movie;
    }
}

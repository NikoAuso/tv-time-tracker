<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\InvalidBackupException;
use App\Models\Episode;
use App\Models\Movie;
use App\Models\Show;
use App\Models\UserList;
use App\Models\UserMovie;
use App\Models\UserShow;
use App\Models\WatchedEpisode;
use App\Support\Payload;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

class UserData
{
    public const APP = 'tv-time-tracker';

    public const VERSION = 1;

    /**
     * Esporta tutti i dati dell'utente in una struttura JSON-friendly.
     *
     * @return array<string, mixed>
     */
    public static function export(int $userId): array
    {
        /** @var Collection<int, Collection<int, stdClass>> $watchedByShow */
        $watchedByShow = DB::table('watched_episodes')
            ->join('episodes', 'episodes.id', '=', 'watched_episodes.episode_id')
            ->where('watched_episodes.user_id', $userId)
            ->select(
                'episodes.show_id',
                'episodes.season_number',
                'episodes.episode_number',
                'episodes.tmdb_id',
                'episodes.name',
                'episodes.runtime',
                'episodes.air_date',
                'watched_episodes.watched_at',
            )
            ->orderBy('episodes.season_number')
            ->orderBy('episodes.episode_number')
            ->get()
            ->groupBy('show_id');

        $shows = UserShow::where('user_id', $userId)->with('show')->get()->map(fn (UserShow $us) => [
            'tmdb_id' => $us->show->tmdb_id,
            'name' => $us->show->name,
            'poster_path' => $us->show->poster_path,
            'first_air_date' => $us->show->first_air_date?->toDateString(),
            'total_episodes' => $us->show->total_episodes,
            'air_status' => $us->show->status,
            'genres' => $us->show->genres,
            'status' => $us->status,
            'is_favorite' => $us->is_favorite,
            'rating' => $us->rating,
            'followed_at' => $us->followed_at?->toIso8601String(),
            'watched_episodes' => $watchedByShow->get($us->show_id)?->map(fn (stdClass $e) => [
                'season' => Payload::int($e->season_number),
                'episode' => Payload::int($e->episode_number),
                'tmdb_id' => $e->tmdb_id,
                'name' => $e->name,
                'runtime' => $e->runtime,
                'air_date' => $e->air_date,
                'watched_at' => $e->watched_at,
            ])->values()->all() ?? [],
        ])->values()->all();

        $movies = UserMovie::where('user_id', $userId)->with('movie')->get()->map(fn (UserMovie $um) => [
            'tmdb_id' => $um->movie->tmdb_id,
            'title' => $um->movie->title,
            'poster_path' => $um->movie->poster_path,
            'release_date' => $um->movie->release_date?->toDateString(),
            'runtime' => $um->movie->runtime,
            'genres' => $um->movie->genres,
            'status' => $um->status,
            'is_favorite' => $um->is_favorite,
            'rating' => $um->rating,
            'rewatch_count' => $um->rewatch_count,
            'watched_at' => $um->watched_at?->toIso8601String(),
        ])->values()->all();

        $lists = UserList::where('user_id', $userId)->with('shows', 'movies')->get()->map(fn (UserList $l) => [
            'name' => $l->name,
            'shows' => $l->shows->pluck('tmdb_id')->filter()->values()->all(),
            'movies' => $l->movies->pluck('tmdb_id')->filter()->values()->all(),
        ])->values()->all();

        return [
            'app' => self::APP,
            'version' => self::VERSION,
            'shows' => $shows,
            'movies' => $movies,
            'lists' => $lists,
        ];
    }

    /**
     * Importa (merge, mai duplicati) i dati di un export TvTimeTracker.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidBackupException se un campo manca o ha il tipo sbagliato: non viene salvato nulla.
     */
    public static function import(int $userId, array $data): void
    {
        DB::transaction(function () use ($userId, $data) {
            $showByTmdb = [];
            $movieByTmdb = [];

            foreach (self::rows($data, 'shows') as $s) {
                $show = self::resolveShow($s);
                $tmdbId = self::int($s, 'tmdb_id');
                if ($tmdbId !== null) {
                    $showByTmdb[$tmdbId] = $show->id;
                }

                UserShow::updateOrCreate(
                    ['user_id' => $userId, 'show_id' => $show->id],
                    self::withoutNulls([
                        'status' => self::oneOf($s['status'] ?? null, ['following', 'watchlist', 'archived'], 'watchlist'),
                        'is_favorite' => (bool) ($s['is_favorite'] ?? false),
                        'rating' => self::clampRating($s['rating'] ?? null),
                        'followed_at' => self::date($s, 'followed_at'),
                    ]),
                );

                foreach (self::rows($s, 'watched_episodes') as $e) {
                    // Episode appartiene a uno Show condiviso: solo firstOrCreate, mai overwrite.
                    $episode = Episode::firstOrCreate(
                        [
                            'show_id' => $show->id,
                            'season_number' => self::int($e, 'season') ?? throw self::invalid('season'),
                            'episode_number' => self::int($e, 'episode') ?? throw self::invalid('episode'),
                        ],
                        self::withoutNulls([
                            'tmdb_id' => self::int($e, 'tmdb_id'),
                            'name' => self::string($e, 'name'),
                            'runtime' => self::int($e, 'runtime'),
                            'air_date' => self::date($e, 'air_date'),
                        ]),
                    );

                    WatchedEpisode::firstOrCreate(
                        ['user_id' => $userId, 'episode_id' => $episode->id],
                        ['watched_at' => self::date($e, 'watched_at') ?? now()],
                    );
                }
            }

            foreach (self::rows($data, 'movies') as $m) {
                $movie = self::resolveMovie($m);
                $tmdbId = self::int($m, 'tmdb_id');
                if ($tmdbId !== null) {
                    $movieByTmdb[$tmdbId] = $movie->id;
                }

                UserMovie::updateOrCreate(
                    ['user_id' => $userId, 'movie_id' => $movie->id],
                    self::withoutNulls([
                        'status' => self::oneOf($m['status'] ?? null, ['watched', 'watchlist'], 'watchlist'),
                        'is_favorite' => (bool) ($m['is_favorite'] ?? false),
                        'rating' => self::clampRating($m['rating'] ?? null),
                        'rewatch_count' => max(0, self::int($m, 'rewatch_count') ?? 0),
                        'watched_at' => self::date($m, 'watched_at'),
                    ]),
                );
            }

            foreach (self::rows($data, 'lists') as $l) {
                $list = UserList::firstOrCreate([
                    'user_id' => $userId,
                    'name' => self::string($l, 'name') ?? throw self::invalid('name'),
                ]);

                $showIds = collect(self::ids($l, 'shows'))->map(fn (int $t) => $showByTmdb[$t] ?? Show::where('tmdb_id', $t)->value('id'))->filter()->all();
                $movieIds = collect(self::ids($l, 'movies'))->map(fn (int $t) => $movieByTmdb[$t] ?? Movie::where('tmdb_id', $t)->value('id'))->filter()->all();

                $list->shows()->syncWithoutDetaching($showIds);
                $list->movies()->syncWithoutDetaching($movieIds);
            }
        });
    }

    /**
     * Cancella tutti i dati dell'utente (serie, film, episodi visti, liste), per
     * ripartire da un ambiente pulito. Il catalogo condiviso (Show/Movie/Episode)
     * resta: non è per-utente e viene ripopolato/arricchito al prossimo import.
     */
    public static function wipe(int $userId): void
    {
        DB::transaction(function () use ($userId) {
            WatchedEpisode::where('user_id', $userId)->delete();
            UserShow::where('user_id', $userId)->delete();
            UserMovie::where('user_id', $userId)->delete();
            UserList::where('user_id', $userId)->delete(); // list_items via cascadeOnDelete
        });
    }

    /**
     * @param  array<string, mixed>  $s
     */
    private static function resolveShow(array $s): Show
    {
        $attrs = self::withoutNulls([
            'name' => self::string($s, 'name') ?? '',
            'poster_path' => self::string($s, 'poster_path'),
            'first_air_date' => self::date($s, 'first_air_date'),
            'total_episodes' => self::int($s, 'total_episodes'),
            'status' => self::string($s, 'air_status'),
            'genres' => self::strings($s, 'genres'),
        ]);

        // Show è un record di catalogo condiviso fra gli utenti: firstOrCreate, mai
        // overwrite, così un import non può alterare i dati visti dagli altri.
        $tmdbId = self::int($s, 'tmdb_id');
        if ($tmdbId) {
            return Show::firstOrCreate(['tmdb_id' => $tmdbId], $attrs);
        }

        return Show::firstOrCreate(['name' => $attrs['name']], $attrs);
    }

    /**
     * @param  array<string, mixed>  $m
     */
    private static function resolveMovie(array $m): Movie
    {
        $attrs = self::withoutNulls([
            'title' => self::string($m, 'title') ?? '',
            'poster_path' => self::string($m, 'poster_path'),
            'release_date' => self::date($m, 'release_date'),
            'runtime' => self::int($m, 'runtime'),
            'genres' => self::strings($m, 'genres'),
        ]);

        // Movie è un record di catalogo condiviso: firstOrCreate, mai overwrite.
        $tmdbId = self::int($m, 'tmdb_id');
        if ($tmdbId) {
            return Movie::firstOrCreate(['tmdb_id' => $tmdbId], $attrs);
        }

        return Movie::firstOrCreate(['title' => $attrs['title']], $attrs);
    }

    /**
     * Restituisce $value se è tra quelli ammessi, altrimenti $default.
     *
     * @param  list<string>  $allowed
     */
    private static function oneOf(mixed $value, array $allowed, string $default): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $default;
    }

    private static function clampRating(mixed $rating): ?int
    {
        if (! is_numeric($rating)) {
            return null;
        }

        $r = (int) $rating;

        return $r >= 1 && $r <= 5 ? $r : null;
    }

    /**
     * @param  array<string, mixed>  $attrs
     * @return array<string, mixed>
     */
    private static function withoutNulls(array $attrs): array
    {
        return array_filter($attrs, fn ($v) => $v !== null);
    }

    /**
     * Righe della lista $key: assente vale vuota, di tipo sbagliato rende il backup non valido.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private static function rows(array $data, string $key): array
    {
        $value = $data[$key] ?? [];
        $rows = Payload::rows($value);

        return is_array($value) && count($rows) === count($value) ? $rows : throw self::invalid($key);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<int>
     */
    private static function ids(array $row, string $key): array
    {
        $value = $row[$key] ?? [];
        if (! is_array($value)) {
            throw self::invalid($key);
        }

        return array_values(array_map(fn (mixed $id): int => Payload::int($id) ?? throw self::invalid($key), $value));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function int(array $row, string $key): ?int
    {
        return isset($row[$key]) ? Payload::int($row[$key]) ?? throw self::invalid($key) : null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function string(array $row, string $key): ?string
    {
        return isset($row[$key]) ? Payload::string($row[$key]) ?? throw self::invalid($key) : null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function date(array $row, string $key): ?string
    {
        $value = self::string($row, $key);
        if ($value !== null && rescue(fn () => Carbon::parse($value), null, report: false) === null) {
            throw self::invalid($key);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>|null
     */
    private static function strings(array $row, string $key): ?array
    {
        if (! isset($row[$key])) {
            return null;
        }
        if (! is_array($row[$key])) {
            throw self::invalid($key);
        }

        return array_values(array_filter(array_map(Payload::string(...), $row[$key]), fn (?string $v): bool => $v !== null));
    }

    private static function invalid(string $key): InvalidBackupException
    {
        return new InvalidBackupException("Campo non valido nel backup: {$key}");
    }
}

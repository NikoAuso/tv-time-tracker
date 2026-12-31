<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Episode;
use App\Models\Show;
use App\Models\UserMovie;
use App\Models\UserShow;
use App\Models\WatchedEpisode;
use App\Services\MovieMatcher;
use App\Support\Payload;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Importa l'export JSON dell'estensione browser di TV Time (file
 * tvtime-series-*.json e tvtime-movies-*.json). Le serie combaciano col DB
 * per tvdb_id (stessa chiave dell'import CSV); i film risolvono il tmdb_id
 * dall'imdb_id per un match esatto. Merge idempotente: mai duplicati, i campi
 * mancanti vengono completati senza sovrascrivere con null.
 */
class ImportTvTimeJson extends Command
{
    protected $signature = 'import:tvtime-json {path : Cartella con i JSON dell\'estensione} {--user= : ID utente destinazione}';

    protected $description = 'Importa i dati dall\'export JSON dell\'estensione browser di TV Time';

    public function handle(): int
    {
        $userId = (int) $this->option('user');
        $dir = rtrim($this->argument('path'), '/');

        $seriesFile = collect(glob($dir.'/*series*.json') ?: [])->first();
        $moviesFile = collect(glob($dir.'/*movies*.json') ?: [])->first();

        if (! $seriesFile && ! $moviesFile) {
            $this->error('Nessun file *series*.json o *movies*.json in: '.$dir);

            return self::FAILURE;
        }

        DB::transaction(function () use ($seriesFile, $moviesFile, $userId) {
            if ($seriesFile) {
                $this->importSeries($this->readJson($seriesFile), $userId);
            }
            if ($moviesFile) {
                $this->importMovies($this->readJson($moviesFile), $userId);
            }
        });

        $this->info('Import JSON completato.');

        return self::SUCCESS;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readJson(string $file): array
    {
        return Payload::rows(json_decode((string) file_get_contents($file), true));
    }

    /**
     * @param  array<int, array<string, mixed>>  $series
     */
    private function importSeries(array $series, int $userId): void
    {
        foreach ($series as $s) {
            $tvdb = Payload::int(data_get($s, 'id.tvdb'));
            if (! $tvdb) {
                continue;
            }

            $show = Show::firstOrCreate(['tvdb_id' => $tvdb], ['name' => (string) Payload::string($s['title'] ?? null)]);

            $hasWatched = false;
            foreach (Payload::rows($s['seasons'] ?? null) as $season) {
                foreach (Payload::rows($season['episodes'] ?? null) as $ep) {
                    if (! ($ep['is_watched'] ?? false) && empty($ep['watched_at'])) {
                        continue;
                    }
                    $hasWatched = true;

                    $episode = Episode::firstOrCreate(
                        [
                            'show_id' => $show->id,
                            'season_number' => Payload::int($season['number'] ?? null) ?? 0,
                            'episode_number' => Payload::int($ep['number'] ?? null) ?? 0,
                        ],
                        $this->present(['name' => Payload::string($ep['name'] ?? null)]),
                    );

                    WatchedEpisode::firstOrCreate(
                        ['user_id' => $userId, 'episode_id' => $episode->id],
                        ['watched_at' => $this->date(Payload::string($ep['watched_at'] ?? null))],
                    );
                }
            }

            UserShow::updateOrCreate(
                ['user_id' => $userId, 'show_id' => $show->id],
                $this->present([
                    'status' => $hasWatched ? 'following' : 'watchlist',
                    'is_favorite' => (bool) ($s['is_favorite'] ?? false),
                    'followed_at' => $this->date(Payload::string($s['created_at'] ?? null)),
                ]),
            );
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $movies
     */
    private function importMovies(array $movies, int $userId): void
    {
        $matcher = app(MovieMatcher::class);

        foreach ($movies as $m) {
            $movie = $matcher->resolve([
                'imdb_id' => Payload::string(data_get($m, 'id.imdb')),
                'title' => Payload::string($m['title'] ?? null),
                'year' => Payload::int($m['year'] ?? null),
            ]);

            UserMovie::updateOrCreate(
                ['user_id' => $userId, 'movie_id' => $movie->id],
                $this->present([
                    'status' => 'watched',
                    'watched_at' => $this->date(Payload::string($m['watched_at'] ?? null)),
                    'rewatch_count' => Payload::int($m['rewatch_count'] ?? null) ?? 0,
                    'is_favorite' => (bool) ($m['is_favorite'] ?? false),
                ]),
            );
        }
    }

    /**
     * Rimuove i valori null così l'updateOrCreate non sovrascrive campi già
     * valorizzati con un null (merge arricchente).
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function present(array $values): array
    {
        return array_filter($values, fn ($v) => $v !== null);
    }

    private function date(?string $iso): ?Carbon
    {
        return $iso ? rescue(fn () => Carbon::parse($iso), null, report: false) : null;
    }
}

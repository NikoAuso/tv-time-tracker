<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Payload;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class Tmdb
{
    private const BASE = 'https://api.themoviedb.org/3';

    private const LANGUAGE = 'it-IT';

    public function __construct(private readonly ?string $token = null) {}

    private function client(?PendingRequest $request = null): PendingRequest
    {
        return ($request ?? Http::createPendingRequest())->baseUrl(self::BASE)
            ->withToken($this->token ?? (string) Payload::string(config('services.tmdb.token')))
            ->withQueryParameters(['language' => self::LANGUAGE])
            ->acceptJson()
            // Ritenta solo errori transitori; 404 & co. tornano come risposta (gestita con ok()), senza eccezione.
            ->retry(2, 200, fn (Throwable $e): bool => $e instanceof ConnectionException
                || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)), throw: false);
    }

    /** True se il token è accettato da TMDB (200 su /authentication; 401/errore/offline = non valido). */
    public function valid(): bool
    {
        try {
            return $this->client()->get('/authentication')->successful();
        } catch (Throwable) {
            return false;  // connessione ko -> non valido
        }
    }

    /**
     * Risolve un ID TheTVDB nel corrispondente record serie TMDB.
     *
     * @return array<string, mixed>|null
     */
    public function findByTvdbId(int $tvdbId): ?array
    {
        $response = $this->client()->get("/find/{$tvdbId}", ['external_source' => 'tvdb_id']);

        return $response->ok() ? (Payload::row($response->json('tv_results.0')) ?: null) : null;
    }

    /**
     * Risolve un film TMDB da un id IMDB (es. "tt0163025"), match esatto.
     *
     * @return array<string, mixed>|null
     */
    public function findByImdbId(string $imdbId): ?array
    {
        $response = $this->client()->get("/find/{$imdbId}", ['external_source' => 'imdb_id']);

        return $response->ok() ? (Payload::row($response->json('movie_results.0')) ?: null) : null;
    }

    /**
     * Dettaglio serie TMDB (include number_of_episodes, status, seasons).
     *
     * @return array<string, mixed>|null
     */
    public function getShow(int $tmdbId): ?array
    {
        $response = $this->client()->get("/tv/{$tmdbId}");

        if (! $response->ok()) {
            return null;
        }

        return $this->fillFromEnglish("/tv/{$tmdbId}", Payload::row($response->json()), ['name', 'overview']);
    }

    /**
     * Episodi delle stagioni indicate, scaricate in parallelo. I campi testuali
     * senza traduzione italiana (tipicamente titolo e trama dell'episodio)
     * vengono presi in inglese.
     *
     * @param  array<int, int>  $seasonNumbers
     * @return array<int, array<int, array<string, mixed>>> season_number => episodi
     */
    public function getSeasonsEpisodes(int $tmdbId, array $seasonNumbers): array
    {
        $paths = collect($seasonNumbers)->mapWithKeys(fn (int $n): array => [$n => "/tv/{$tmdbId}/season/{$n}"])->all();

        $seasons = array_map(fn (?array $json): array => Payload::rows($json['episodes'] ?? null), $this->getMany($paths));

        $missing = array_filter($seasons, fn (array $episodes): bool => collect($episodes)->contains(
            fn (array $e): bool => $this->blankField($e, 'name') || $this->blankField($e, 'overview'),
        ));
        $english = $this->getMany(array_intersect_key($paths, $missing), ['language' => 'en-US']);

        foreach ($english as $n => $json) {
            $enByNumber = collect(Payload::rows($json['episodes'] ?? null))->keyBy(fn (array $e): int => Payload::int($e['episode_number'] ?? null) ?? 0);

            $seasons[$n] = collect($seasons[$n])->map(function (array $e) use ($enByNumber): array {
                $enEp = $enByNumber->get(Payload::int($e['episode_number'] ?? null) ?? 0);
                if ($enEp === null) {
                    return $e;
                }
                foreach (['name', 'overview'] as $field) {
                    if ($this->blankField($e, $field) && ! $this->blankField($enEp, $field)) {
                        $e[$field] = $enEp[$field];
                    }
                }

                return $e;
            })->all();
        }

        return $seasons;
    }

    /**
     * GET in parallelo, a blocchi per restare sotto il rate limit TMDB.
     *
     * @param  array<int, string>  $paths
     * @param  array<string, string>  $query
     * @return array<int, array<string, mixed>|null> stessa chiave di $paths, null se TMDB risponde con un errore
     *
     * @throws ConnectionException se la rete cade: un dato mancante non va scambiato per vuoto.
     */
    private function getMany(array $paths, array $query = []): array
    {
        $results = [];

        foreach (array_chunk($paths, 10, preserve_keys: true) as $chunk) {
            $responses = Http::pool(fn (Pool $pool): array => array_map(
                fn (int $key): mixed => $this->client($pool->as((string) $key))->get($chunk[$key], $query),
                array_keys($chunk),
            ));

            foreach (array_keys($chunk) as $key) {
                $response = $responses[$key] ?? null;
                if ($response instanceof ConnectionException) {
                    throw $response;
                }
                $results[$key] = $response instanceof Response && $response->ok() ? Payload::row($response->json()) : null;
            }
        }

        return $results;
    }

    /**
     * Riempie i campi testuali vuoti (traduzione italiana assente) con la
     * versione inglese, con una sola chiamata extra solo quando serve.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function fillFromEnglish(string $path, array $data, array $fields): array
    {
        $missing = array_values(array_filter($fields, fn (string $f): bool => $this->blankField($data, $f)));
        if ($missing === []) {
            return $data;
        }

        $en = $this->client()->get($path, ['language' => 'en-US']);
        if (! $en->ok()) {
            return $data;
        }
        $enData = Payload::row($en->json());

        foreach ($missing as $field) {
            if (! $this->blankField($enData, $field)) {
                $data[$field] = $enData[$field];
            }
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function blankField(array $data, string $field): bool
    {
        return trim((string) Payload::string($data[$field] ?? null)) === '';
    }

    /**
     * Cerca un film per titolo. Preferisce i risultati il cui titolo (o titolo
     * originale) coincide con la query, così un omonimo oscuro con l'anno più
     * vicino non scavalca il film giusto; tra i candidati sceglie l'anno più
     * vicino, perché le date importate da TV Time sono spesso sfasate di 1-2
     * anni. Senza corrispondenza esatta ripiega sull'ordine di rilevanza TMDB.
     *
     * @return array<string, mixed>|null
     */
    public function searchMovie(string $title, ?int $year = null): ?array
    {
        $results = $this->searchMovies($title);

        if ($results === []) {
            return null;
        }

        $normalize = fn (string $value): string => (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($value));
        $query = $normalize($title);

        $exact = array_values(array_filter($results, fn (array $r): bool => $normalize((string) Payload::string($r['title'] ?? null)) === $query
            || $normalize((string) Payload::string($r['original_title'] ?? null)) === $query));

        // Senza match di titolo e senza anno, l'ordine di rilevanza TMDB è la scelta migliore.
        if ($exact === [] && $year === null) {
            return $results[0];
        }

        $pool = $exact !== [] ? $exact : $results;

        if ($year === null) {
            return $pool[0];
        }

        usort($pool, function (array $a, array $b) use ($year): int {
            $ya = (int) substr((string) Payload::string($a['release_date'] ?? null), 0, 4);
            $yb = (int) substr((string) Payload::string($b['release_date'] ?? null), 0, 4);

            return abs($ya - $year) <=> abs($yb - $year);
        });

        return $pool[0];
    }

    /**
     * Cerca serie per titolo (tutti i risultati).
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchShows(string $query): array
    {
        $response = $this->client()->get('/search/tv', ['query' => $query]);

        return $response->ok() ? Payload::rows($response->json('results')) : [];
    }

    /**
     * Cerca film per titolo (tutti i risultati).
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchMovies(string $query): array
    {
        $response = $this->client()->get('/search/movie', ['query' => $query]);

        return $response->ok() ? Payload::rows($response->json('results')) : [];
    }

    /**
     * Dettaglio film TMDB (include runtime).
     *
     * @return array<string, mixed>|null
     */
    public function getMovie(int $tmdbId): ?array
    {
        $response = $this->client()->get("/movie/{$tmdbId}");

        if (! $response->ok()) {
            return null;
        }

        return $this->fillFromEnglish("/movie/{$tmdbId}", Payload::row($response->json()), ['title', 'overview']);
    }

    /**
     * Piattaforme streaming (flatrate) per la regione e link JustWatch.
     *
     * @return array{link: string|null, flatrate: array<int, array{name: string, logo_path: string|null}>}
     */
    public function movieProviders(int $tmdbId, string $region = 'IT'): array
    {
        return $this->providers('movie', $tmdbId, $region);
    }

    /**
     * @return array{link: string|null, flatrate: array<int, array{name: string, logo_path: string|null}>}
     */
    public function showProviders(int $tmdbId, string $region = 'IT'): array
    {
        return $this->providers('tv', $tmdbId, $region);
    }

    /**
     * URL YouTube del trailer del film, con fallback su lingua e tipo di video.
     */
    public function movieTrailer(int $tmdbId): ?string
    {
        return $this->trailer('movie', $tmdbId);
    }

    public function showTrailer(int $tmdbId): ?string
    {
        return $this->trailer('tv', $tmdbId);
    }

    /**
     * @param  'movie'|'tv'  $type
     * @return array{link: string|null, flatrate: array<int, array{name: string, logo_path: string|null}>}
     */
    private function providers(string $type, int $tmdbId, string $region): array
    {
        $response = $this->client()->get("/{$type}/{$tmdbId}/watch/providers");

        return $this->parseProviders($response->ok() ? Payload::row($response->json("results.{$region}")) : []);
    }

    /**
     * Piattaforme di più titoli, scaricate in parallelo.
     *
     * @param  'movie'|'tv'  $type
     * @param  array<int, int>  $tmdbIds
     * @return array<int, array{link: string|null, flatrate: array<int, array{name: string, logo_path: string|null}>}> stessa chiave di $tmdbIds
     */
    public function manyProviders(string $type, array $tmdbIds, string $region = 'IT'): array
    {
        $providers = [];

        // Un blocco alla volta: ogni risposta contiene tutte le regioni, tenerle tutte in memoria pesa on-device.
        foreach (array_chunk($tmdbIds, 10, preserve_keys: true) as $chunk) {
            $paths = array_map(fn (int $id): string => "/{$type}/{$id}/watch/providers", $chunk);

            foreach ($this->getMany($paths) as $key => $json) {
                $providers[$key] = $this->parseProviders(Payload::row(data_get($json, "results.{$region}")));
            }
        }

        return $providers;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{link: string|null, flatrate: array<int, array{name: string, logo_path: string|null}>}
     */
    private function parseProviders(array $data): array
    {
        return [
            'link' => Payload::string($data['link'] ?? null),
            'flatrate' => array_map(fn (array $p): array => [
                'name' => (string) Payload::string($p['provider_name'] ?? null),
                'logo_path' => Payload::string($p['logo_path'] ?? null),
            ], Payload::rows($data['flatrate'] ?? null)),
        ];
    }

    /**
     * @param  'movie'|'tv'  $type
     */
    private function trailer(string $type, int $tmdbId): ?string
    {
        foreach (['it-IT', 'en-US'] as $language) {
            $response = $this->client()->get("/{$type}/{$tmdbId}/videos", ['language' => $language]);
            $videos = collect($response->ok() ? Payload::rows($response->json('results')) : [])
                ->where('site', 'YouTube');

            $trailer = $videos->firstWhere('type', 'Trailer') ?? $videos->first();

            $key = Payload::string($trailer['key'] ?? null);

            if ($key !== null) {
                return 'https://www.youtube.com/watch?v='.$key;
            }
        }

        return null;
    }

    /**
     * Serie di tendenza della settimana.
     *
     * @return array<int, array<string, mixed>>
     */
    public function trendingShows(): array
    {
        $response = $this->client()->get('/trending/tv/week');

        return $response->ok() ? Payload::rows($response->json('results')) : [];
    }

    /**
     * Film di tendenza della settimana.
     *
     * @return array<int, array<string, mixed>>
     */
    public function trendingMovies(): array
    {
        $response = $this->client()->get('/trending/movie/week');

        return $response->ok() ? Payload::rows($response->json('results')) : [];
    }
}

<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Episode;
use App\Models\Show;
use App\Services\Tmdb;
use App\Support\Payload;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('shows:sync {--all : Risincronizza anche le serie già collegate a TMDB}')]
#[Description('Arricchisce le serie con dati TMDB: poster, elenco episodi, runtime e stato')]
class SyncShows extends Command
{
    public function handle(Tmdb $tmdb): int
    {
        if (blank(config('services.tmdb.token'))) {
            $this->error('TMDB_TOKEN mancante in .env — prendi il token v4 su themoviedb.org.');

            return self::FAILURE;
        }

        // Show con un id risolvibile su TMDB: da TV Time (tvdb_id, da risolvere) o
        // da backup JSON dell'app (tmdb_id già presente, ma senza elenco episodi).
        $query = Show::query()->where(fn ($q) => $q->whereNotNull('tvdb_id')->orWhereNotNull('tmdb_id'));
        if (! $this->option('all')) {
            // Solo quelli mai arricchiti: l'overview lo scrive la sync, quindi la
            // sua assenza distingue uno show nuovo da uno già sincronizzato.
            $query->whereNull('overview');
        }
        $shows = $query->get();

        if ($shows->isEmpty()) {
            $this->info('Nessuna serie da sincronizzare.');

            return self::SUCCESS;
        }

        $counters = ['synced' => 0, 'episodes' => 0, 'unresolved' => 0];
        $bar = $this->output->createProgressBar($shows->count());
        $bar->start();

        foreach ($shows as $show) {
            // Una transazione per serie: su SQLite evita un commit (fsync) per ogni episodio.
            DB::transaction(function () use ($tmdb, $show, &$counters): void {
                $this->syncShow($tmdb, $show, $counters);
            });
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);
        $this->table(
            ['Serie sincronizzate', 'Episodi', 'Non risolte su TMDB'],
            [[$counters['synced'], $counters['episodes'], $counters['unresolved']]],
        );

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $counters
     */
    private function syncShow(Tmdb $tmdb, Show $show, array &$counters): void
    {
        if (! $show->tmdb_id) {
            $found = $tmdb->findByTvdbId((int) $show->tvdb_id);
            if (! $found) {
                $counters['unresolved']++;

                return;
            }
            $show->tmdb_id = Payload::int($found['id'] ?? null);
        }

        $data = $tmdb->getShow((int) $show->tmdb_id);
        if (! $data) {
            $counters['unresolved']++;

            return;
        }

        // Serie concluse già scaricate: gli episodi non cambiano più, basta aggiornare i metadati.
        $settled = in_array($show->status, ['Ended', 'Canceled'], true) && $show->episodes()->exists();

        $show->fill([
            'name' => $data['name'] ?? $show->name,
            'poster_path' => $data['poster_path'] ?? $show->poster_path,
            // Fallback a '' se TMDB non ha trama: evita di riselezionare lo show a ogni run.
            'overview' => $data['overview'] ?? $show->overview ?? '',
            'first_air_date' => ($data['first_air_date'] ?? '') ?: null,
            'total_episodes' => $data['number_of_episodes'] ?? null,
            'status' => $data['status'] ?? null,
            'genres' => array_column(Payload::rows($data['genres'] ?? null), 'name'),
        ])->save();
        $counters['synced']++;

        if ($settled) {
            return;
        }

        $seasonNumbers = Payload::ints($data['seasons'] ?? null, 'season_number');

        foreach ($tmdb->getSeasonsEpisodes((int) $show->tmdb_id, $seasonNumbers) as $seasonNumber => $episodes) {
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
                $counters['episodes']++;
            }
        }
    }
}

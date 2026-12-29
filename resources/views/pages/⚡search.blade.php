<?php

use App\Models\Movie;
use App\Models\Show;
use App\Models\UserMovie;
use App\Models\UserShow;
use App\Services\Tmdb;
use App\Services\TmdbLibrary;
use Flux\Flux;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Cerca')] class extends Component {
    public string $q = '';

    public string $type = 'series';

    public string $view = 'list';

    public string $browse = '';

    private bool $offline = false;

    public function updatedQ(): void
    {
        $this->browse = '';
    }

    private function token(): string
    {
        return (string) Auth::user()->tmdb_token;
    }

    public function hasToken(): bool
    {
        return filled($this->token());
    }

    /** True se in questa richiesta TMDB non era raggiungibile. */
    public function isOffline(): bool
    {
        return $this->offline;
    }

    /**
     * Esegue una chiamata a TMDB: senza rete restituisce $default invece di far
     * fallire la pagina, e non ritenta con le chiamate successive.
     *
     * @template T
     *
     * @param  Closure(Tmdb): T  $call
     * @param  T  $default
     * @return T
     */
    private function tmdb(Closure $call, mixed $default = null): mixed
    {
        if ($this->offline || ! $this->hasToken()) {
            return $default;
        }

        try {
            return $call(new Tmdb($this->token()));
        } catch (ConnectionException) {
            $this->offline = true;

            return $default;
        }
    }

    /**
     * Risultati TMDB con flag "in libreria".
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function results(): array
    {
        $q = trim($this->q);
        if (mb_strlen($q) < 2) {
            return [];
        }

        $movies = $this->type === 'movies';

        return $this->mapItems($this->tmdb(fn (Tmdb $tmdb): array => $movies ? $tmdb->searchMovies($q) : $tmdb->searchShows($q), []), $movies);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function trendingShows(): array
    {
        return $this->mapItems($this->tmdb(fn (Tmdb $tmdb): array => $tmdb->trendingShows(), []), false);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function trendingMovies(): array
    {
        return $this->mapItems($this->tmdb(fn (Tmdb $tmdb): array => $tmdb->trendingMovies(), []), true);
    }

    /**
     * Normalizza i risultati TMDB e vi aggancia il flag "in libreria".
     *
     * @param  array<int, array<string, mixed>>  $raw
     * @return array<int, array<string, mixed>>
     */
    private function mapItems(array $raw, bool $movies): array
    {
        $inLibrary = $this->inLibrary($movies, collect($raw)->pluck('id')->all());
        $watched = $movies
            ? UserMovie::where('user_id', Auth::id())->where('status', 'watched')->whereIn('movie_id', $inLibrary->values())->pluck('movie_id')->all()
            : [];

        return collect($raw)->map(function (array $r) use ($movies, $inLibrary, $watched) {
            $localId = $inLibrary[$r['id']] ?? null;
            $date = (string) ($movies ? ($r['release_date'] ?? '') : ($r['first_air_date'] ?? ''));

            return [
                'tmdb_id' => (int) $r['id'],
                'title' => $movies ? ($r['title'] ?? '') : ($r['name'] ?? ''),
                'year' => $date !== '' ? substr($date, 0, 4) : null,
                'poster' => $r['poster_path'] ?? null,
                'href' => $localId
                    ? ($movies ? route('movies.show', $localId) : route('shows.show', $localId))
                    : null,
                'watched' => $localId !== null && in_array($localId, $watched, true),
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, int>  $tmdbIds
     * @return \Illuminate\Support\Collection<int, int>  tmdb_id => id locale
     */
    private function inLibrary(bool $movies, array $tmdbIds)
    {
        if ($movies) {
            $local = Movie::whereIn('tmdb_id', $tmdbIds)->pluck('id', 'tmdb_id');
            $owned = UserMovie::where('user_id', Auth::id())->whereIn('movie_id', $local->values())->pluck('movie_id')->all();
        } else {
            $local = Show::whereIn('tmdb_id', $tmdbIds)->pluck('id', 'tmdb_id');
            $owned = UserShow::where('user_id', Auth::id())->whereIn('show_id', $local->values())->pluck('show_id')->all();
        }

        return $local->filter(fn (int $id) => in_array($id, $owned, true));
    }

    /**
     * Apre la scheda del titolo: se non è ancora nel catalogo locale lo scarica
     * da TMDB (solo catalogo, non lo aggiunge alla libreria dell'utente).
     */
    public function open(int $tmdbId, string $type)
    {
        if ($type === 'movies') {
            $movie = Movie::where('tmdb_id', $tmdbId)->first()
                ?? $this->tmdb(fn (Tmdb $tmdb): ?Movie => (new TmdbLibrary($tmdb))->addMovie($tmdbId));

            return $movie ? $this->redirect(route('movies.show', $movie), navigate: true) : null;
        }

        $show = Show::where('tmdb_id', $tmdbId)->first()
            ?? $this->tmdb(fn (Tmdb $tmdb): ?Show => (new TmdbLibrary($tmdb))->addShow($tmdbId));

        return $show ? $this->redirect(route('shows.show', $show), navigate: true) : null;
    }

    public function add(int $tmdbId, ?string $type = null): void
    {
        if (! $this->hasToken()) {
            return;
        }

        $added = $this->tmdb(fn (Tmdb $tmdb): Movie|Show|null => ($type ?? $this->type) === 'movies'
            ? (new TmdbLibrary($tmdb))->addMovie($tmdbId, (int) Auth::id())
            : (new TmdbLibrary($tmdb))->addShow($tmdbId, (int) Auth::id()));

        unset($this->results, $this->trendingShows, $this->trendingMovies);

        Flux::toast(
            variant: $added ? 'success' : 'danger',
            text: $added ? __('Aggiunto a «Da vedere».') : __('Impossibile aggiungere: riprova.'),
        );
    }

    public function watched(int $tmdbId): void
    {
        $movie = Movie::where('tmdb_id', $tmdbId)->first()
            ?? $this->tmdb(fn (Tmdb $tmdb): ?Movie => (new TmdbLibrary($tmdb))->addMovie($tmdbId));

        if ($movie !== null) {
            UserMovie::updateOrCreate(
                ['user_id' => Auth::id(), 'movie_id' => $movie->id],
                ['status' => 'watched', 'watched_at' => now()],
            );
        }

        unset($this->results, $this->trendingShows, $this->trendingMovies);

        Flux::toast(
            variant: $movie ? 'success' : 'danger',
            text: $movie ? __('Segnato come visto.') : __('Impossibile aggiungere: riprova.'),
        );
    }

    public function remove(int $tmdbId, ?string $type = null): void
    {
        if (($type ?? $this->type) === 'movies') {
            $id = Movie::where('tmdb_id', $tmdbId)->value('id');
            if ($id !== null) {
                UserMovie::where('user_id', Auth::id())->where('movie_id', $id)->delete();
            }
        } else {
            $id = Show::where('tmdb_id', $tmdbId)->value('id');
            if ($id !== null) {
                UserShow::where('user_id', Auth::id())->where('show_id', $id)->delete();
            }
        }

        unset($this->results, $this->trendingShows, $this->trendingMovies);

        Flux::toast(variant: 'success', text: __('Rimosso dai seguiti.'));
    }
}; ?>

<div class="flex flex-col gap-6">
    <flux:heading size="xl">{{ __('Cerca') }}</flux:heading>

    @unless ($this->hasToken())
        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text>{{ __('Serve un token TMDB per cercare.') }}</flux:text>
            <flux:link :href="route('import.edit')" wire:navigate class="text-sm">{{ __('Impostalo qui →') }}</flux:link>
        </div>
    @else
        <flux:input wire:model.live.debounce.400ms="q" icon="magnifying-glass" autofocus
            :placeholder="__('Cerca una serie o un film…')" />

        @php $searching = mb_strlen(trim($q)) >= 2; @endphp

        @if ($searching)
            <div class="flex items-center justify-between gap-4">
                <div class="flex gap-2">
                    @foreach (['series' => __('Serie'), 'movies' => __('Film')] as $key => $label)
                        <flux:button size="sm" wire:click="$set('type', '{{ $key }}')"
                            :variant="$type === $key ? 'primary' : 'outline'">{{ $label }}</flux:button>
                    @endforeach
                </div>

                <div class="flex gap-1">
                    <flux:button size="sm" icon="list-bullet" wire:click="$set('view', 'list')"
                        :variant="$view === 'list' ? 'primary' : 'outline'" aria-label="{{ __('Lista') }}" />
                    <flux:button size="sm" icon="squares-2x2" wire:click="$set('view', 'grid')"
                        :variant="$view === 'grid' ? 'primary' : 'outline'" aria-label="{{ __('Griglia') }}" />
                </div>
            </div>

            @php $results = $this->results; @endphp

            @if (empty($results))
                <flux:text class="py-12 text-center text-zinc-500">{{ $this->isOffline() ? __('TMDB non raggiungibile: controlla la connessione e riprova.') : __('Nessun risultato.') }}</flux:text>
            @elseif ($view === 'grid')
                <div class="grid grid-cols-3 gap-4 sm:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6">
                    @foreach ($results as $item)
                        @include('partials.search-card', ['item' => $item, 'type' => $type])
                    @endforeach
                </div>
            @else
                <div class="flex flex-col divide-y divide-zinc-100 dark:divide-zinc-800">
                    @foreach ($results as $item)
                        <div class="flex items-center gap-3 py-3" wire:key="sr-{{ $type }}-{{ $item['tmdb_id'] }}">
                            <button type="button" wire:click="open({{ $item['tmdb_id'] }}, '{{ $type }}')"
                                class="flex min-w-0 flex-1 items-center gap-3 text-start">
                                <div class="relative h-[84px] w-14 shrink-0">
                                    @include('partials.poster', ['poster' => $item['poster'], 'title' => $item['title'], 'ratio' => 'h-full w-full', 'size' => 'w185'])
                                    <div wire:loading wire:target="open({{ $item['tmdb_id'] }}, '{{ $type }}')"
                                        class="absolute inset-0 flex items-center justify-center rounded bg-black/50">
                                        <flux:icon.arrow-path class="size-4 animate-spin text-white" />
                                    </div>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <flux:heading size="sm" class="truncate">{{ $item['title'] }}</flux:heading>
                                    <flux:text size="sm" class="text-zinc-500">
                                        {{ $item['year'] }}{{ $item['year'] ? ' · ' : '' }}{{ $type === 'movies' ? __('Film') : __('Serie') }}
                                    </flux:text>
                                </div>
                            </button>
                            <div class="flex shrink-0 flex-col items-end gap-1.5">
                                @if ($item['href'])
                                    <flux:button :href="$item['href']" wire:navigate size="sm" variant="outline" icon="check">
                                        {{ $item['watched'] ? __('Visto') : __('In libreria') }}
                                    </flux:button>
                                @else
                                    <flux:button wire:click="add({{ $item['tmdb_id'] }}, '{{ $type }}')" size="sm" variant="primary" icon="plus">
                                        {{ __('Aggiungi') }}
                                    </flux:button>
                                @endif
                                @if ($type === 'movies' && ! $item['watched'])
                                    <flux:button wire:click="watched({{ $item['tmdb_id'] }})" size="sm" variant="outline" icon="eye">
                                        {{ __('Segna visto') }}
                                    </flux:button>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        @elseif ($browse !== '')
            @php
                $browseItems = $browse === 'movies' ? $this->trendingMovies : $this->trendingShows;
                $browseTitle = $browse === 'movies' ? __('Film di tendenza') : __('Serie di tendenza');
            @endphp
            <div class="flex items-center gap-2">
                <flux:button wire:click="$set('browse', '')" variant="outline" size="sm" icon="arrow-left">{{ __('Indietro') }}</flux:button>
                <flux:heading size="lg">{{ $browseTitle }}</flux:heading>
            </div>
            @if (empty($browseItems))
                <flux:text class="py-12 text-center text-zinc-500">{{ $this->isOffline() ? __('TMDB non raggiungibile: controlla la connessione e riprova.') : __('Nessun contenuto di tendenza.') }}</flux:text>
            @else
                <div class="grid grid-cols-3 gap-4 sm:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6">
                    @foreach ($browseItems as $item)
                        @include('partials.search-card', ['item' => $item, 'type' => $browse])
                    @endforeach
                </div>
            @endif
        @else
            @foreach ([
                ['title' => __('Serie di tendenza'), 'items' => $this->trendingShows, 'type' => 'series', 'cta' => __('Sfoglia tutte le serie')],
                ['title' => __('Film di tendenza'), 'items' => $this->trendingMovies, 'type' => 'movies', 'cta' => __('Sfoglia tutti i film')],
            ] as $section)
                @if (! empty($section['items']))
                    <div class="flex flex-col gap-3">
                        <flux:heading size="lg">{{ $section['title'] }}</flux:heading>
                        <div class="-mx-4 flex gap-3 overflow-x-auto px-4 pb-1">
                            @foreach ($section['items'] as $item)
                                <div class="w-28 shrink-0 sm:w-32">
                                    @include('partials.search-card', ['item' => $item, 'type' => $section['type']])
                                </div>
                            @endforeach
                        </div>
                        <flux:button wire:click="$set('browse', '{{ $section['type'] }}')" variant="primary"
                            icon:trailing="chevron-right" class="w-full justify-between">
                            {{ $section['cta'] }}
                        </flux:button>
                    </div>
                @endif
            @endforeach

            @if ($this->isOffline())
                <flux:text class="py-12 text-center text-zinc-500">{{ __('TMDB non raggiungibile: controlla la connessione e riprova.') }}</flux:text>
            @endif
        @endif
    @endunless
</div>

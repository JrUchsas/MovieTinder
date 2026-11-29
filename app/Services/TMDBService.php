<?php

namespace App\Services;

use App\Models\Movie;
use App\Models\Swipe;
use DateTimeInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Laravel\Cache\MongoStore;

class TMDBService
{
    /**
     * Base URL for the TMDB API.
     */
    protected string $baseUrl = 'https://api.themoviedb.org/3';

    /**
     * Get the TMDB IDs of movies that the user has already swiped on.
     *
     * @return array<int, int>
     */
    protected function getSwipedTmdbIds(int|string $userId): array
    {
        $swipedMovieIds = Swipe::where('user_id', $userId)
            ->pluck('movie_id')
            ->all();

        if ($swipedMovieIds === []) {
            return [];
        }

        return Movie::whereIn('_id', $swipedMovieIds)
            ->pluck('tmdb_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Build an authenticated TMDB HTTP client with a short timeout.
     */
    protected function buildRequest(): PendingRequest
    {
        $request = Http::acceptJson()->timeout(5);
        $token = config('services.tmdb.token');

        if (! empty($token)) {
            $request = $request->withToken($token);
        }

        return $request;
    }

    /**
     * Build query parameters including the configured TMDB API key if set.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function buildQueryParams(array $params = []): array
    {
        $apiKey = config('services.tmdb.api_key');

        if (! empty($apiKey)) {
            $params['api_key'] = $apiKey;
        }

        return $params;
    }

    /**
     * Deduplicate a list of TMDB movie payloads by ID.
     *
     * @param  array<int, array<string, mixed>>  $movies
     * @return array<int, array<string, mixed>>
     */
    protected function deduplicateMovies(array $movies): array
    {
        $uniqueMovies = [];
        $seenIds = [];

        foreach ($movies as $movie) {
            if (isset($movie['id']) && ! in_array($movie['id'], $seenIds, true)) {
                $seenIds[] = $movie['id'];
                $uniqueMovies[] = $movie;
            }
        }

        return $uniqueMovies;
    }

    /**
     * Filter out movies that the user has already swiped on.
     *
     * @param  array<int, array<string, mixed>>  $movies
     * @return array<int, array<string, mixed>>
     */
    protected function filterUnseenMovies(array $movies, int|string $userId): array
    {
        $swipedTmdbIds = $this->getSwipedTmdbIds($userId);

        $unseenMovies = array_filter($movies, static function (array $movie) use ($swipedTmdbIds): bool {
            return isset($movie['id']) && ! in_array((int) $movie['id'], $swipedTmdbIds, true);
        });

        return array_values($unseenMovies);
    }

    /**
     * Extract the best YouTube trailer or teaser key from TMDB video results.
     *
     * @param  array<int, array<string, mixed>>  $results
     */
    protected function extractTrailerKey(array $results): ?string
    {
        foreach ($results as $video) {
            if (
                isset($video['site'], $video['type'], $video['key'])
                && $video['site'] === 'YouTube'
                && ($video['type'] === 'Trailer' || $video['type'] === 'Teaser')
            ) {
                return $video['key'];
            }
        }

        return $results[0]['key'] ?? null;
    }

    /**
     * Extract up to 5 streaming providers (prioritizing BD, then US, then first available region).
     *
     * @param  array<string, mixed>  $results
     * @return array<int, array<string, string|null>>
     */
    protected function extractWatchProviders(array $results): array
    {
        $bdResults = array_merge(
            $results['BD']['flatrate'] ?? [],
            $results['BD']['rent'] ?? [],
            $results['BD']['buy'] ?? []
        );

        if ($bdResults === []) {
            $bdResults = array_merge(
                $results['US']['flatrate'] ?? [],
                $results['US']['rent'] ?? []
            );
        }

        if ($bdResults === []) {
            $firstCountry = reset($results);
            if (is_array($firstCountry)) {
                $bdResults = array_merge(
                    $firstCountry['flatrate'] ?? [],
                    $firstCountry['rent'] ?? []
                );
            }
        }

        $providers = [];
        $seenNames = [];

        foreach ($bdResults as $provider) {
            if (isset($provider['provider_name']) && ! in_array($provider['provider_name'], $seenNames, true)) {
                $seenNames[] = $provider['provider_name'];
                $providers[] = [
                    'name' => $provider['provider_name'],
                    'logo' => isset($provider['logo_path']) ? "https://image.tmdb.org/t/p/w92{$provider['logo_path']}" : null,
                ];
            }
        }

        return array_slice($providers, 0, 5);
    }

    /**
     * Fetch movies (trending or filtered by genre) from TMDB and filter out movies swiped by the user.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getTrendingMovies(int|string $userId, ?int $genreId = null): array
    {
        $cacheKey = ! empty($genreId) ? "tmdb_genre_movies_{$genreId}" : 'tmdb_trending_movies_day';
        $movies = Cache::get($cacheKey);

        if (! is_array($movies) || $movies === []) {
            $token = config('services.tmdb.token');
            $queryParams = $this->buildQueryParams();

            if (! empty($genreId)) {
                $today = now()->format('Y-m-d');
                $responses = Http::pool(function (Pool $pool) use ($token, $queryParams, $genreId, $today): array {
                    $pop = $pool->as('popular')->acceptJson()->timeout(5);
                    $up = $pool->as('upcoming')->acceptJson()->timeout(5);
                    if (! empty($token)) {
                        $pop = $pop->withToken($token);
                        $up = $up->withToken($token);
                    }

                    return [
                        $pop->get("{$this->baseUrl}/discover/movie", array_merge($queryParams, [
                            'with_genres' => $genreId,
                            'sort_by' => 'popularity.desc',
                        ])),
                        $up->get("{$this->baseUrl}/discover/movie", array_merge($queryParams, [
                            'with_genres' => $genreId,
                            'primary_release_date.gte' => $today,
                            'sort_by' => 'popularity.desc',
                        ])),
                    ];
                });

                $popRes = $responses['popular'] ?? null;
                $upRes = $responses['upcoming'] ?? null;
                $popular = ($popRes instanceof Response && $popRes->successful()) ? $popRes->json('results', []) : [];
                $upcoming = ($upRes instanceof Response && $upRes->successful()) ? $upRes->json('results', []) : [];

                $movies = $this->deduplicateMovies(array_merge($popular, $upcoming));
            } else {
                $responses = Http::pool(function (Pool $pool) use ($token, $queryParams): array {
                    $trend = $pool->as('trending')->acceptJson()->timeout(5);
                    $up = $pool->as('upcoming')->acceptJson()->timeout(5);
                    if (! empty($token)) {
                        $trend = $trend->withToken($token);
                        $up = $up->withToken($token);
                    }

                    return [
                        $trend->get("{$this->baseUrl}/trending/movie/day", $queryParams),
                        $up->get("{$this->baseUrl}/movie/upcoming", $queryParams),
                    ];
                });

                $trendingResponse = $responses['trending'] ?? null;
                $upcomingResponse = $responses['upcoming'] ?? null;
                $trending = ($trendingResponse instanceof Response && $trendingResponse->successful()) ? $trendingResponse->json('results', []) : [];
                $upcoming = ($upcomingResponse instanceof Response && $upcomingResponse->successful()) ? $upcomingResponse->json('results', []) : [];

                $movies = $this->deduplicateMovies(array_merge($trending, $upcoming));
            }

            if ($movies !== []) {
                Cache::put($cacheKey, $movies, now()->addHours(6));
            }
        }

        return $this->filterUnseenMovies($movies, $userId);
    }

    /**
     * Fetch upcoming / unreleased movies from TMDB and filter out movies swiped by the user.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getUpcomingMovies(int|string $userId): array
    {
        $cacheKey = 'tmdb_upcoming_movies';
        $movies = Cache::get($cacheKey);

        if (! is_array($movies) || $movies === []) {
            $response = $this->buildRequest()->get(
                "{$this->baseUrl}/movie/upcoming",
                $this->buildQueryParams()
            );

            $movies = $response->successful() ? $response->json('results', []) : [];

            if ($movies !== []) {
                Cache::put($cacheKey, $movies, now()->addHours(6));
            }
        }

        return $this->filterUnseenMovies($movies, $userId);
    }

    /**
     * Search movies by title query from TMDB.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchMovies(string $query, int|string $userId): array
    {
        if (trim($query) === '') {
            return $this->getTrendingMovies($userId);
        }

        $response = $this->buildRequest()->get(
            "{$this->baseUrl}/search/movie",
            $this->buildQueryParams(['query' => $query])
        );

        if ($response->failed()) {
            return [];
        }

        return $this->filterUnseenMovies($response->json('results', []), $userId);
    }

    /**
     * Fetch personalized AI recommended movies based on user's liked watchlist.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRecommendedMovies(int|string $userId): array
    {
        $likedSwipe = Swipe::where('user_id', $userId)
            ->where('is_liked', true)
            ->latest()
            ->first();

        $likedMovie = $likedSwipe ? Movie::find($likedSwipe->movie_id) : null;

        if (! $likedMovie) {
            return $this->getTrendingMovies($userId);
        }

        $tmdbId = $likedMovie->tmdb_id;
        $cacheKey = "tmdb_recommended_movies_{$tmdbId}";
        $recommended = Cache::get($cacheKey);

        if (! is_array($recommended) || $recommended === []) {
            $response = $this->buildRequest()->get(
                "{$this->baseUrl}/movie/{$tmdbId}/recommendations",
                $this->buildQueryParams()
            );

            $recommended = $response->successful() ? $response->json('results', []) : [];

            if ($recommended !== []) {
                Cache::put($cacheKey, $recommended, now()->addHours(6));
            }
        }

        if ($recommended === []) {
            return $this->getTrendingMovies($userId);
        }

        return $this->filterUnseenMovies($recommended, $userId);
    }

    /**
     * Enrich swipe deck movies concurrently with trailer keys and watch providers.
     *
     * @param  array<int, array<string, mixed>>  $movies
     * @return array<int, array<string, mixed>>
     */
    public function enrichDeckMovies(array $movies): array
    {
        if ($movies === []) {
            return [];
        }

        $tmdbIds = array_values(array_unique(array_map(
            static fn (array $movie): int => (int) $movie['id'],
            $movies
        )));

        $enriched = $this->fetchMovieMetadataBatch($tmdbIds, includeDetails: false);

        return array_map(static function (array $movie) use ($enriched): array {
            $tmdbId = (int) $movie['id'];
            $movie['trailer_key'] = $enriched[$tmdbId]['trailer_key'] ?? null;
            $movie['providers'] = $enriched[$tmdbId]['providers'] ?? [];

            return $movie;
        }, $movies);
    }

    /**
     * Batch-fetch details, trailers, and watch providers for watchlist movies concurrently.
     *
     * @param  array<int, int>  $tmdbIds
     * @return array<int, array{details: array<string, mixed>, trailer_key: string|null, providers: array<int, array<string, string|null>>}>
     */
    public function enrichWatchlistMovies(array $tmdbIds): array
    {
        if ($tmdbIds === []) {
            return [];
        }

        return $this->fetchMovieMetadataBatch(array_values(array_unique($tmdbIds)), includeDetails: true);
    }

    /**
     * Fetch cached or concurrent pooled TMDB metadata for a list of movie IDs.
     *
     * @param  array<int, int>  $tmdbIds
     * @return array<int, array{details: array<string, mixed>, trailer_key: string|null, providers: array<int, array<string, string|null>>}>
     */
    protected function fetchMovieMetadataBatch(array $tmdbIds, bool $includeDetails): array
    {
        $cacheKeys = [];
        foreach ($tmdbIds as $tmdbId) {
            $cacheKeys[] = "tmdb_movie_trailer_{$tmdbId}";
            $cacheKeys[] = "tmdb_movie_providers_{$tmdbId}";
            if ($includeDetails) {
                $cacheKeys[] = "tmdb_movie_detail_{$tmdbId}";
            }
        }

        $cached = $this->cacheGetMany($cacheKeys);
        $result = [];
        $missing = [];

        foreach ($tmdbIds as $tmdbId) {
            $trailerKey = "tmdb_movie_trailer_{$tmdbId}";
            $providersKey = "tmdb_movie_providers_{$tmdbId}";
            $detailKey = "tmdb_movie_detail_{$tmdbId}";

            $hasTrailer = array_key_exists($trailerKey, $cached) && $cached[$trailerKey] !== null;
            $hasProviders = array_key_exists($providersKey, $cached) && is_array($cached[$providersKey]);
            $hasDetails = ! $includeDetails || (array_key_exists($detailKey, $cached) && is_array($cached[$detailKey]) && $cached[$detailKey] !== []);

            $result[$tmdbId] = [
                'details' => $hasDetails && isset($cached[$detailKey]) ? $cached[$detailKey] : [],
                'trailer_key' => $hasTrailer ? ($cached[$trailerKey] ?: null) : null,
                'providers' => $hasProviders ? $cached[$providersKey] : [],
            ];

            if (! $hasTrailer) {
                $missing[] = ['type' => 'trailer', 'id' => $tmdbId];
            }
            if (! $hasProviders) {
                $missing[] = ['type' => 'providers', 'id' => $tmdbId];
            }
            if ($includeDetails && ! $hasDetails) {
                $missing[] = ['type' => 'detail', 'id' => $tmdbId];
            }
        }

        if ($missing !== []) {
            $token = config('services.tmdb.token');
            $queryParams = $this->buildQueryParams();
            $toCache = [];

            foreach (array_chunk($missing, 40) as $chunk) {
                $responses = Http::pool(function (Pool $pool) use ($chunk, $token, $queryParams): array {
                    $requests = [];
                    foreach ($chunk as $item) {
                        $tmdbId = $item['id'];
                        $alias = "{$item['type']}_{$tmdbId}";
                        $path = match ($item['type']) {
                            'trailer' => "{$this->baseUrl}/movie/{$tmdbId}/videos",
                            'providers' => "{$this->baseUrl}/movie/{$tmdbId}/watch/providers",
                            'detail' => "{$this->baseUrl}/movie/{$tmdbId}",
                        };

                        $req = $pool->as($alias)->acceptJson()->timeout(5);
                        if (! empty($token)) {
                            $req = $req->withToken($token);
                        }

                        $requests[] = $req->get($path, $queryParams);
                    }

                    return $requests;
                });

                foreach ($chunk as $item) {
                    $tmdbId = $item['id'];
                    $alias = "{$item['type']}_{$tmdbId}";
                    $response = $responses[$alias] ?? null;

                    if (! $response instanceof Response || ! $response->successful()) {
                        continue;
                    }

                    if ($item['type'] === 'trailer') {
                        $trailer = $this->extractTrailerKey($response->json('results', []));
                        $result[$tmdbId]['trailer_key'] = $trailer;
                        $toCache["tmdb_movie_trailer_{$tmdbId}"] = $trailer ?? '';
                    } elseif ($item['type'] === 'providers') {
                        $providers = $this->extractWatchProviders($response->json('results', []));
                        $result[$tmdbId]['providers'] = $providers;
                        $toCache["tmdb_movie_providers_{$tmdbId}"] = $providers;
                    } elseif ($item['type'] === 'detail') {
                        $details = $response->json();
                        if (is_array($details) && $details !== []) {
                            $result[$tmdbId]['details'] = $details;
                            $toCache["tmdb_movie_detail_{$tmdbId}"] = $details;
                        }
                    }
                }
            }

            if ($toCache !== []) {
                $this->cachePutMany($toCache, now()->addDays(1));
            }
        }

        return $result;
    }

    /**
     * Read multiple cache keys in a single MongoDB $in query when using MongoStore.
     *
     * @param  array<int, string>  $keys
     * @return array<string, mixed>
     */
    protected function cacheGetMany(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $store = Cache::getStore();
        if (! $store instanceof MongoStore) {
            return Cache::many($keys);
        }

        $prefix = $store->getPrefix();
        $prefixedToKey = [];
        foreach ($keys as $key) {
            $prefixedToKey[$prefix.$key] = $key;
        }

        $collection = DB::connection(config('cache.stores.mongodb.connection', 'mongodb'))
            ->getCollection(config('cache.stores.mongodb.collection', 'cache'));

        $now = new UTCDateTime;
        $cursor = $collection->find(
            [
                '_id' => ['$in' => array_keys($prefixedToKey)],
                'expires_at' => ['$gt' => $now],
            ],
            ['projection' => ['value' => 1]]
        );

        $results = array_fill_keys($keys, null);
        foreach ($cursor as $doc) {
            $rawId = (string) ($doc['_id'] ?? '');
            if (! isset($prefixedToKey[$rawId])) {
                continue;
            }
            $val = $doc['value'] ?? null;
            $results[$prefixedToKey[$rawId]] = is_string($val) ? unserialize($val, ['allowed_classes' => false]) : $val;
        }

        return $results;
    }

    /**
     * Write multiple cache entries in a single MongoDB bulkWrite when using MongoStore.
     *
     * @param  array<string, mixed>  $values
     */
    protected function cachePutMany(array $values, DateTimeInterface $expiresAt): void
    {
        if ($values === []) {
            return;
        }

        $store = Cache::getStore();
        if (! $store instanceof MongoStore) {
            Cache::putMany($values, $expiresAt);

            return;
        }

        $prefix = $store->getPrefix();
        $utcExpires = new UTCDateTime($expiresAt);
        $operations = [];

        foreach ($values as $key => $value) {
            $serialized = (is_int($value) || is_float($value)) ? $value : serialize($value);
            $operations[] = [
                'updateOne' => [
                    ['_id' => $prefix.$key],
                    ['$set' => ['value' => $serialized, 'expires_at' => $utcExpires]],
                    ['upsert' => true],
                ],
            ];
        }

        $collection = DB::connection(config('cache.stores.mongodb.connection', 'mongodb'))
            ->getCollection(config('cache.stores.mongodb.collection', 'cache'));

        $collection->bulkWrite($operations);
    }

    /**
     * Fetch detailed movie information from TMDB.
     *
     * @return array<string, mixed>
     */
    public function getMovieDetails(int $tmdbId): array
    {
        $cacheKey = "tmdb_movie_detail_{$tmdbId}";
        $cached = Cache::get($cacheKey);

        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        $response = $this->buildRequest()->get(
            "{$this->baseUrl}/movie/{$tmdbId}",
            $this->buildQueryParams()
        );

        if ($response->failed()) {
            return [];
        }

        $details = $response->json();
        if (is_array($details) && $details !== []) {
            Cache::put($cacheKey, $details, now()->addDays(1));
        }

        return is_array($details) ? $details : [];
    }

    /**
     * Fetch official YouTube trailer video key for a movie.
     */
    public function getMovieTrailerKey(int $tmdbId): ?string
    {
        $cacheKey = "tmdb_movie_trailer_{$tmdbId}";
        if (Cache::has($cacheKey)) {
            $cached = Cache::get($cacheKey);

            return $cached ?: null;
        }

        $response = $this->buildRequest()->get(
            "{$this->baseUrl}/movie/{$tmdbId}/videos",
            $this->buildQueryParams()
        );

        if ($response->failed()) {
            return null;
        }

        $trailer = $this->extractTrailerKey($response->json('results', []));
        Cache::put($cacheKey, $trailer ?? '', now()->addDays(1));

        return $trailer;
    }

    /**
     * Fetch streaming watch providers for BD (Bangladesh) or global for a movie.
     *
     * @return array<int, array<string, string|null>>
     */
    public function getWatchProviders(int $tmdbId): array
    {
        $cacheKey = "tmdb_movie_providers_{$tmdbId}";
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        $response = $this->buildRequest()->get(
            "{$this->baseUrl}/movie/{$tmdbId}/watch/providers",
            $this->buildQueryParams()
        );

        if ($response->failed()) {
            return [];
        }

        $providers = $this->extractWatchProviders($response->json('results', []));
        Cache::put($cacheKey, $providers, now()->addDays(1));

        return $providers;
    }
}

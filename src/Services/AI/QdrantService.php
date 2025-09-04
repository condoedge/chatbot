<?php

namespace Condoedge\Chatbot\Services\AI;

use Qdrant\Models\PointsStruct;
use Qdrant\Models\PointStruct;
use Qdrant\Models\Request\SearchRequest;
use Qdrant\Models\Request\VectorParams;
use Qdrant\Models\VectorStruct;
use Qdrant\Qdrant;
use Qdrant\Models\Request\CreateCollection;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;
use Illuminate\Support\Facades\Cache;
use Qdrant\Exception\InvalidArgumentException;

class QdrantService
{
    protected Qdrant $client;
    protected $cache;
    protected array $config;

    public function __construct(Qdrant $client, $cache)
    {
        $this->client = $client;
        $this->cache = $cache;
        $this->config = config('qdrant');
    }

    /**
     * Initialize collection if it doesn't exist
     */
    public function initializeCollection(string $collectionName = null): bool
    {
        $collectionName = $collectionName ?? $this->config['collection']['name'];

        try {

            $collections = $this->client->collections()->list();

            foreach ($collections['result']['collections'] as $collection) {
                if ($collection['name'] === $collectionName) {
                    return true;
                }
            }

            $newCollection = new CreateCollection();
            $newCollection->addVector(new VectorParams($this->config['collection']['size'], $this->config['collection']['distance']), $collectionName);
            $response = $this->client->collections($collectionName)->create($newCollection);

            Log::info('Qdrant collection created', [
                'collection' => $collectionName,
                'response' => $response
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to initialize Qdrant collection', [
                'collection' => $collectionName,
                'error' => $e->getMessage()
            ]);

            return false;
        }
    }

    /**
     * Add vectors to collection
     */
    public function addVectors(array $pointsData, string $collectionName = null): bool
    {
        $collectionName = $collectionName ?? $this->config['collection']['name'];

        if (empty($pointsData)) {
            Log::info('No vectors to add to Qdrant.');
            return true;
        }

        try {
            $points = new PointsStruct();

            foreach ($pointsData as $pointData) {
                $points->addPoint(
                    new PointStruct(
                        $pointData['id'],
                        new VectorStruct(array_values($pointData['vector']), $collectionName),
                        $pointData['payload']
                    )
                );
            }

            $response = $this->client->collections($collectionName)->points()->upsert($points, ['wait' => 'true']);

            Log::info('Vectors added to Qdrant', [
                'collection' => $collectionName,
                'count' => count($pointsData),
                'response' => $response
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to add vectors to Qdrant', [
                'collection' => $collectionName,
                'error' => $e->getMessage(),
                'vectors_count' => count($pointsData),
            ]);

            return false;
        }
    }

    /**
     * Search for similar vectors
     */
    public function searchSimilar(array $vector, array $filters = [], int $limit = null, string $collectionName = null): array
    {
        $collectionName = $collectionName ?? $this->config['collection']['name'];
        $limit = $limit ?? $this->config['search']['limit'];

        $cacheKey = 'qdrant_search_' . md5(json_encode($vector) . json_encode($filters) . $limit);

        if (config('chatbot.cache_enabled') && $this->cache->has($cacheKey)) {
            return $this->cache->get($cacheKey);
        }

        try {
            $searchParams = [
                'vector' => $vector,
                'score_threshold' => $this->config['search']['score_threshold'],
                'with_payload' => true,
                'with_vector' => false,
            ];

            if (!empty($filters)) {
                $searchParams['filter'] = $this->buildFilter($filters);
            }

            $searchRequest = (new SearchRequest(new VectorStruct($vector, $collectionName)))->setLimit($limit)->setParams($searchParams);

            $response = $this->client->collections($collectionName)->points()->search($searchRequest);

            $results = $response['result'] ?? [];

            if (config('chatbot.cache_enabled')) {
                $this->cache->put($cacheKey, $results, config('chatbot.cache_ttl'));
            }

            Log::info('Qdrant vector search performed', [
                'collection' => $collectionName,
                'filters' => $filters,
                'results_count' => count($results),
                'limit' => $limit
            ]);

            return $results;

        } catch (\Exception $e) {
            Log::error('Qdrant vector search failed', [
                'collection' => $collectionName,
                'error' => $e->getMessage(),
                'filters' => $filters
            ]);

            return [];
        }
    }

    /**
     * Get vectors by IDs
     */
    public function getVectors(array $ids, string $collectionName = null): array
    {
        $collectionName = $collectionName ?? $this->config['collection']['name'];

        try {
            $response = $this->client->collections($collectionName)->points()->get([
                'ids' => $ids,
                'with_payload' => true,
                'with_vector' => false,
            ]);

            return $response['result'] ?? [];

        } catch (\Exception $e) {
            Log::error('Failed to get vectors from Qdrant', [
                'collection' => $collectionName,
                'error' => $e->getMessage(),
                'ids' => $ids
            ]);

            return [];
        }
    }

    /**
     * Delete vectors by IDs
     */
    public function deleteVectors(array $ids, string $collectionName = null): bool
    {
        $collectionName = $collectionName ?? $this->config['collection']['name'];

        try {
            $response = $this->client->collections($collectionName)->points()->delete([
                'points' => $ids,
                'wait' => 'true'
            ]);

            Log::info('Vectors deleted from Qdrant', [
                'collection' => $collectionName,
                'count' => count($ids),
                'response' => $response
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to delete vectors from Qdrant', [
                'collection' => $collectionName,
                'error' => $e->getMessage(),
                'ids' => $ids
            ]);

            return false;
        }
    }

    /**
     * Update vector payload
     */
    public function updatePayload(string $pointId, array $payload, string $collectionName = null): bool
    {
        $collectionName = $collectionName ?? $this->config['collection']['name'];

        try {
            $response = $this->client->collections($collectionName)->points()->payload()->set([
                'points' => [$pointId],
                'payload' => $payload,
                'wait' => 'true'
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to update vector payload in Qdrant', [
                'collection' => $collectionName,
                'error' => $e->getMessage(),
                'point_id' => $pointId
            ]);

            return false;
        }
    }

    /**
     * Get collection info
     */
    public function getCollectionInfo(string $collectionName = null): array
    {
        $collectionName = $collectionName ?? $this->config['collection']['name'];

        try {
            $response = $this->client->collections($collectionName)->info();
            return $response['result'] ?? [];

        } catch (\Exception $e) {
            Log::error('Failed to get collection info from Qdrant', [
                'collection' => $collectionName,
                'error' => $e->getMessage()
            ]);

            return [];
        }
    }

    /**
     * List all collections
     */
    public function listCollections(): array
    {
        try {
            $response = $this->client->collections()->list();
            return $response['result']['collections'] ?? [];

        } catch (\Exception $e) {
            Log::error('Failed to list collections from Qdrant', [
                'error' => $e->getMessage()
            ]);

            return [];
        }
    }

    /**
     * Check if the service is available
     */
    public function isAvailable(): bool
    {
        try {
            $this->client->collections()->list();
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Build filter for search
     */
    protected function buildFilter(array $filters): array
    {
        $filter = ['must' => []];

        foreach ($filters as $field => $value) {
            if (is_array($value)) {
                $filter['must'][] = [
                    'key' => $field,
                    'match' => ['any' => $value]
                ];
            } else {
                $filter['must'][] = [
                    'key' => $field,
                    'match' => ['value' => $value]
                ];
            }
        }

        return $filter;
    }

    /**
     * Build permission-based filter
     */
    public function buildPermissionFilter(array $userContext): array
    {
        $filters = [];

        // Add team filter if user has specific team
        if (!empty($userContext['current_team_id'])) {
            $filters['team_id'] = $userContext['current_team_id'];
        }

        // Add union filter if user has specific union
        if (!empty($userContext['current_union_id'])) {
            $filters['union_id'] = $userContext['current_union_id'];
        }

        // Add access level filter based on user role
        $accessLevels = $this->getAccessLevelsForRole($userContext['roles'][0] ?? 'contact');
        if (!empty($accessLevels)) {
            $filters['access_level'] = $accessLevels;
        }

        return $filters;
    }

    /**
     * Get access levels for user role
     */
    protected function getAccessLevelsForRole(string $role): array
    {
        $accessMap = [
            'super-admin' => ['general', 'team', 'union', 'financial', 'administrative', 'management', 'private', 'admin'],
            'lead' => ['general', 'team', 'union', 'financial', 'administrative', 'management', 'admin'],
            'manager' => ['general', 'team', 'union', 'financial', 'administrative', 'management'],
            'accountant' => ['general', 'team', 'union', 'financial'],
            'assistant' => ['general', 'team', 'union', 'administrative'],
            'contact' => ['general', 'team', 'union'],
            'supplier' => ['general', 'supplier'],
        ];

        return $accessMap[$role] ?? ['general'];
    }

    /**
     * Build file visibility filter
     */
    public function buildFileVisibilityFilter(array $userContext): array
    {
        $filters = ['must' => []];
        $role = $userContext['roles'][0] ?? 'contact';
        $userId = $userContext['user_id'] ?? null;
        
        $accessLevels = $this->getAccessLevelsForRole($role);
        
        $visibilityConditions = ['should' => []];
        
        $visibilityConditions['should'][] = [
            'key' => 'access_level', 
            'match' => ['value' => 'general']
        ];
        
        foreach ($accessLevels as $level) {
            $visibilityConditions['should'][] = [
                'key' => 'access_level',
                'match' => ['value' => $level]
            ];
        }
        
        if ($userId) {
            $privateFilter = ['must' => [
                ['key' => 'access_level', 'match' => ['value' => 'private']],
                ['key' => 'file_owner_id', 'match' => ['value' => $userId]]
            ]];
            $visibilityConditions['should'][] = $privateFilter;
        }

        $filters['must'][] = $visibilityConditions;
        
        if (!empty($userContext['current_team_id'])) {
            $filters['must'][] = [
                'key' => 'team_id',
                'match' => ['value' => $userContext['current_team_id']]
            ];
        }
        
        if (!empty($userContext['current_union_id'])) {
            $filters['must'][] = [
                'key' => 'union_id', 
                'match' => ['value' => $userContext['current_union_id']]
            ];
        }

        return $filters;
    }

    /**
     * Create point for document chunk
     */
    public function createDocumentPoint(string $documentPath, string $chunkId, array $embedding, array $metadata): array
    {
        return [
            'id' => $chunkId,
            'vector' => $embedding,
            'payload' => array_merge([
                'document_path' => $documentPath,
                'chunk_id' => $chunkId,
                'indexed_at' => now()->toISOString(),
            ], $metadata)
        ];
    }
}

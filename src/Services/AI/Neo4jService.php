<?php

namespace Condoedge\Chatbot\Services\AI;

use Laudis\Neo4j\Contracts\ClientInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Laudis\Neo4j\Exception\Neo4jException;

class Neo4jService
{
    protected ClientInterface $client;
    protected $cache;
    protected array $config;

    public function __construct(ClientInterface $client, $cache)
    {
        $this->client = $client;
        $this->cache = $cache;
        $this->config = config('neo4j');
    }

    /**
     * Initialize database with constraints and indexes
     */
    public function initializeDatabase(): bool
    {
        try {
            // Create constraints
            $constraints = [
                'CREATE CONSTRAINT document_id IF NOT EXISTS FOR (d:Document) REQUIRE d.id IS UNIQUE',
                'CREATE CONSTRAINT user_id IF NOT EXISTS FOR (u:User) REQUIRE u.id IS UNIQUE',
                'CREATE CONSTRAINT team_id IF NOT EXISTS FOR (t:Team) REQUIRE t.id IS UNIQUE',
                'CREATE CONSTRAINT union_id IF NOT EXISTS FOR (u:Union) REQUIRE u.id IS UNIQUE',
                'CREATE CONSTRAINT topic_id IF NOT EXISTS FOR (t:Topic) REQUIRE t.id IS UNIQUE',
                'CREATE CONSTRAINT keyword_word IF NOT EXISTS FOR (k:Keyword) REQUIRE k.word IS UNIQUE',
            ];

            foreach ($constraints as $constraint) {
                $this->client->run($constraint);
            }

            // Create indexes
            $indexes = [
                'CREATE INDEX document_path IF NOT EXISTS FOR (d:Document) ON d.path',
                'CREATE INDEX document_type IF NOT EXISTS FOR (d:Document) ON d.type',
                'CREATE INDEX user_email IF NOT EXISTS FOR (u:User) ON u.email',
                'CREATE INDEX team_name IF NOT EXISTS FOR (t:Team) ON t.name',
                'CREATE INDEX keyword_weight IF NOT EXISTS FOR (k:Keyword) ON k.weight',
            ];

            foreach ($indexes as $index) {
                $this->client->run($index);
            }

            Log::info('Neo4j database initialized successfully');
            return true;

        } catch (Neo4jException $e) {
            Log::error('Failed to initialize Neo4j database', [
                'error' => $e->getMessage()
            ]);
            
            return false;
        }
    }

    /**
     * Create or update user node
     */
    public function createUserNode(array $userData): bool
    {
        try {
            $query = '
                MERGE (u:User {id: $id})
                SET u.name = $name,
                    u.email = $email,
                    u.role = $role,
                    u.created_at = $created_at,
                    u.updated_at = $updated_at
            ';

            $this->client->run($query, $userData);

            Log::info('User node created/updated', [
                'user_id' => $userData['id'],
                'email' => $userData['email']
            ]);

            return true;

        } catch (Neo4jException $e) {
            Log::error('Failed to create user node', [
                'user_data' => $userData,
                'error' => $e->getMessage()
            ]);
            
            return false;
        }
    }

    /**
     * Create or update team node
     */
    public function createTeamNode(array $teamData): bool
    {
        try {
            $query = '
                MERGE (t:Team {id: $id})
                SET t.name = $name,
                    t.description = $description,
                    t.created_at = $created_at,
                    t.updated_at = $updated_at
            ';

            $this->client->run($query, $teamData);

            Log::info('Team node created/updated', [
                'team_id' => $teamData['id'],
                'name' => $teamData['name']
            ]);

            return true;

        } catch (Neo4jException $e) {
            Log::error('Failed to create team node', [
                'team_data' => $teamData,
                'error' => $e->getMessage()
            ]);
            
            return false;
        }
    }

    /**
     * Create or update union node
     */
    public function createUnionNode(array $unionData): bool
    {
        try {
            $query = '
                MERGE (u:Union {id: $id})
                SET u.name = $name,
                    u.description = $description,
                    u.created_at = $created_at,
                    u.updated_at = $updated_at
            ';

            $this->client->run($query, $unionData);

            Log::info('Union node created/updated', [
                'union_id' => $unionData['id'],
                'name' => $unionData['name']
            ]);

            return true;

        } catch (Neo4jException $e) {
            Log::error('Failed to create union node', [
                'union_data' => $unionData,
                'error' => $e->getMessage()
            ]);
            
            return false;
        }
    }

    /**
     * Create or update document node
     */
    public function createDocumentNode(array $documentData): bool
    {
        try {
            $query = '
                MERGE (d:Document {id: $id})
                SET d.title = $title,
                    d.path = $path,
                    d.type = $type,
                    d.created_at = $created_at,
                    d.updated_at = $updated_at
            ';

            $this->client->run($query, $documentData);

            Log::info('Document node created/updated', [
                'document_id' => $documentData['id'],
                'path' => $documentData['path']
            ]);

            return true;

        } catch (Neo4jException $e) {
            Log::error('Failed to create document node', [
                'document_data' => $documentData,
                'error' => $e->getMessage()
            ]);
            
            return false;
        }
    }

    /**
     * Create relationship between document and team
     */
    public function createDocumentTeamRelationship(string $documentId, int $teamId): bool
    {
        try {
            $query = '
                MATCH (d:Document {id: $documentId})
                MERGE (t:Team {id: $teamId})
                MERGE (d)-[:BELONGS_TO]->(t)
            ';

            $this->client->run($query, [
                'documentId' => $documentId,
                'teamId' => $teamId
            ]);

            return true;

        } catch (Neo4jException $e) {
            Log::error('Failed to create document-team relationship', [
                'document_id' => $documentId,
                'team_id' => $teamId,
                'error' => $e->getMessage()
            ]);
            
            return false;
        }
    }

    /**
     * Create relationship between user and team
     */
    public function createUserTeamRelationship(int $userId, int $teamId, string $role = 'member'): bool
    {
        try {
            $query = '
                MATCH (u:User {id: $userId})
                MERGE (t:Team {id: $teamId})
                MERGE (u)-[:MEMBER_OF {role: $role}]->(t)
            ';

            $this->client->run($query, [
                'userId' => $userId,
                'teamId' => $teamId,
                'role' => $role
            ]);

            return true;

        } catch (Neo4jException $e) {
            Log::error('Failed to create user-team relationship', [
                'user_id' => $userId,
                'team_id' => $teamId,
                'role' => $role,
                'error' => $e->getMessage()
            ]);
            
            return false;
        }
    }

    /**
     * Create relationship between document and union
     */
    public function createDocumentUnionRelationship(string $documentId, int $unionId): bool
    {
        try {
            $query = '
                MATCH (d:Document {id: $documentId})
                MERGE (u:Union {id: $unionId})
                MERGE (d)-[:BELONGS_TO_UNION]->(u)
            ';

            $this->client->run($query, [
                'documentId' => $documentId,
                'unionId' => $unionId
            ]);

            return true;

        } catch (Neo4jException $e) {
            Log::error('Failed to create document-union relationship', [
                'document_id' => $documentId,
                'union_id' => $unionId,
                'error' => $e->getMessage()
            ]);
            
            return false;
        }
    }

    /**
     * Create keywords and relationships
     */
    public function createKeywordRelationships(string $documentId, array $keywords): bool
    {
        try {
            $query = '
                MATCH (d:Document {id: $documentId})
                UNWIND $keywords AS keyword
                MERGE (k:Keyword {word: keyword.word})
                SET k.weight = keyword.weight
                MERGE (d)-[:CONTAINS {weight: keyword.weight}]->(k)
            ';

            $this->client->run($query, [
                'documentId' => $documentId,
                'keywords' => $keywords
            ]);

            return true;

        } catch (Neo4jException $e) {
            Log::error('Failed to create keyword relationships', [
                'document_id' => $documentId,
                'keywords' => $keywords,
                'error' => $e->getMessage()
            ]);
            
            return false;
        }
    }

    /**
     * Find related documents
     */
    public function findRelatedDocuments(string $documentId, int $limit = 10): array
    {
        $cacheKey = 'neo4j_related_docs_' . $documentId . '_' . $limit;
        
        if (config('chatbot.cache_enabled') && $this->cache->has($cacheKey)) {
            return $this->cache->get($cacheKey);
        }

        try {
            $query = '
                MATCH (d:Document {id: $documentId})-[:CONTAINS]->(k:Keyword)<-[:CONTAINS]-(related:Document)
                WHERE d <> related
                WITH related, COUNT(k) as commonKeywords
                ORDER BY commonKeywords DESC
                LIMIT $limit
                RETURN related.id as id, related.title as title, related.path as path, 
                       related.type as type, commonKeywords
            ';

            $result = $this->client->run($query, [
                'documentId' => $documentId,
                'limit' => $limit
            ]);

            $relatedDocs = [];
            foreach ($result as $record) {
                $relatedDocs[] = [
                    'id' => $record->get('id'),
                    'title' => $record->get('title'),
                    'path' => $record->get('path'),
                    'type' => $record->get('type'),
                    'similarity_score' => $record->get('commonKeywords'),
                ];
            }

            if (config('chatbot.cache_enabled')) {
                $this->cache->put($cacheKey, $relatedDocs, config('chatbot.cache_ttl'));
            }

            return $relatedDocs;

        } catch (Neo4jException $e) {
            Log::error('Failed to find related documents', [
                'document_id' => $documentId,
                'error' => $e->getMessage()
            ]);
            
            return [];
        }
    }

    /**
     * Search documents by keywords
     */
    public function searchDocumentsByKeywords(array $keywords, array $filters = [], int $limit = 10): array
    {
        $cacheKey = 'neo4j_search_' . md5(json_encode($keywords) . json_encode($filters)) . '_' . $limit;
        
        if (config('chatbot.cache_enabled') && $this->cache->has($cacheKey)) {
            return $this->cache->get($cacheKey);
        }

        try {
            $whereClause = '';
            $params = ['keywords' => $keywords, 'limit' => $limit];
            
            if (!empty($filters['team_id'])) {
                $whereClause .= ' AND (d)-[:BELONGS_TO]->(:Team {id: $teamId})';
                $params['teamId'] = $filters['team_id'];
            }
            
            if (!empty($filters['union_id'])) {
                $whereClause .= ' AND (d)-[:BELONGS_TO_UNION]->(:Union {id: $unionId})';
                $params['unionId'] = $filters['union_id'];
            }
            
            if (!empty($filters['document_type'])) {
                $whereClause .= ' AND d.type = $documentType';
                $params['documentType'] = $filters['document_type'];
            }

            $query = '
                MATCH (d:Document)-[:CONTAINS]->(k:Keyword)
                WHERE k.word IN $keywords' . $whereClause . '
                WITH d, COUNT(k) as matchedKeywords, SUM(k.weight) as totalWeight
                ORDER BY matchedKeywords DESC, totalWeight DESC
                LIMIT $limit
                RETURN d.id as id, d.title as title, d.path as path, 
                       d.type as type, matchedKeywords, totalWeight
            ';

            $result = $this->client->run($query, $params);

            $documents = [];
            foreach ($result as $record) {
                $documents[] = [
                    'id' => $record->get('id'),
                    'title' => $record->get('title'),
                    'path' => $record->get('path'),
                    'type' => $record->get('type'),
                    'matched_keywords' => $record->get('matchedKeywords'),
                    'relevance_score' => $record->get('totalWeight'),
                ];
            }

            if (config('chatbot.cache_enabled')) {
                $this->cache->put($cacheKey, $documents, config('chatbot.cache_ttl'));
            }

            return $documents;

        } catch (Neo4jException $e) {
            Log::error('Failed to search documents by keywords', [
                'keywords' => $keywords,
                'filters' => $filters,
                'error' => $e->getMessage()
            ]);
            
            return [];
        }
    }

    /**
     * Get document relationships
     */
    public function getDocumentRelationships(string $documentId): array
    {
        try {
            $query = '
                MATCH (d:Document {id: $documentId})
                OPTIONAL MATCH (d)-[:BELONGS_TO]->(t:Team)
                OPTIONAL MATCH (d)-[:BELONGS_TO_UNION]->(u:Union)
                OPTIONAL MATCH (d)-[:CONTAINS]->(k:Keyword)
                RETURN d, t, u, COLLECT(k) as keywords
            ';

            $result = $this->client->run($query, ['documentId' => $documentId]);

            if ($result->count() === 0) {
                return [];
            }

            $record = $result->first();
            $document = $record->get('d');
            $team = $record->get('t');
            $union = $record->get('u');
            $keywords = $record->get('keywords');

            return [
                'document' => $document ? $document->getProperties() : null,
                'team' => $team ? $team->getProperties() : null,
                'union' => $union ? $union->getProperties() : null,
                'keywords' => array_map(fn($k) => $k->getProperties(), $keywords->toArray()),
            ];

        } catch (Neo4jException $e) {
            Log::error('Failed to get document relationships', [
                'document_id' => $documentId,
                'error' => $e->getMessage()
            ]);
            
            return [];
        }
    }

    /**
     * Delete document and all its relationships
     */
    public function deleteDocument(string $documentId): bool
    {
        try {
            $query = '
                MATCH (d:Document {id: $documentId})
                DETACH DELETE d
            ';

            $this->client->run($query, ['documentId' => $documentId]);

            Log::info('Document deleted from Neo4j', [
                'document_id' => $documentId
            ]);

            return true;

        } catch (Neo4jException $e) {
            Log::error('Failed to delete document from Neo4j', [
                'document_id' => $documentId,
                'error' => $e->getMessage()
            ]);
            
            return false;
        }
    }

    /**
     * Get database statistics
     */
    public function getDatabaseStats(): array
    {
        try {
            $queries = [
                'documents' => 'MATCH (d:Document) RETURN COUNT(d) as count',
                'users' => 'MATCH (u:User) RETURN COUNT(u) as count',
                'teams' => 'MATCH (t:Team) RETURN COUNT(t) as count',
                'unions' => 'MATCH (u:Union) RETURN COUNT(u) as count',
                'keywords' => 'MATCH (k:Keyword) RETURN COUNT(k) as count',
                'relationships' => 'MATCH ()-[r]->() RETURN COUNT(r) as count',
            ];

            $stats = [];
            foreach ($queries as $key => $query) {
                $result = $this->client->run($query);
                $stats[$key] = $result->first()->get('count');
            }

            return $stats;

        } catch (Neo4jException $e) {
            Log::error('Failed to get database statistics', [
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
            $this->client->run('RETURN 1 as test');
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Execute a custom query for testing
     */
    public function executeQuery(string $query, array $params = []): array
    {
        try {
            $result = $this->client->run($query, $params);
            
            $records = [];
            foreach ($result as $record) {
                $records[] = $record->toArray();
            }
            
            return $records;
            
        } catch (Neo4jException $e) {
            Log::error('Failed to execute custom query', [
                'query' => $query,
                'params' => $params,
                'error' => $e->getMessage()
            ]);
            
            return [];
        }
    }

    /**
     * Clean up orphaned nodes
     */
    public function cleanupOrphanedNodes(): bool
    {
        try {
            // Remove keywords that are not connected to any document
            $query = '
                MATCH (k:Keyword)
                WHERE NOT (k)<-[:CONTAINS]-()
                DELETE k
            ';

            $this->client->run($query);

            Log::info('Orphaned nodes cleaned up');
            return true;

        } catch (Neo4jException $e) {
            Log::error('Failed to cleanup orphaned nodes', [
                'error' => $e->getMessage()
            ]);
            
            return false;
        }
    }
}
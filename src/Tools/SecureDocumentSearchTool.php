<?php

namespace Condoedge\Chatbot\Tools;

use App\Models\User;
use Condoedge\Chatbot\Models\ChatbotDocumentEmbedding;
use Condoedge\Chatbot\Services\AI\OpenAIService;
use Condoedge\Chatbot\Services\AI\QdrantService;
use Condoedge\Chatbot\Services\AI\Neo4jService;
use Condoedge\Chatbot\Services\ChatbotPermissionService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class SecureDocumentSearchTool extends BaseTool
{
    protected OpenAIService $openAIService;
    protected QdrantService $qdrantService;
    protected Neo4jService $neo4jService;
    protected ChatbotPermissionService $permissionService;

    public function __construct(
        OpenAIService $openAIService,
        QdrantService $qdrantService,
        Neo4jService $neo4jService,
        ChatbotPermissionService $permissionService
    ) {
        $this->openAIService = $openAIService;
        $this->qdrantService = $qdrantService;
        $this->neo4jService = $neo4jService;
        $this->permissionService = $permissionService;
    }

    public function getName(): string
    {
        return 'document_search';
    }

    public function getDescription(): string
    {
        return 'Search through documents and knowledge base using AI-powered semantic search with proper permission filtering';
    }

    public function getParameters(): array
    {
        return [
            [
                'name' => 'query',
                'type' => 'string',
                'required' => true,
                'description' => 'The search query or question to find relevant documents',
                'max_length' => 500,
                'example' => 'financial reports Q3 2024',
            ],
            [
                'name' => 'document_type',
                'type' => 'string',
                'required' => false,
                'description' => 'Filter by document type (financial_document, team_document, etc.)',
                'enum' => ['financial_document', 'team_document', 'union_document', 'administrative_document', 'management_document', 'supplier_document', 'general_document'],
                'example' => 'financial_document',
            ],
            [
                'name' => 'limit',
                'type' => 'integer',
                'required' => false,
                'description' => 'Maximum number of results to return',
                'default' => 5,
                'min' => 1,
                'max' => 20,
                'example' => 5,
            ],
            [
                'name' => 'include_context',
                'type' => 'boolean',
                'required' => false,
                'description' => 'Whether to include surrounding context from documents',
                'default' => true,
                'example' => true,
            ],
        ];
    }

    public function canUse(User $user = null): bool
    {
        // Document search requires authentication for security
        return $user !== null;
    }

    public function execute(array $parameters, User $user = null): array
    {
        try {
            // Validate parameters
            if (!$this->validateParameters($parameters)) {
                return $this->createErrorResponse('Invalid parameters provided');
            }

            if (!$user) {
                return $this->createErrorResponse('Authentication required for document search');
            }

            $query = $parameters['query'];
            $documentType = $parameters['document_type'] ?? null;
            $limit = $parameters['limit'] ?? 5;
            $includeContext = $parameters['include_context'] ?? true;

            // Get user permissions context
            $userContext = $this->permissionService->getUserContext($user);

            // Check cache first
            $cacheKey = $this->buildCacheKey($query, $documentType, $limit, $user->id);
            if ($cached = Cache::get($cacheKey)) {
                $this->logUsage($user, $parameters, 'cache_hit');
                return $cached;
            }

            // Generate query embedding with error handling
            $startTime = microtime(true);
            try {
                $queryEmbedding = $this->openAIService->createEmbedding($query);
                $embeddingTime = (microtime(true) - $startTime) * 1000;
            } catch (\Exception $e) {
                Log::error('Document search embedding failed', [
                    'user_id' => $user->id,
                    'query' => $query,
                    'error' => $e->getMessage()
                ]);
                
                return $this->createErrorResponse(
                    "I'm currently unable to search documents due to a temporary issue with the search system. Please try again in a few moments or contact support if the problem persists.",
                    'EMBEDDING_FAILED',
                    [
                        'query' => $query,
                        'error_type' => 'embedding_service_unavailable'
                    ]
                );
            }

            // Build permission filters
            $permissionFilters = $this->buildPermissionFilters($userContext, $documentType);

            // Debug: Log the filters being applied
            Log::info('Document search filters', [
                'user_id' => $user->id,
                'query' => $query,
                'user_context' => $userContext,
                'permission_filters' => $permissionFilters
            ]);

            // Perform vector search with and without filters for debugging
            $searchStartTime = microtime(true);
            
            // Try search without filters first to see if documents exist
            $vectorResultsNoFilters = $this->qdrantService->searchSimilar(
                $queryEmbedding,
                [], // No filters
                5
            );
            
            Log::info('Document search results without filters', [
                'user_id' => $user->id,
                'query' => $query,
                'results_count' => count($vectorResultsNoFilters),
                'sample_results' => array_slice($vectorResultsNoFilters, 0, 2)
            ]);
            
            // Now search with filters
            $vectorResults = $this->qdrantService->searchSimilar(
                $queryEmbedding,
                $permissionFilters,
                $limit * 2 // Get more results to filter and rank
            );
            $searchTime = (microtime(true) - $searchStartTime) * 1000;

            if (empty($vectorResults)) {
                return $this->createSuccessResponse(
                    "I couldn't find any documents matching your search query. This might be because:\n• No documents contain relevant information\n• You don't have access to matching documents\n• The documents haven't been indexed yet\n\nTry rephrasing your search or contact support if you believe this is an error.",
                    [
                        'query' => $query,
                        'results_found' => 0,
                        'search_performance' => [
                            'embedding_time_ms' => $embeddingTime,
                            'vector_search_time_ms' => $searchTime,
                        ],
                    ],
                    ['Try Different Keywords', 'Contact Support', 'Browse Available Documents']
                );
            }

            // Fetch detailed document information
            // Try to extract chunk_id from metadata first, fallback to using the point id directly
            $documentIds = collect($vectorResults)->map(function ($result) {
                $id = $result['metadata']['chunk_id'] ?? $result['id'] ?? null;
                // Handle UUID formatting mismatch - remove hyphens from Qdrant UUIDs
                return $id ? str_replace('-', '', $id) : null;
            })->filter()->toArray();
            
            // Look up documents by chunk_id first, then by qdrant_point_id
            $documents = ChatbotDocumentEmbedding::where(function ($query) use ($documentIds) {
                $query->whereIn('chunk_id', $documentIds)
                      ->orWhereIn('qdrant_point_id', $documentIds);
            })->get();

            // Apply additional permission filtering
            $filteredDocuments = $this->applyPermissionFiltering($documents, $userContext);

            if ($filteredDocuments->isEmpty()) {
                return $this->createSuccessResponse(
                    "I found some relevant documents, but you don't have permission to access them. Please check with your administrator if you believe you should have access to this information.",
                    [
                        'query' => $query,
                        'results_found' => 0,
                        'filtered_out' => count($vectorResults),
                    ],
                    ['Contact Administrator', 'Try Different Search', 'Get Help']
                );
            }

            // Enhance results with graph relationships
            $enhancedResults = $this->enhanceWithGraphData($filteredDocuments, $query, $limit);

            // Generate AI-powered synthesis
            $synthesisStartTime = microtime(true);
            $synthesis = $this->synthesizeResults($query, $enhancedResults, $userContext, $includeContext);
            $synthesisTime = (microtime(true) - $synthesisStartTime) * 1000;

            // Build response
            $response = $this->buildSearchResponse(
                $query,
                $synthesis,
                $enhancedResults,
                [
                    'embedding_time_ms' => $embeddingTime,
                    'vector_search_time_ms' => $searchTime,
                    'synthesis_time_ms' => $synthesisTime,
                    'total_time_ms' => (microtime(true) - $startTime) * 1000,
                ]
            );

            // Cache successful results
            Cache::put($cacheKey, $response, config('chatbot.cache.search_ttl', 300));

            $this->logUsage($user, $parameters, 'success');

            return $response;

        } catch (\Exception $e) {
            Log::error('Document search failed', [
                'error' => $e->getMessage(),
                'parameters' => $this->sanitizeParameters($parameters),
                'user_id' => $user?->id
            ]);

            $this->logUsage($user, $parameters, 'error');

            return $this->createErrorResponse(
                'Search temporarily unavailable. Please try again or contact support.'
            );
        }
    }

    /**
     * Build cache key for search results
     */
    protected function buildCacheKey(string $query, ?string $documentType, int $limit, int $userId): string
    {
        return sprintf(
            'chatbot_search:%s:%s:%d:%d',
            md5($query),
            $documentType ?? 'all',
            $limit,
            $userId
        );
    }

    /**
     * Build permission filters for vector search
     */
    protected function buildPermissionFilters(array $userContext, ?string $documentType): array
    {
        $filters = [];

        // Document type filter
        if ($documentType) {
            $filters['document_type'] = $documentType;
        }

        // Access level filtering
        $allowedAccessLevels = ['general']; // Everyone can access general documents

        if ($userContext['is_super_admin']) {
            // Super admins can access all documents
            $allowedAccessLevels = ['general', 'team', 'union', 'financial', 'administrative', 'management', 'supplier'];
        } else {
            // Add access levels based on user permissions
            if ($userContext['can_access_financial']) {
                $allowedAccessLevels[] = 'financial';
            }
            if ($userContext['can_access_administrative']) {
                $allowedAccessLevels[] = 'administrative';
            }
            if ($userContext['can_access_management']) {
                $allowedAccessLevels[] = 'management';
            }
            if ($userContext['has_team_access']) {
                $allowedAccessLevels[] = 'team';
            }
            if ($userContext['has_union_access']) {
                $allowedAccessLevels[] = 'union';
            }
        }

        $filters['access_level'] = $allowedAccessLevels;

        // Team-specific filtering
        if ($userContext['current_team_id'] && in_array('team', $allowedAccessLevels)) {
            $filters['team_id'] = [$userContext['current_team_id'], null]; // Include team docs and general docs
        }

        // Union-specific filtering
        if ($userContext['current_union_id'] && in_array('union', $allowedAccessLevels)) {
            $filters['union_id'] = [$userContext['current_union_id'], null]; // Include union docs and general docs
        }

        return $filters;
    }

    /**
     * Apply additional permission filtering to documents
     */
    protected function applyPermissionFiltering($documents, array $userContext)
    {
        return $documents->filter(function ($document) use ($userContext) {
            // Additional business logic filtering can be applied here
            // For example, checking specific document permissions, date ranges, etc.
            
            // Check team access
            if ($document->team_id && !$userContext['is_super_admin']) {
                if (!$userContext['has_team_access'] || $userContext['current_team_id'] !== $document->team_id) {
                    return false;
                }
            }

            // Check union access
            if ($document->union_id && !$userContext['is_super_admin']) {
                if (!$userContext['has_union_access'] || $userContext['current_union_id'] !== $document->union_id) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * Enhance results with graph database relationships
     */
    protected function enhanceWithGraphData($documents, string $query, int $limit)
    {
        $enhancedResults = [];

        foreach ($documents->take($limit) as $document) {
            $enhancedResult = [
                'document' => $document,
                'content_preview' => Str::limit($document->content, 300),
                'relevance_score' => $this->calculateRelevanceScore($document->content, $query),
                'related_documents' => [],
                'graph_context' => [],
            ];

            // Get related documents from graph database
            try {
                $relatedDocs = $this->neo4jService->findRelatedDocuments(
                    $document->document_path,
                    3 // Limit related documents
                );
                $enhancedResult['related_documents'] = $relatedDocs;
            } catch (\Exception $e) {
                Log::warning('Failed to fetch graph relationships', [
                    'document_id' => $document->id,
                    'error' => $e->getMessage()
                ]);
            }

            $enhancedResults[] = $enhancedResult;
        }

        // Sort by relevance score
        usort($enhancedResults, function ($a, $b) {
            return $b['relevance_score'] <=> $a['relevance_score'];
        });

        return $enhancedResults;
    }

    /**
     * Calculate relevance score between document content and query
     */
    protected function calculateRelevanceScore(string $content, string $query): float
    {
        $queryWords = str_word_count(strtolower($query), 1);
        $contentWords = str_word_count(strtolower($content), 1);
        
        $matches = array_intersect($queryWords, $contentWords);
        $score = count($matches) / max(count($queryWords), 1);
        
        return round($score, 3);
    }

    /**
     * Synthesize search results using AI
     */
    protected function synthesizeResults(string $query, array $results, array $userContext, bool $includeContext): array
    {
        if (empty($results)) {
            return [
                'answer' => "I couldn't find any relevant documents for your query.",
                'sources' => [],
                'confidence' => 0.0,
            ];
        }

        // Prepare context for AI synthesis
        $contextText = '';
        $sources = [];

        foreach ($results as $result) {
            $document = $result['document'];
            $contextText .= "Document: {$document->document_path}\n";
            $contextText .= "Content: {$result['content_preview']}\n";
            $contextText .= "Type: {$document->document_type}\n\n";
            
            $sources[] = [
                'document_path' => $document->document_path,
                'document_type' => $document->document_type,
                'relevance_score' => $result['relevance_score'],
                'content_preview' => $result['content_preview'],
            ];
        }

        // Build synthesis prompt
        $prompt = $this->buildSynthesisPrompt($query, $contextText, $userContext, $includeContext);

        // Generate AI synthesis
        $response = $this->openAIService->createChatCompletion([
            [
                'role' => 'system',
                'content' => $prompt
            ],
            [
                'role' => 'user',
                'content' => "Query: {$query}\n\nRelevant documents:\n{$contextText}"
            ]
        ], [
            'max_tokens' => 500,
            'temperature' => 0.3, // Lower temperature for more factual responses
        ]);

        $confidence = $this->calculateConfidenceScore($results, $response);

        return [
            'answer' => $response['content'],
            'sources' => $sources,
            'confidence' => $confidence,
            'token_usage' => $response['usage'] ?? null,
        ];
    }

    /**
     * Build synthesis prompt for AI
     */
    protected function buildSynthesisPrompt(string $query, string $context, array $userContext, bool $includeContext): string
    {
        $prompt = "You are an AI assistant helping users find information from their document database. ";
        $prompt .= "Based on the provided documents, answer the user's query accurately and concisely.\n\n";
        
        $prompt .= "GUIDELINES:\n";
        $prompt .= "- Base your answer only on the provided document content\n";
        $prompt .= "- Be specific and reference document sources when relevant\n";
        $prompt .= "- If information is incomplete or unclear, acknowledge this\n";
        $prompt .= "- Keep responses under 300 words\n";
        $prompt .= "- Use a professional but friendly tone\n";
        $prompt .= "- Have a natural conversation with the user and avoid excessive menu options\n";
        
        if ($includeContext) {
            $prompt .= "- Include relevant context and details from the documents\n";
        } else {
            $prompt .= "- Provide a concise summary without extensive details\n";
        }
        
        // Add locale-specific instructions
        $locale = $userContext['locale'] ?? 'en';
        if ($locale === 'fr') {
            $prompt .= "- IMPORTANT: You MUST respond ONLY in French. Do not mix any English words or phrases. Use proper French terminology for condominium management.\n";
        } else {
            $prompt .= "- IMPORTANT: You MUST respond ONLY in English. Use clear, professional English terminology.\n";
        }
        
        $prompt .= "\nUSER CONTEXT:\n";
        $prompt .= "- User type: authenticated user\n";
        $prompt .= "- Current team: {$userContext['current_team']}\n";
        $prompt .= "- Access level: " . ($userContext['is_super_admin'] ? 'administrator' : 'standard user') . "\n";
        $prompt .= "- Language preference: " . ($locale === 'fr' ? 'French' : 'English') . "\n";
        
        return $prompt;
    }

    /**
     * Calculate confidence score for the synthesis
     */
    protected function calculateConfidenceScore(array $results, array $aiResponse): float
    {
        if (empty($results)) {
            return 0.0;
        }

        // Base confidence on relevance scores and number of results
        $avgRelevance = collect($results)->avg('relevance_score');
        $resultCount = count($results);
        $maxResults = 5;

        // Higher confidence with more relevant results
        $confidence = ($avgRelevance * 0.7) + (min($resultCount, $maxResults) / $maxResults * 0.3);

        return round($confidence, 2);
    }

    /**
     * Build the final search response
     */
    protected function buildSearchResponse(string $query, array $synthesis, array $results, array $performance): array
    {
        $message = $synthesis['answer'];
        
        if ($synthesis['confidence'] < 0.5) {
            $message .= "\n\n⚠️ *Note: I have limited confidence in this answer. Please verify the information or contact support for clarification.*";
        }
        
        if (!empty($synthesis['sources'])) {
            $message .= "\n\n📁 **Sources:**";
            foreach (array_slice($synthesis['sources'], 0, 3) as $source) { // Show top 3 sources
                $message .= "\n• " . basename($source['document_path']) . " (" . ucfirst(str_replace('_', ' ', $source['document_type'])) . ")";
            }
        }

        $options = [];

        if ($synthesis['confidence'] < 0.5) {
            $options = ['Try Different Search', 'Contact Support'];
        }

        return $this->createSuccessResponse(
            $message,
            [
                'query' => $query,
                'results_count' => count($results),
                'confidence_score' => $synthesis['confidence'],
                'sources' => $synthesis['sources'],
                'performance' => $performance,
                'token_usage' => $synthesis['token_usage'],
            ],
            $options
        );
    }

    public function getExampleUsage(): array
    {
        return [
            'description' => 'Search documents using AI-powered semantic search',
            'parameters' => [
                'query' => 'financial reports for Q3 2024',
                'document_type' => 'financial_document',
                'limit' => 5,
                'include_context' => true
            ],
            'usage' => 'TOOL_CALL:document_search:{"query":"financial reports for Q3 2024","document_type":"financial_document","limit":5}'
        ];
    }
}
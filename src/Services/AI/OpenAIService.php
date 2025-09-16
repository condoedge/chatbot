<?php

namespace Condoedge\Chatbot\Services\AI;

use Condoedge\Chatbot\Services\AI\ChatbotAnalyticsService;
use Condoedge\Chatbot\Services\AI\CondoEdgeKnowledgeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use OpenAI\Client;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Exceptions\TransporterException;

class OpenAIService
{
    protected Client $client;
    protected $cache;
    protected array $config;
    protected ?ChatbotAnalyticsService $analyticsService;

    public function __construct(Client $client, $cache, ChatbotAnalyticsService $analyticsService = null)
    {
        $this->client = $client;
        $this->cache = $cache;
        $this->config = config('openai');
        $this->analyticsService = $analyticsService ?? app(ChatbotAnalyticsService::class);
    }

    /**
     * Generate embeddings for text content
     */
    public function createEmbedding(string $text, string $model = 'text-embedding-ada-002'): array
    {
        $cacheKey = 'openai_embedding_' . md5($text . $model);

        if (config('chatbot.cache_enabled') && $this->cache->has($cacheKey)) {
            return $this->cache->get($cacheKey);
        }

        try {
            $response = $this->client->embeddings()->create([
                'model' => $model,
                'input' => $text,
            ]);

            $embedding = $response->embeddings[0]->embedding;

            if (config('chatbot.cache_enabled')) {
                $this->cache->put($cacheKey, $embedding, config('chatbot.cache_ttl'));
            }

            $this->logUsage('embedding', $response->usage->totalTokens);

            return $embedding;

        } catch (\TypeError $e) {
            Log::error('OpenAI embedding response format error - likely API returned error string instead of JSON', [
                'error' => $e->getMessage(),
                'text_length' => strlen($text),
                'model' => $model,
                'api_key_configured' => !empty($this->config['api_key']),
                'api_key_prefix' => substr($this->config['api_key'] ?? '', 0, 7) . '...'
            ]);

            throw new \Exception('OpenAI API returned invalid response format. Please check API key and quota.');

        } catch (TransporterException | ErrorException $e) {
            Log::error('OpenAI embedding creation failed', [
                'error' => $e->getMessage(),
                'text_length' => strlen($text),
                'model' => $model,
                'api_key_configured' => !empty($this->config['api_key'])
            ]);

            throw new \Exception('Failed to create embedding: ' . $e->getMessage());
        } catch (\Exception $e) {
            Log::error('Unexpected error during embedding creation', [
                'error' => $e->getMessage(),
                'error_type' => get_class($e),
                'text_length' => strlen($text),
                'model' => $model
            ]);

            throw new \Exception('Unexpected error during embedding creation: ' . $e->getMessage());
        }
    }

    /**
     * Generate chat completion
     */
    public function createChatCompletion(array $messages, array $options = []): array
    {
        $defaultOptions = [
            'model' => $this->config['model'],
            'max_tokens' => (int) $this->config['max_tokens'],
            'temperature' => (float) $this->config['temperature'],
            'messages' => $messages,
        ];

        $options = array_merge($defaultOptions, $options);

        try {
            $startTime = microtime(true);

            $response = $this->client->chat()->create($options);

            $responseTime = (microtime(true) - $startTime) * 1000;

            $result = [
                'content' => $response->choices[0]->message->content,
                'role' => $response->choices[0]->message->role,
                'finish_reason' => $response->choices[0]->finishReason,
                'usage' => [
                    'prompt_tokens' => $response->usage->promptTokens,
                    'completion_tokens' => $response->usage->completionTokens,
                    'total_tokens' => $response->usage->totalTokens,
                ],
                'response_time_ms' => $responseTime,
            ];

            $this->logUsage('chat_completion', $response->usage->totalTokens, $responseTime);

            return $result;

        } catch (TransporterException | ErrorException $e) {
            Log::error('OpenAI chat completion failed', [
                'error' => $e->getMessage(),
                'messages' => $messages,
                'options' => $options
            ]);

            throw new \Exception('Failed to create chat completion: ' . $e->getMessage());
        }
    }

    /**
     * Generate text completion (legacy models)
     */
    public function createCompletion(string $prompt, array $options = []): array
    {
        $defaultOptions = [
            'model' => 'gpt-3.5-turbo-instruct',
            'prompt' => $prompt,
            'max_tokens' => $this->config['max_tokens'],
            'temperature' => $this->config['temperature'],
        ];

        $options = array_merge($defaultOptions, $options);

        try {
            $startTime = microtime(true);

            $response = $this->client->completions()->create($options);

            $responseTime = (microtime(true) - $startTime) * 1000;

            $result = [
                'text' => $response->choices[0]->text,
                'finish_reason' => $response->choices[0]->finishReason,
                'usage' => [
                    'prompt_tokens' => $response->usage->promptTokens,
                    'completion_tokens' => $response->usage->completionTokens,
                    'total_tokens' => $response->usage->totalTokens,
                ],
                'response_time_ms' => $responseTime,
            ];

            $this->logUsage('completion', $response->usage->totalTokens, $responseTime);

            return $result;

        } catch (TransporterException | ErrorException $e) {
            Log::error('OpenAI completion failed', [
                'error' => $e->getMessage(),
                'prompt' => $prompt,
                'options' => $options
            ]);

            throw new \Exception('Failed to create completion: ' . $e->getMessage());
        }
    }

    /**
     * Moderate content for safety
     */
    public function moderateContent(string $text): array
    {
        if (!($this->config['moderation']['enabled'] ?? false)) {
            return ['flagged' => false, 'categories' => []];
        }

        try {
            $response = $this->client->moderations()->create([
                'input' => $text,
            ]);

            $result = $response->results[0];

            // Handle different response formats
            $categories = [];
            $categoryScores = [];

            if (isset($result->categories)) {
                $categories = is_array($result->categories) ? $result->categories : $result->categories->toArray();
            }

            if (isset($result->categoryScores)) {
                $categoryScores = is_array($result->categoryScores) ? $result->categoryScores : $result->categoryScores->toArray();
            }

            return [
                'flagged' => $result->flagged ?? false,
                'categories' => $categories,
                'category_scores' => $categoryScores,
            ];

        } catch (TransporterException | ErrorException $e) {
            Log::error('OpenAI moderation failed', [
                'error' => $e->getMessage(),
                'text' => $text
            ]);

            // Return safe default on error
            return ['flagged' => false, 'categories' => []];
        }
    }

    /**
     * Check if the service is available
     */
    public function isAvailable(): bool
    {
        try {
            $this->client->completions()->create([
                'model' => 'gpt-3.5-turbo-instruct',
                'prompt' => 'test',
                'max_tokens' => 1
            ]);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Get token count estimate for text
     */
    public function estimateTokens(string $text): int
    {
        // Rough estimate: 1 token ≈ 4 characters for English text
        return intval(strlen($text) / 4);
    }

    /**
     * Log usage for analytics
     */
    protected function logUsage(string $operation, int $tokens, float $responseTime = null): void
    {
        if (!config('chatbot.monitoring.enabled')) {
            return;
        }

        $cost = $this->calculateCost($operation, $tokens);

        Log::info('OpenAI API Usage', [
            'operation' => $operation,
            'tokens' => $tokens,
            'cost' => $cost,
            'response_time_ms' => $responseTime,
            'timestamp' => now()->toISOString(),
        ]);
    }

    /**
     * Calculate estimated cost
     */
    protected function calculateCost(string $operation, int $tokens): float
    {
        // Approximate pricing
        $pricing = [
            'embedding' => 0.0001 / 1000, // $0.0001 per 1k tokens
            'chat_completion' => 0.002 / 1000, // $0.002 per 1k tokens (gpt-4o-mini)
            'completion' => 0.002 / 1000, // $0.002 per 1k tokens
        ];

        return ($pricing[$operation] ?? 0) * $tokens;
    }

    /**
     * Build system message for chatbot context
     */
    public function buildSystemMessage(string $userType, array $context = []): array
    {
        // Get knowledge service
        $knowledgeService = app(CondoEdgeKnowledgeService::class);

        $baseMessage = $this->config['system_messages'][$userType] ?? $this->config['system_messages']['authenticated'];

        // Add CondoEdge-specific knowledge
        $condoEdgeContext = $knowledgeService->getContextForUserType($userType, $context);

        $contextInfo = [];
        if (!empty($context['user_name'])) {
            $contextInfo[] = "User name: {$context['user_name']}";
        }
        if (!empty($context['team_name'])) {
            $contextInfo[] = "Team: {$context['team_name']}";
        }
        if (!empty($context['accessible_resources'])) {
            $contextInfo[] = "Available resources: " . implode(', ', $context['accessible_resources']);
        }

        // Build comprehensive system message
        $systemMessage = $baseMessage;

        // Add CondoEdge knowledge base
        $systemMessage .= "\n\n" . $condoEdgeContext;

        if (!empty($contextInfo)) {
            $systemMessage .= "\n\nUser Context: " . implode(', ', $contextInfo);
        }

        return [
            'role' => 'system',
            'content' => $systemMessage
        ];
    }
}

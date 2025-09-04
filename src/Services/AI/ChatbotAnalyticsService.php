<?php

namespace Condoedge\Chatbot\Services\AI;

use App\Models\User;
use Condoedge\Chatbot\Models\ChatbotConversation;
use Condoedge\Chatbot\Models\ChatbotAnalytic;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ChatbotAnalyticsService
{
    protected array $config;

    public function __construct()
    {
        $this->config = config('chatbot.analytics', []);
    }

    /**
     * Create or update a conversation record
     */
    public function createOrUpdateConversation(
        string $sessionId,
        ?User $user = null,
        string $type = 'guest',
        array $context = [],
        array $metadata = []
    ): ChatbotConversation {
        return ChatbotConversation::updateOrCreate(
            ['session_id' => $sessionId],
            [
                'user_id' => $user?->id,
                'type' => $type,
                'context' => $context,
                'metadata' => $metadata,
                'current_step' => 'active',
                'last_activity' => now(),
            ]
        );
    }

    /**
     * Log a conversation message
     */
    public function logMessage(
        string $sessionId,
        string $role,
        string $content,
        ?User $user = null,
        array $metadata = []
    ): void {
        if (!$this->isEnabled()) {
            return;
        }

        try {
            $conversation = $this->getOrCreateConversation($sessionId, $user);
            $conversation->addMessage($role, $content, $metadata);

            // Log analytics event
            $this->logEvent(
                sessionId: $sessionId,
                eventType: 'message',
                eventData: [
                    'role' => $role,
                    'content_length' => strlen($content),
                    'metadata' => $metadata,
                ],
                user: $user
            );

        } catch (\Exception $e) {
            Log::error('Failed to log conversation message', [
                'session_id' => $sessionId,
                'role' => $role,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Log AI response with performance metrics
     */
    public function logAIResponse(
        string $sessionId,
        array $aiResponse,
        ?User $user = null,
        ?string $toolUsed = null,
        int $responseTimeMs = null
    ): void {
        if (!$this->isEnabled()) {
            return;
        }

        try {
            $usage = $aiResponse['usage'] ?? [];
            $tokenUsage = $usage['total_tokens'] ?? 0;
            $cost = $this->calculateResponseCost($aiResponse);

            $this->logEvent(
                sessionId: $sessionId,
                eventType: 'response',
                eventData: [
                    'ai_model' => $aiResponse['model'] ?? 'unknown',
                    'finish_reason' => $aiResponse['finish_reason'] ?? null,
                    'usage' => $usage,
                    'ai_powered' => true,
                ],
                responseTimeMs: $responseTimeMs,
                tokenUsage: $tokenUsage,
                cost: $cost,
                toolUsed: $toolUsed,
                user: $user
            );

        } catch (\Exception $e) {
            Log::error('Failed to log AI response', [
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Log tool usage
     */
    public function logToolUsage(
        string $sessionId,
        string $toolName,
        array $parameters,
        array $result,
        ?User $user = null,
        int $executionTimeMs = null
    ): void {
        if (!$this->isEnabled()) {
            return;
        }

        try {
            $this->logEvent(
                sessionId: $sessionId,
                eventType: 'tool_call',
                eventData: [
                    'tool_name' => $toolName,
                    'parameters' => $parameters,
                    'success' => $result['success'] ?? false,
                    'result_type' => $result['type'] ?? 'unknown',
                ],
                responseTimeMs: $executionTimeMs,
                toolUsed: $toolName,
                user: $user
            );

        } catch (\Exception $e) {
            Log::error('Failed to log tool usage', [
                'session_id' => $sessionId,
                'tool_name' => $toolName,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Log an error event
     */
    public function logError(
        string $sessionId,
        string $errorType,
        string $errorMessage,
        ?User $user = null,
        array $context = []
    ): void {
        if (!$this->isEnabled()) {
            return;
        }

        try {
            $this->logEvent(
                sessionId: $sessionId,
                eventType: 'error',
                eventData: [
                    'error_type' => $errorType,
                    'context' => $context,
                ],
                errorMessage: $errorMessage,
                user: $user
            );

        } catch (\Exception $e) {
            Log::error('Failed to log error event', [
                'session_id' => $sessionId,
                'error_type' => $errorType,
                'original_error' => $errorMessage,
                'logging_error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Log a general event
     */
    public function logEvent(
        string $sessionId,
        string $eventType,
        array $eventData = [],
        ?User $user = null,
        ?int $responseTimeMs = null,
        ?int $tokenUsage = null,
        ?float $cost = null,
        ?string $toolUsed = null,
        ?string $errorMessage = null
    ): void {
        if (!$this->isEnabled()) {
            return;
        }

        try {
            ChatbotAnalytic::create([
                'session_id' => $sessionId,
                'user_id' => $user?->id,
                'event_type' => $eventType,
                'event_data' => $eventData,
                'response_time_ms' => $responseTimeMs,
                'token_usage' => $tokenUsage,
                'cost' => $cost,
                'tool_used' => $toolUsed,
                'error_message' => $errorMessage,
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to create analytics record', [
                'session_id' => $sessionId,
                'event_type' => $eventType,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Get conversation analytics for a session
     */
    public function getSessionAnalytics(string $sessionId): array
    {
        $conversation = ChatbotConversation::where('session_id', $sessionId)->first();
        
        if (!$conversation) {
            return ['error' => 'Conversation not found'];
        }

        $analytics = ChatbotAnalytic::where('session_id', $sessionId)->get();

        return [
            'session_id' => $sessionId,
            'user_id' => $conversation->user_id,
            'type' => $conversation->type,
            'message_count' => $conversation->getMessageCount(),
            'total_events' => $analytics->count(),
            'total_tokens' => $analytics->sum('token_usage'),
            'total_cost' => $analytics->sum('cost'),
            'avg_response_time' => $analytics->avg('response_time_ms'),
            'tools_used' => $analytics->whereNotNull('tool_used')->pluck('tool_used')->unique()->values()->toArray(),
            'error_count' => $analytics->whereNotNull('error_message')->count(),
            'duration_minutes' => $conversation->created_at->diffInMinutes($conversation->last_activity),
            'events_by_type' => $analytics->groupBy('event_type')->map->count()->toArray(),
        ];
    }

    /**
     * Get user analytics
     */
    public function getUserAnalytics(User $user, int $days = 30): array
    {
        $startDate = now()->subDays($days);
        
        $conversations = ChatbotConversation::where('user_id', $user->id)
            ->where('updated_at', '>=', $startDate)
            ->get();

        $analytics = ChatbotAnalytic::where('user_id', $user->id)
            ->where('created_at', '>=', $startDate)
            ->get();

        return [
            'user_id' => $user->id,
            'period_days' => $days,
            'total_conversations' => $conversations->count(),
            'total_messages' => $conversations->sum(fn($c) => $c->getMessageCount()),
            'total_events' => $analytics->count(),
            'total_tokens' => $analytics->sum('token_usage'),
            'total_cost' => $analytics->sum('cost'),
            'avg_response_time' => $analytics->avg('response_time_ms'),
            'most_used_tools' => $analytics->whereNotNull('tool_used')
                ->groupBy('tool_used')
                ->map->count()
                ->sortDesc()
                ->take(5)
                ->toArray(),
            'error_rate' => $analytics->count() > 0 
                ? round(($analytics->whereNotNull('error_message')->count() / $analytics->count()) * 100, 2)
                : 0,
        ];
    }

    /**
     * Get global analytics
     */
    public function getGlobalAnalytics(int $days = 30): array
    {
        $startDate = now()->subDays($days);

        $conversations = ChatbotConversation::where('updated_at', '>=', $startDate)->get();
        $analytics = ChatbotAnalytic::where('created_at', '>=', $startDate)->get();

        return [
            'period_days' => $days,
            'total_conversations' => $conversations->count(),
            'unique_users' => $conversations->whereNotNull('user_id')->pluck('user_id')->unique()->count(),
            'guest_conversations' => $conversations->where('type', 'guest')->count(),
            'authenticated_conversations' => $conversations->where('type', 'authenticated')->count(),
            'total_messages' => $conversations->sum(fn($c) => $c->getMessageCount()),
            'total_events' => $analytics->count(),
            'total_tokens' => $analytics->sum('token_usage'),
            'total_cost' => $analytics->sum('cost'),
            'avg_response_time' => $analytics->avg('response_time_ms'),
            'most_popular_tools' => ChatbotAnalytic::getPopularTools($days),
            'events_by_type' => $analytics->groupBy('event_type')->map->count()->toArray(),
            'error_rate' => $analytics->count() > 0 
                ? round(($analytics->whereNotNull('error_message')->count() / $analytics->count()) * 100, 2)
                : 0,
            'daily_usage' => $analytics->groupBy(fn($item) => $item->created_at->toDateString())
                ->map->count()
                ->toArray(),
        ];
    }

    /**
     * Clean up old conversation data
     */
    public function cleanupOldData(int $daysToKeep = 90): int
    {
        $cutoffDate = now()->subDays($daysToKeep);
        
        $deletedAnalytics = ChatbotAnalytic::where('created_at', '<', $cutoffDate)->delete();
        $deletedConversations = ChatbotConversation::where('updated_at', '<', $cutoffDate)->delete();

        Log::info('Cleaned up old chatbot data', [
            'days_to_keep' => $daysToKeep,
            'deleted_analytics' => $deletedAnalytics,
            'deleted_conversations' => $deletedConversations,
        ]);

        return $deletedAnalytics + $deletedConversations;
    }

    /**
     * Calculate cost for AI response
     */
    protected function calculateResponseCost(array $aiResponse): float
    {
        $usage = $aiResponse['usage'] ?? [];
        $model = $aiResponse['model'] ?? 'gpt-4o-mini';
        
        // Rough pricing estimates (as of 2024)
        $pricing = [
            'gpt-4o-mini' => [
                'input' => 0.00015 / 1000,  // $0.00015 per 1K input tokens
                'output' => 0.0006 / 1000,  // $0.0006 per 1K output tokens
            ],
            'gpt-4o' => [
                'input' => 0.005 / 1000,
                'output' => 0.015 / 1000,
            ],
            'text-embedding-ada-002' => [
                'input' => 0.0001 / 1000,
                'output' => 0,
            ],
        ];

        $modelPricing = $pricing[$model] ?? $pricing['gpt-4o-mini'];
        
        $inputCost = ($usage['prompt_tokens'] ?? 0) * $modelPricing['input'];
        $outputCost = ($usage['completion_tokens'] ?? 0) * $modelPricing['output'];

        return round($inputCost + $outputCost, 6);
    }

    /**
     * Get or create conversation record
     */
    protected function getOrCreateConversation(string $sessionId, ?User $user = null): ChatbotConversation
    {
        return ChatbotConversation::firstOrCreate(
            ['session_id' => $sessionId],
            [
                'user_id' => $user?->id,
                'type' => $user ? 'authenticated' : 'guest',
                'context' => [],
                'conversation_history' => [],
                'current_step' => 'active',
                'metadata' => [],
                'last_activity' => now(),
            ]
        );
    }

    /**
     * Check if analytics logging is enabled
     */
    protected function isEnabled(): bool
    {
        return $this->config['enabled'] ?? config('chatbot.monitoring.enabled', true);
    }
}
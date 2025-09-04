<?php

namespace Condoedge\Chatbot\Services\AI;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ConversationContextService
{
    protected const CONTEXT_CACHE_PREFIX = 'chatbot_context_';
    protected const CONTEXT_TTL = 1440; // 24 hours in minutes

    /**
     * Store conversation context with persistence
     */
    public function storeContext(string $sessionId, array $context): void
    {
        $cacheKey = self::CONTEXT_CACHE_PREFIX . $sessionId;
        
        // Add timestamp
        $context['last_updated'] = now()->toISOString();
        $context['created_at'] = $context['created_at'] ?? now()->toISOString();
        
        // Store in cache with extended TTL for important contexts
        Cache::put($cacheKey, $context, now()->addMinutes(self::CONTEXT_TTL));
        
        // Optionally store in database for longer persistence
        if ($this->shouldPersistToDatabase($context)) {
            $this->persistToDatabase($sessionId, $context);
        }
    }

    /**
     * Retrieve conversation context
     */
    public function getContext(string $sessionId): array
    {
        $cacheKey = self::CONTEXT_CACHE_PREFIX . $sessionId;
        
        $context = Cache::get($cacheKey, []);
        
        // If not in cache, try to load from database
        if (empty($context)) {
            $context = $this->loadFromDatabase($sessionId);
            if (!empty($context)) {
                // Restore to cache
                Cache::put($cacheKey, $context, now()->addMinutes(self::CONTEXT_TTL));
            }
        }
        
        return $context;
    }

    /**
     * Update context with new information
     */
    public function updateContext(string $sessionId, array $updates): array
    {
        $context = $this->getContext($sessionId);
        
        // Merge updates
        $context = array_merge($context, $updates);
        
        // Store updated context
        $this->storeContext($sessionId, $context);
        
        return $context;
    }

    /**
     * Add message to conversation history
     */
    public function addMessage(string $sessionId, string $role, string $content, array $metadata = []): void
    {
        $context = $this->getContext($sessionId);
        
        $message = [
            'role' => $role,
            'content' => $content,
            'timestamp' => now()->toISOString(),
            'metadata' => $metadata
        ];
        
        $context['messages'] = $context['messages'] ?? [];
        $context['messages'][] = $message;
        
        // Limit message history
        $maxMessages = config('chatbot.conversation.context_window', 10) * 2;
        if (count($context['messages']) > $maxMessages) {
            $context['messages'] = array_slice($context['messages'], -$maxMessages);
        }
        
        $this->storeContext($sessionId, $context);
    }

    /**
     * Get conversation history formatted for AI
     */
    public function getFormattedHistory(string $sessionId, int $limit = null): array
    {
        $context = $this->getContext($sessionId);
        $messages = $context['messages'] ?? [];
        
        if ($limit) {
            $messages = array_slice($messages, -$limit);
        }
        
        return array_map(function ($message) {
            return [
                'role' => $message['role'],
                'content' => $message['content']
            ];
        }, $messages);
    }

    /**
     * Set user preferences and context
     */
    public function setUserPreferences(string $sessionId, User $user = null, array $preferences = []): void
    {
        $context = $this->getContext($sessionId);
        
        if ($user) {
            $context['user_id'] = $user->id;
            $context['user_name'] = $user->name;
        }
        
        $context['preferences'] = array_merge($context['preferences'] ?? [], $preferences);
        
        $this->storeContext($sessionId, $context);
    }

    /**
     * Set conversation topic and intent
     */
    public function setConversationTopic(string $sessionId, string $topic, string $intent = null): void
    {
        $context = $this->getContext($sessionId);
        
        $context['current_topic'] = $topic;
        if ($intent) {
            $context['intent'] = $intent;
        }
        
        $this->storeContext($sessionId, $context);
    }

    /**
     * Track conversation quality and satisfaction
     */
    public function recordFeedback(string $sessionId, string $type, $value, array $metadata = []): void
    {
        $context = $this->getContext($sessionId);
        
        $context['feedback'] = $context['feedback'] ?? [];
        $context['feedback'][] = [
            'type' => $type,
            'value' => $value,
            'timestamp' => now()->toISOString(),
            'metadata' => $metadata
        ];
        
        $this->storeContext($sessionId, $context);
    }

    /**
     * Clear conversation context
     */
    public function clearContext(string $sessionId): void
    {
        $cacheKey = self::CONTEXT_CACHE_PREFIX . $sessionId;
        Cache::forget($cacheKey);
        
        // Also clear from database if stored
        $this->clearFromDatabase($sessionId);
    }

    /**
     * Get conversation analytics
     */
    public function getConversationAnalytics(string $sessionId): array
    {
        $context = $this->getContext($sessionId);
        
        $messageCount = count($context['messages'] ?? []);
        $duration = null;
        
        if (!empty($context['created_at']) && !empty($context['last_updated'])) {
            $start = \Carbon\Carbon::parse($context['created_at']);
            $end = \Carbon\Carbon::parse($context['last_updated']);
            $duration = $end->diffInMinutes($start);
        }
        
        return [
            'message_count' => $messageCount,
            'duration_minutes' => $duration,
            'topics_discussed' => $context['topics'] ?? [],
            'user_satisfaction' => $this->calculateSatisfaction($context),
            'language_detected' => $context['language'] ?? 'unknown',
            'ai_powered_responses' => $context['ai_responses'] ?? 0,
            'fallback_responses' => $context['fallback_responses'] ?? 0
        ];
    }

    /**
     * Determine if context should be persisted to database
     */
    protected function shouldPersistToDatabase(array $context): bool
    {
        // Persist if conversation is longer than 5 messages or has important metadata
        return (count($context['messages'] ?? []) > 5) || 
               !empty($context['user_id']) || 
               !empty($context['feedback']);
    }

    /**
     * Persist context to database (implement based on your database schema)
     */
    protected function persistToDatabase(string $sessionId, array $context): void
    {
        try {
            // This would typically store in a conversations table
            Log::info('Persisting conversation context to database', [
                'session_id' => $sessionId,
                'message_count' => count($context['messages'] ?? []),
                'user_id' => $context['user_id'] ?? null
            ]);
            
            // Implement database storage here when needed
            // Example: Conversation::updateOrCreate(['session_id' => $sessionId], $context);
        } catch (\Exception $e) {
            Log::error('Failed to persist conversation context', [
                'session_id' => $sessionId,
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * Load context from database
     */
    protected function loadFromDatabase(string $sessionId): array
    {
        try {
            // Implement database loading here when needed
            // Example: return Conversation::where('session_id', $sessionId)->first()?->context ?? [];
            return [];
        } catch (\Exception $e) {
            Log::error('Failed to load conversation context from database', [
                'session_id' => $sessionId,
                'error' => $e->getMessage()
            ]);
            return [];
        }
    }

    /**
     * Clear context from database
     */
    protected function clearFromDatabase(string $sessionId): void
    {
        try {
            // Implement database clearing here when needed
            // Example: Conversation::where('session_id', $sessionId)->delete();
        } catch (\Exception $e) {
            Log::error('Failed to clear conversation context from database', [
                'session_id' => $sessionId,
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * Calculate user satisfaction based on feedback
     */
    protected function calculateSatisfaction(array $context): ?float
    {
        $feedback = $context['feedback'] ?? [];
        
        if (empty($feedback)) {
            return null;
        }
        
        $satisfactionFeedback = array_filter($feedback, function ($item) {
            return $item['type'] === 'satisfaction';
        });
        
        if (empty($satisfactionFeedback)) {
            return null;
        }
        
        $total = array_sum(array_column($satisfactionFeedback, 'value'));
        return $total / count($satisfactionFeedback);
    }
}
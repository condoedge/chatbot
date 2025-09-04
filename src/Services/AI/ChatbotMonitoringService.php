<?php

namespace Condoedge\Chatbot\Services\AI;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Models\User;

class ChatbotMonitoringService
{
    protected array $config;

    public function __construct()
    {
        $this->config = config('chatbot.monitoring', []);
    }

    /**
     * Log conversation metrics
     */
    public function logConversation(array $data): void
    {
        if (!($this->config['enabled'] ?? true)) {
            return;
        }

        $metrics = [
            'user_id' => $data['user_id'] ?? null,
            'session_id' => $data['session_id'] ?? null,
            'message_type' => $data['message_type'] ?? 'unknown',
            'ai_powered' => $data['ai_powered'] ?? false,
            'tool_used' => $data['tool_used'] ?? null,
            'response_time_ms' => $data['response_time_ms'] ?? null,
            'token_usage' => $data['token_usage'] ?? null,
            'error_occurred' => $data['error_occurred'] ?? false,
            'error_type' => $data['error_type'] ?? null,
            'timestamp' => now()->toISOString(),
        ];

        // Log to Laravel logs
        Log::info('Chatbot conversation metrics', $metrics);

        // Update real-time statistics
        $this->updateStatistics($metrics);

        // Store detailed metrics if enabled
        if ($this->config['store_detailed_metrics'] ?? false) {
            $this->storeDetailedMetrics($metrics, $data);
        }
    }

    /**
     * Log system performance metrics
     */
    public function logSystemMetrics(array $metrics): void
    {
        if (!($this->config['enabled'] ?? true)) {
            return;
        }

        $systemMetrics = [
            'openai_available' => $metrics['openai_available'] ?? false,
            'neo4j_available' => $metrics['neo4j_available'] ?? false,
            'qdrant_available' => $metrics['qdrant_available'] ?? false,
            'active_sessions' => $metrics['active_sessions'] ?? 0,
            'memory_usage_mb' => memory_get_usage(true) / 1024 / 1024,
            'timestamp' => now()->toISOString(),
        ];

        Log::info('Chatbot system metrics', $systemMetrics);

        // Cache current system status
        Cache::put('chatbot_system_status', $systemMetrics, now()->addMinutes(5));
    }

    /**
     * Log error with context
     */
    public function logError(string $component, \Exception $e, array $context = []): void
    {
        $errorData = [
            'component' => $component,
            'error_class' => get_class($e),
            'error_message' => $e->getMessage(),
            'error_code' => $e->getCode(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString(),
            'context' => $context,
            'timestamp' => now()->toISOString(),
        ];

        Log::error('Chatbot error', $errorData);

        // Track error frequency
        $this->trackErrorFrequency($component, get_class($e));

        // Alert if error rate is high
        $this->checkErrorThreshold($component);
    }

    /**
     * Get current system status
     */
    public function getSystemStatus(): array
    {
        $cached = Cache::get('chatbot_system_status', []);
        
        $status = [
            'overall_health' => 'healthy',
            'services' => [
                'orchestrator' => $this->checkServiceHealth('orchestrator'),
                'openai' => $this->checkServiceHealth('openai'),
                'neo4j' => $this->checkServiceHealth('neo4j'),
                'qdrant' => $this->checkServiceHealth('qdrant'),
            ],
            'metrics' => [
                'active_sessions' => $this->getActiveSessionCount(),
                'conversations_today' => $this->getConversationCount('today'),
                'errors_last_hour' => $this->getErrorCount('1 hour'),
                'avg_response_time_ms' => $this->getAverageResponseTime(),
            ],
            'last_updated' => $cached['timestamp'] ?? null,
        ];

        // Determine overall health
        $unhealthyServices = array_filter($status['services'], fn($health) => $health !== 'healthy');
        if (!empty($unhealthyServices)) {
            $status['overall_health'] = count($unhealthyServices) > 2 ? 'critical' : 'degraded';
        }

        return $status;
    }

    /**
     * Get conversation analytics
     */
    public function getAnalytics(string $period = '24h'): array
    {
        $cacheKey = "chatbot_analytics_{$period}";
        
        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $analytics = [
            'conversations' => [
                'total' => $this->getConversationCount($period),
                'ai_powered' => $this->getAIPoweredConversationCount($period),
                'with_tools' => $this->getToolUsageCount($period),
                'errors' => $this->getErrorCount($period),
            ],
            'users' => [
                'active' => $this->getActiveUserCount($period),
                'new' => $this->getNewUserCount($period),
            ],
            'performance' => [
                'avg_response_time_ms' => $this->getAverageResponseTime($period),
                'p95_response_time_ms' => $this->getPercentileResponseTime(95, $period),
                'success_rate' => $this->getSuccessRate($period),
            ],
            'tools' => $this->getToolAnalytics($period),
        ];

        Cache::put($cacheKey, $analytics, now()->addMinutes(15));

        return $analytics;
    }

    /**
     * Update real-time statistics
     */
    protected function updateStatistics(array $metrics): void
    {
        $key = 'chatbot_stats_' . now()->format('Y-m-d-H');
        
        $stats = Cache::get($key, [
            'conversations' => 0,
            'ai_powered' => 0,
            'errors' => 0,
            'total_response_time' => 0,
            'response_count' => 0,
        ]);

        $stats['conversations']++;
        
        if ($metrics['ai_powered']) {
            $stats['ai_powered']++;
        }
        
        if ($metrics['error_occurred']) {
            $stats['errors']++;
        }
        
        if ($metrics['response_time_ms']) {
            $stats['total_response_time'] += $metrics['response_time_ms'];
            $stats['response_count']++;
        }

        Cache::put($key, $stats, now()->addHours(25));
    }

    /**
     * Store detailed metrics (for advanced analytics)
     */
    protected function storeDetailedMetrics(array $metrics, array $fullData): void
    {
        // This could write to a dedicated metrics table or time-series database
        // For now, we'll use Laravel's logs with structured data
        Log::info('Chatbot detailed metrics', [
            'metrics' => $metrics,
            'conversation_data' => [
                'user_input' => $fullData['user_input'] ?? null,
                'bot_response' => $fullData['bot_response'] ?? null,
                'tools_available' => $fullData['tools_available'] ?? [],
                'user_context' => $fullData['user_context'] ?? [],
            ]
        ]);
    }

    /**
     * Track error frequency for alerting
     */
    protected function trackErrorFrequency(string $component, string $errorClass): void
    {
        $key = "error_frequency_{$component}_{$errorClass}_" . now()->format('Y-m-d-H');
        $count = Cache::increment($key, 1);
        
        if ($count === 1) {
            Cache::put($key, 1, now()->addHours(25));
        }
    }

    /**
     * Check if error threshold is exceeded
     */
    protected function checkErrorThreshold(string $component): void
    {
        $threshold = $this->config['error_threshold'][$component] ?? 10;
        $key = "error_frequency_{$component}_*_" . now()->format('Y-m-d-H');
        
        // Sum all error types for this component in the current hour
        $totalErrors = 0;
        $pattern = str_replace('*', '', $key);
        
        // This is a simplified check - in production you'd want a more sophisticated approach
        for ($i = 0; $i < 10; $i++) {
            $testKey = $pattern . $i;
            $totalErrors += Cache::get($testKey, 0);
        }

        if ($totalErrors >= $threshold) {
            Log::alert('Chatbot high error rate detected', [
                'component' => $component,
                'error_count' => $totalErrors,
                'threshold' => $threshold,
                'hour' => now()->format('Y-m-d H:00'),
            ]);
        }
    }

    /**
     * Check individual service health
     */
    protected function checkServiceHealth(string $service): string
    {
        $cacheKey = "service_health_{$service}";
        
        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $health = 'unknown';
        
        try {
            switch ($service) {
                case 'orchestrator':
                    $orchestrator = app(ChatbotOrchestratorService::class);
                    $health = $orchestrator->isAvailable() ? 'healthy' : 'unhealthy';
                    break;
                    
                case 'openai':
                    $openai = app(OpenAIService::class);
                    $health = $openai->isAvailable() ? 'healthy' : 'unhealthy';
                    break;
                    
                case 'neo4j':
                    $neo4j = app(Neo4jService::class);
                    $health = $neo4j->isAvailable() ? 'healthy' : 'unhealthy';
                    break;
                    
                case 'qdrant':
                    $qdrant = app(QdrantService::class);
                    $health = $qdrant->isAvailable() ? 'healthy' : 'unhealthy';
                    break;
            }
        } catch (\Exception $e) {
            $health = 'unhealthy';
            Log::warning("Health check failed for {$service}", [
                'error' => $e->getMessage()
            ]);
        }

        Cache::put($cacheKey, $health, now()->addMinutes(2));
        
        return $health;
    }

    /**
     * Get active session count
     */
    protected function getActiveSessionCount(): int
    {
        // This would typically query your session storage
        // For now, return a placeholder
        return Cache::get('active_chatbot_sessions', 0);
    }

    /**
     * Get conversation count for period
     */
    protected function getConversationCount(string $period): int
    {
        // Implementation would depend on your metrics storage
        return 0;
    }

    /**
     * Get AI-powered conversation count
     */
    protected function getAIPoweredConversationCount(string $period): int
    {
        return 0;
    }

    /**
     * Get tool usage count
     */
    protected function getToolUsageCount(string $period): int
    {
        return 0;
    }

    /**
     * Get error count for period
     */
    protected function getErrorCount(string $period): int
    {
        return 0;
    }

    /**
     * Get active user count
     */
    protected function getActiveUserCount(string $period): int
    {
        return 0;
    }

    /**
     * Get new user count
     */
    protected function getNewUserCount(string $period): int
    {
        return 0;
    }

    /**
     * Get average response time
     */
    protected function getAverageResponseTime(string $period = null): float
    {
        return 0.0;
    }

    /**
     * Get percentile response time
     */
    protected function getPercentileResponseTime(int $percentile, string $period): float
    {
        return 0.0;
    }

    /**
     * Get success rate
     */
    protected function getSuccessRate(string $period): float
    {
        return 100.0;
    }

    /**
     * Get tool analytics
     */
    protected function getToolAnalytics(string $period): array
    {
        return [];
    }

    /**
     * Generate health report
     */
    public function generateHealthReport(): array
    {
        $status = $this->getSystemStatus();
        $analytics = $this->getAnalytics('24h');
        
        return [
            'report_generated_at' => now()->toISOString(),
            'system_status' => $status,
            'performance_metrics' => $analytics,
            'recommendations' => $this->generateRecommendations($status, $analytics),
        ];
    }

    /**
     * Generate recommendations based on metrics
     */
    protected function generateRecommendations(array $status, array $analytics): array
    {
        $recommendations = [];

        if ($status['overall_health'] !== 'healthy') {
            $recommendations[] = [
                'type' => 'health',
                'priority' => 'high',
                'message' => 'System health is degraded. Check service status.',
            ];
        }

        if (($analytics['performance']['success_rate'] ?? 100) < 95) {
            $recommendations[] = [
                'type' => 'performance',
                'priority' => 'medium',
                'message' => 'Success rate is below 95%. Review error logs.',
            ];
        }

        if (($analytics['performance']['avg_response_time_ms'] ?? 0) > 2000) {
            $recommendations[] = [
                'type' => 'performance',
                'priority' => 'medium',
                'message' => 'Average response time is above 2 seconds. Consider optimization.',
            ];
        }

        return $recommendations;
    }
}
<?php

namespace Condoedge\Chatbot\Console\Commands;

use Illuminate\Console\Command;
use Condoedge\Chatbot\Services\AI\ChatbotMonitoringService;
use Condoedge\Chatbot\Services\AI\ChatbotOrchestratorService;
use Condoedge\Chatbot\Services\AI\OpenAIService;
use Condoedge\Chatbot\Services\AI\Neo4jService;
use Condoedge\Chatbot\Services\AI\QdrantService;

class ChatbotHealthCheck extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'chatbot:health-check 
                            {--json : Output results in JSON format}
                            {--detailed : Show detailed diagnostics}
                            {--fix : Attempt to fix common issues}';

    /**
     * The console command description.
     */
    protected $description = 'Check the health status of all chatbot AI services';

    protected ChatbotMonitoringService $monitoringService;

    public function __construct(ChatbotMonitoringService $monitoringService)
    {
        parent::__construct();
        $this->monitoringService = $monitoringService;
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('🩺 Chatbot AI System Health Check');
        $this->newLine();

        $isJson = $this->option('json');
        $isDetailed = $this->option('detailed');
        $shouldFix = $this->option('fix');

        try {
            // Get comprehensive system status
            $status = $this->monitoringService->getSystemStatus();
            $analytics = $this->monitoringService->getAnalytics('1h');

            if ($isJson) {
                $this->line(json_encode([
                    'status' => $status,
                    'analytics' => $analytics,
                    'timestamp' => now()->toISOString()
                ], JSON_PRETTY_PRINT));
                return self::SUCCESS;
            }

            // Display status in table format
            $this->displaySystemStatus($status);
            
            if ($isDetailed) {
                $this->displayDetailedDiagnostics($status, $analytics);
            }

            // Attempt fixes if requested
            if ($shouldFix) {
                $this->attemptFixes($status);
            }

            // Overall result
            $overallResult = $this->determineOverallResult($status);
            
            $this->newLine();
            match($status['overall_health']) {
                'healthy' => $this->info('✅ System is healthy'),
                'degraded' => $this->warn('⚠️  System is degraded'),
                'critical' => $this->error('❌ System is in critical state'),
                default => $this->warn('❓ System health unknown')
            };

            return $overallResult;

        } catch (\Exception $e) {
            $this->error('❌ Health check failed: ' . $e->getMessage());
            
            if ($isDetailed) {
                $this->error('Error details: ' . $e->getTraceAsString());
            }

            return self::FAILURE;
        }
    }

    /**
     * Display system status in a table
     */
    protected function displaySystemStatus(array $status): void
    {
        $this->info('🔍 Service Status:');
        
        $serviceRows = [];
        foreach ($status['services'] as $service => $health) {
            $icon = match($health) {
                'healthy' => '✅',
                'unhealthy' => '❌',
                'degraded' => '⚠️',
                default => '❓'
            };
            
            $serviceRows[] = [
                ucfirst($service),
                $icon . ' ' . ucfirst($health)
            ];
        }

        $this->table(['Service', 'Status'], $serviceRows);

        $this->info('📊 Current Metrics:');
        $metricsRows = [
            ['Active Sessions', number_format($status['metrics']['active_sessions'])],
            ['Conversations Today', number_format($status['metrics']['conversations_today'])],
            ['Errors (Last Hour)', number_format($status['metrics']['errors_last_hour'])],
            ['Avg Response Time', $status['metrics']['avg_response_time_ms'] . 'ms'],
        ];

        $this->table(['Metric', 'Value'], $metricsRows);
    }

    /**
     * Display detailed diagnostics
     */
    protected function displayDetailedDiagnostics(array $status, array $analytics): void
    {
        $this->newLine();
        $this->info('🔬 Detailed Diagnostics:');

        // Test each service individually
        $this->testOrchestratorService();
        $this->testOpenAIService();
        $this->testNeo4jService();
        $this->testQdrantService();

        // Display analytics if available
        if (!empty($analytics)) {
            $this->newLine();
            $this->info('📈 Performance Analytics (Last Hour):');
            
            $analyticsRows = [
                ['Total Conversations', $analytics['conversations']['total'] ?? 0],
                ['AI-Powered', $analytics['conversations']['ai_powered'] ?? 0],
                ['Tool Usage', $analytics['conversations']['with_tools'] ?? 0],
                ['Success Rate', round($analytics['performance']['success_rate'] ?? 0, 2) . '%'],
                ['P95 Response Time', ($analytics['performance']['p95_response_time_ms'] ?? 0) . 'ms'],
            ];

            $this->table(['Metric', 'Value'], $analyticsRows);
        }
    }

    /**
     * Test orchestrator service
     */
    protected function testOrchestratorService(): void
    {
        $this->info('Testing Orchestrator Service...');
        
        try {
            $orchestrator = app(ChatbotOrchestratorService::class);
            $status = $orchestrator->getStatus();
            
            $this->line("  • AI Enabled: " . ($status['ai_enabled'] ? '✅' : '❌'));
            $this->line("  • OpenAI Available: " . ($status['openai_available'] ? '✅' : '❌'));
            $this->line("  • Fallback Enabled: " . ($status['fallback_enabled'] ? '✅' : '❌'));
            $this->line("  • Tools Registered: " . $status['tools_registered']);
            $this->line("  • Available Tools: " . implode(', ', $status['available_tools']));
            
        } catch (\Exception $e) {
            $this->error("  ❌ Error: " . $e->getMessage());
        }
    }

    /**
     * Test OpenAI service
     */
    protected function testOpenAIService(): void
    {
        $this->info('Testing OpenAI Service...');
        
        try {
            $openai = app(OpenAIService::class);
            $available = $openai->isAvailable();
            
            $this->line("  • Service Available: " . ($available ? '✅' : '❌'));
            $this->line("  • API Key Configured: " . (config('openai.api_key') ? '✅' : '❌'));
            
            // Test embedding creation
            if ($available) {
                $startTime = microtime(true);
                $embedding = $openai->createEmbedding('test', 'text-embedding-ada-002');
                $responseTime = (microtime(true) - $startTime) * 1000;
                
                $this->line("  • Embedding Test: ✅ ({$responseTime}ms)");
                $this->line("  • Embedding Dimensions: " . count($embedding));
            }
            
        } catch (\Exception $e) {
            $this->error("  ❌ Error: " . $e->getMessage());
        }
    }

    /**
     * Test Neo4j service
     */
    protected function testNeo4jService(): void
    {
        $this->info('Testing Neo4j Service...');
        
        try {
            $neo4j = app(Neo4jService::class);
            $available = $neo4j->isAvailable();
            
            $this->line("  • Service Available: " . ($available ? '✅' : '❌'));
            
            if ($available) {
                $stats = $neo4j->getDatabaseStats();
                $this->line("  • Nodes: Users(" . ($stats['users'] ?? 0) . "), Teams(" . ($stats['teams'] ?? 0) . "), Documents(" . ($stats['documents'] ?? 0) . ")");
                $this->line("  • Relationships: " . ($stats['relationships'] ?? 0));
                
                // Test simple query
                $startTime = microtime(true);
                $result = $neo4j->executeQuery('RETURN 1 as test');
                $responseTime = (microtime(true) - $startTime) * 1000;
                
                $this->line("  • Query Test: ✅ ({$responseTime}ms)");
            }
            
        } catch (\Exception $e) {
            $this->error("  ❌ Error: " . $e->getMessage());
        }
    }

    /**
     * Test Qdrant service
     */
    protected function testQdrantService(): void
    {
        $this->info('Testing Qdrant Service...');
        
        try {
            $qdrant = app(QdrantService::class);
            $available = $qdrant->isAvailable();
            
            $this->line("  • Service Available: " . ($available ? '✅' : '❌'));
            
            if ($available) {
                $collections = $qdrant->listCollections();
                $this->line("  • Collections: " . count($collections));
                
                // Test collection stats if available
                if (!empty($collections)) {
                    foreach ($collections as $collection) {
                        $collectionName = is_array($collection) ? $collection['name'] ?? 'unknown' : $collection;
                        $info = $qdrant->getCollectionInfo($collectionName);
                        $this->line("    - {$collectionName}: " . ($info['vectors_count'] ?? 0) . " vectors");
                    }
                }
            }
            
        } catch (\Exception $e) {
            $this->error("  ❌ Error: " . $e->getMessage());
        }
    }

    /**
     * Attempt to fix common issues
     */
    protected function attemptFixes(array $status): void
    {
        $this->newLine();
        $this->info('🔧 Attempting to fix common issues...');

        $fixesApplied = 0;

        // Clear caches if there are issues
        if ($status['overall_health'] !== 'healthy') {
            $this->info('  • Clearing chatbot caches...');
            try {
                \Artisan::call('cache:clear', ['--tags' => ['chatbot']]);
                $this->line('    ✅ Caches cleared');
                $fixesApplied++;
            } catch (\Exception $e) {
                $this->error('    ❌ Failed to clear caches: ' . $e->getMessage());
            }
        }

        // Re-initialize Neo4j database if service is available but empty
        if ($status['services']['neo4j'] === 'healthy') {
            try {
                $neo4j = app(Neo4jService::class);
                $stats = $neo4j->getDatabaseStats();
                
                if (($stats['users'] ?? 0) === 0 && ($stats['teams'] ?? 0) === 0) {
                    $this->info('  • Re-initializing Neo4j database...');
                    $neo4j->initializeDatabase();
                    $this->line('    ✅ Database initialized');
                    $fixesApplied++;
                }
            } catch (\Exception $e) {
                $this->error('    ❌ Failed to initialize Neo4j: ' . $e->getMessage());
            }
        }

        // Test OpenAI connection and suggest fixes
        if ($status['services']['openai'] !== 'healthy') {
            $this->warn('  • OpenAI service is unhealthy. Check:');
            $this->line('    - API key configuration in .env file');
            $this->line('    - Network connectivity');
            $this->line('    - API quota limits');
        }

        if ($fixesApplied === 0) {
            $this->info('  • No automatic fixes available');
        } else {
            $this->info("  ✅ Applied {$fixesApplied} fixes");
        }
    }

    /**
     * Determine overall result code
     */
    protected function determineOverallResult(array $status): int
    {
        return match($status['overall_health']) {
            'healthy' => self::SUCCESS,
            'degraded' => self::SUCCESS, // Still operational
            'critical' => self::FAILURE,
            default => self::FAILURE
        };
    }
}
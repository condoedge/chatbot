<?php

namespace Condoedge\Chatbot\Providers;

use Illuminate\Support\ServiceProvider;
use OpenAI\Laravel\Facades\OpenAI;
use Qdrant\Config;
use Qdrant\Http\Builder;
use Qdrant\Qdrant;
use Laudis\Neo4j\ClientBuilder;
use Laudis\Neo4j\Authentication\Authenticate;

class ChatbotAIServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        // Register OpenAI client
        $this->app->singleton('openai', function ($app) {
            $client = \OpenAI::client(config('openai.api_key'));
            
            // Handle SSL certificate issues in development
            if (app()->environment('local')) {
                $client = \OpenAI::factory()
                    ->withApiKey(config('openai.api_key'))
                    ->withHttpClient(new \GuzzleHttp\Client([
                        'verify' => false, // Only for development
                        'timeout' => config('openai.timeout', 30),
                    ]))
                    ->make();
            }
            
            return $client;
        });

        // Register Qdrant client
        $this->app->singleton('qdrant', function ($app) {
            $config = config('qdrant');
            $qdrantConfig = new Config($config['host'], $config['port']);
            
            if (!empty($config['api_key'])) {
                $qdrantConfig->setApiKey($config['api_key']);
            }
            
            $builder = new Builder();
            $httpClient = $builder->build($qdrantConfig);
            
            return new Qdrant($httpClient);
        });

        // Register Neo4j client
        $this->app->singleton('neo4j', function ($app) {
            $config = config('neo4j');
            $uri = sprintf(
                '%s://%s:%s',
                $config['connection']['scheme'],
                $config['host'],
                $config['port']
            );

            return ClientBuilder::create()
                ->withDriver($config['connection']['scheme'], $uri, 
                    Authenticate::basic($config['username'], $config['password'])
                )
                ->build();
        });

        // Register AI services
        $this->app->bind(\Condoedge\Chatbot\Services\AI\OpenAIService::class, function ($app) {
            return new \Condoedge\Chatbot\Services\AI\OpenAIService(
                $app->make('openai'),
                $app['cache']
            );
        });

        $this->app->bind(\Condoedge\Chatbot\Services\AI\QdrantService::class, function ($app) {
            return new \Condoedge\Chatbot\Services\AI\QdrantService(
                $app->make('qdrant'),
                $app['cache']
            );
        });

        $this->app->bind(\Condoedge\Chatbot\Services\AI\Neo4jService::class, function ($app) {
            return new \Condoedge\Chatbot\Services\AI\Neo4jService(
                $app->make('neo4j'),
                $app['cache']
            );
        });

        $this->app->bind(\Condoedge\Chatbot\Services\AI\ToolRegistryService::class, function ($app) {
            return new \Condoedge\Chatbot\Services\AI\ToolRegistryService(
                $app->make(\Condoedge\Chatbot\Services\OdooApiService::class),
                $app->make(\Condoedge\Chatbot\Services\AI\OpenAIService::class),
                $app->make(\Condoedge\Chatbot\Services\AI\QdrantService::class),
                $app->make(\Condoedge\Chatbot\Services\AI\Neo4jService::class),
                $app->make(\Condoedge\Chatbot\Services\ChatbotPermissionService::class)
            );
        });

        $this->app->bind(\Condoedge\Chatbot\Services\AI\ChatbotMonitoringService::class, function ($app) {
            return new \Condoedge\Chatbot\Services\AI\ChatbotMonitoringService();
        });

        $this->app->bind(\Condoedge\Chatbot\Services\AI\ChatbotAnalyticsService::class, function ($app) {
            return new \Condoedge\Chatbot\Services\AI\ChatbotAnalyticsService();
        });

        $this->app->bind(\Condoedge\Chatbot\Services\AI\ChatbotOrchestratorService::class, function ($app) {
            return new \Condoedge\Chatbot\Services\AI\ChatbotOrchestratorService(
                $app->make(\Condoedge\Chatbot\Services\AI\OpenAIService::class),
                $app->make(\Condoedge\Chatbot\Services\ChatbotPermissionService::class),
                $app->make(\Condoedge\Chatbot\Services\AI\ToolRegistryService::class),
                $app->make(\Condoedge\Chatbot\Services\AI\ChatbotMonitoringService::class),
                $app->make(\Condoedge\Chatbot\Services\AI\ChatbotAnalyticsService::class)
            );
        });
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // Publish configuration files
        $this->publishes([
            __DIR__.'/../../config/openai.php' => config_path('openai.php'),
            __DIR__.'/../../config/qdrant.php' => config_path('qdrant.php'),
            __DIR__.'/../../config/neo4j.php' => config_path('neo4j.php'),
            __DIR__.'/../../config/chatbot.php' => config_path('chatbot.php'),
        ], 'chatbot-ai-config');
    }
}

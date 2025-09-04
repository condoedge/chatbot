<?php

namespace Condoedge\Chatbot\Tests\Unit\Services\AI;

use Tests\TestCase;
use Condoedge\Chatbot\Services\AI\ChatbotOrchestratorService;
use Condoedge\Chatbot\Services\AI\OpenAIService;
use Condoedge\Chatbot\Services\ChatbotPermissionService;
use Condoedge\Chatbot\Services\AI\ToolRegistryService;
use App\Models\User;
use Mockery\MockInterface;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;

class ChatbotOrchestratorServiceTest extends TestCase
{
    use WithFaker, DatabaseTransactions;

    protected ChatbotOrchestratorService $orchestrator;
    protected MockInterface $mockOpenAI;
    protected MockInterface $mockPermissionService;
    protected MockInterface $mockToolRegistry;
    protected User $testUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockOpenAI = $this->mock(OpenAIService::class);
        $this->mockPermissionService = $this->mock(ChatbotPermissionService::class);
        $this->mockToolRegistry = $this->mock(ToolRegistryService::class);

        $this->orchestrator = new ChatbotOrchestratorService(
            $this->mockOpenAI,
            $this->mockPermissionService,
            $this->mockToolRegistry
        );

        $this->testUser = User::factory()->create();
        
        // Clear any cache state for isolation
        Cache::flush();
    }
    
    protected function setupBasicAIMocks(): void
    {
        $userContext = [
            'user_type' => 'authenticated',
            'user_name' => $this->testUser->name,
            'accessible_resources' => ['general_help'],
        ];
        
        $this->mockPermissionService
            ->shouldReceive('getUserContext')
            ->andReturn($userContext);
            
        $this->mockOpenAI
            ->shouldReceive('moderateContent')
            ->andReturn(['flagged' => false]);
            
        $this->mockOpenAI
            ->shouldReceive('buildSystemMessage')
            ->andReturn(['role' => 'system', 'content' => 'System message']);
            
        $this->mockOpenAI
            ->shouldReceive('createChatCompletion')
            ->andReturn([
                'content' => 'CondoEdge offers comprehensive property management features...',
                'usage' => ['total_tokens' => 50],
                'response_time_ms' => 1200
            ]);
    }
    
    protected function setupToolCallMocks(): void
    {
        $this->setupBasicAIMocks();
        
        $this->mockToolRegistry
            ->shouldReceive('getAvailableTools')
            ->andReturn(['document_search' => ['name' => 'Document Search']]);
            
        $this->mockOpenAI
            ->shouldReceive('createChatCompletion')
            ->andReturn([
                'content' => 'TOOL_CALL:document_search:{"query":"financial documents"}',
                'usage' => ['total_tokens' => 75]
            ]);
            
        $this->mockToolRegistry
            ->shouldReceive('executeTool')
            ->andReturn([
                'success' => true,
                'message' => 'Found 3 financial documents matching your search.',
                'options' => ['View Details', 'New Search']
            ]);
    }
    
    protected function setupContextMocks(array $conversationHistory): void
    {
        $this->setupBasicAIMocks();
        
        $this->mockOpenAI
            ->shouldReceive('createChatCompletion')
            ->with(\Mockery::on(function ($messages) {
                return count($messages) >= 3; // system + history + current
            }))
            ->andReturn([
                'content' => 'Response with context',
                'usage' => ['total_tokens' => 100]
            ]);
    }
    
    protected function assertValidChatResponse(array $response): void
    {
        $this->assertArrayHasKey('messages', $response);
        $this->assertArrayHasKey('session_id', $response);
        $this->assertArrayHasKey('metadata', $response);
        $this->assertIsArray($response['messages']);
        $this->assertNotEmpty($response['messages']);
        $this->assertEquals('bot', $response['messages'][0]['author']);
    }

    /** @test */
    public function it_processes_messages_with_ai_when_enabled()
    {
        config(['chatbot.ai_enabled' => true]);
        
        $this->setupBasicAIMocks();
        
        $result = $this->orchestrator->processMessage(
            'Tell me about CondoEdge features',
            $this->testUser,
            [],
            'test-session-123'
        );

        $this->assertValidChatResponse($result);
        $this->assertEquals('test-session-123', $result['session_id']);
        $this->assertStringContainsString('CondoEdge offers', $result['messages'][0]['text']);
    }

    /** @test */
    public function it_falls_back_to_rule_based_when_ai_disabled()
    {
        config(['chatbot.ai_enabled' => false]);

        $userMessage = 'Hello';

        $result = $this->orchestrator->processMessage(
            $userMessage,
            $this->testUser,
            [],
            'test-session'
        );

        $this->assertArrayHasKey('messages', $result);
        $this->assertStringContainsString('asking about: Hello', $result['messages'][0]['text']);
        $this->assertArrayHasKey('options', $result);
    }

    /** @test */
    public function it_rejects_flagged_content()
    {
        config(['chatbot.ai_enabled' => true]);

        $userMessage = 'Inappropriate content';

        $this->mockOpenAI
            ->shouldReceive('moderateContent')
            ->with($userMessage)
            ->once()
            ->andReturn([
                'flagged' => true,
                'categories' => ['hate' => true],
            ]);

        $result = $this->orchestrator->processMessage(
            $userMessage,
            $this->testUser,
            [],
            'test-session'
        );

        $this->assertStringContainsString('flagged by moderation', $result['messages'][0]['text']);
    }

    /** @test */
    public function it_processes_tool_calls_when_detected()
    {
        config(['chatbot.ai_enabled' => true]);
        
        $this->setupToolCallMocks();
        
        $result = $this->orchestrator->processMessage(
            'Search for financial documents',
            $this->testUser,
            [],
            'test-session-123'
        );

        $this->assertTrue($result['metadata']['tool_used']);
        $this->assertStringContainsString('Found 3 financial documents', $result['messages'][0]['text']);
        $this->assertContains('View Details', $result['options']);
    }

    /** @test */
    public function it_determines_tool_usage_correctly()
    {
        $reflection = new \ReflectionClass($this->orchestrator);
        $method = $reflection->getMethod('shouldUseTool');
        $method->setAccessible(true);

        // Should trigger tool usage
        $this->assertTrue($method->invoke($this->orchestrator, 'search for documents', $this->testUser));
        $this->assertTrue($method->invoke($this->orchestrator, 'find financial reports', $this->testUser));
        $this->assertTrue($method->invoke($this->orchestrator, 'create a new lead', $this->testUser));
        $this->assertTrue($method->invoke($this->orchestrator, 'help me with team management', $this->testUser));

        // Should NOT trigger tool usage
        $this->assertFalse($method->invoke($this->orchestrator, 'hello', $this->testUser));
        $this->assertFalse($method->invoke($this->orchestrator, 'thank you', $this->testUser));
        $this->assertFalse($method->invoke($this->orchestrator, 'goodbye', $this->testUser));
    }

    /** @test */
    public function it_handles_conversation_context_properly()
    {
        config(['chatbot.ai_enabled' => true]);
        
        $conversationHistory = [
            ['role' => 'user', 'content' => 'Previous question'],
            ['role' => 'assistant', 'content' => 'Previous answer'],
        ];
        
        $this->setupContextMocks($conversationHistory);

        $result = $this->orchestrator->processMessage(
            'Current question',
            $this->testUser,
            $conversationHistory,
            'test-session'
        );

        $this->assertValidChatResponse($result);
        $this->assertStringContainsString('Response with context', $result['messages'][0]['text']);
    }

    /** @test */
    public function it_handles_tool_execution_errors()
    {
        config(['chatbot.ai_enabled' => true]);

        $userMessage = 'Search documents';

        $userContext = ['user_type' => 'authenticated'];
        $availableTools = ['document_search' => ['name' => 'Document Search']];

        $this->mockPermissionService
            ->shouldReceive('getUserContext')
            ->once()
            ->andReturn($userContext);

        $this->mockOpenAI
            ->shouldReceive('moderateContent')
            ->once()
            ->andReturn(['flagged' => false]);

        $this->mockOpenAI
            ->shouldReceive('buildSystemMessage')
            ->once()
            ->andReturn(['role' => 'system', 'content' => 'System']);

        $this->mockToolRegistry
            ->shouldReceive('getAvailableTools')
            ->once()
            ->andReturn($availableTools);

        $this->mockOpenAI
            ->shouldReceive('createChatCompletion')
            ->once()
            ->andReturn([
                'content' => 'TOOL_CALL:document_search:{"query":"test"}',
                'usage' => ['total_tokens' => 50]
            ]);

        $this->mockToolRegistry
            ->shouldReceive('executeTool')
            ->once()
            ->andReturn([
                'success' => false,
                'message' => 'Tool execution failed',
                'error' => 'SEARCH_ERROR'
            ]);

        $result = $this->orchestrator->processMessage(
            $userMessage,
            $this->testUser,
            [],
            'test-session'
        );

        $this->assertStringContainsString('Tool execution failed', $result['messages'][0]['text']);
    }

    /** @test */
    public function it_checks_availability_correctly()
    {
        config(['chatbot.ai_enabled' => true]);

        $this->mockOpenAI
            ->shouldReceive('isAvailable')
            ->once()
            ->andReturn(true);

        $this->assertTrue($this->orchestrator->isAvailable());

        // When AI is disabled
        config(['chatbot.ai_enabled' => false]);
        $this->assertFalse($this->orchestrator->isAvailable());
    }

    /** @test */
    public function it_returns_status_information()
    {
        config([
            'chatbot.ai_enabled' => true,
            'chatbot.fallback_enabled' => true
        ]);

        $this->mockOpenAI
            ->shouldReceive('isAvailable')
            ->once()
            ->andReturn(true);

        $status = $this->orchestrator->getStatus();

        $this->assertArrayHasKey('ai_enabled', $status);
        $this->assertArrayHasKey('fallback_enabled', $status);
        $this->assertArrayHasKey('openai_available', $status);
        $this->assertArrayHasKey('tools_registered', $status);
        $this->assertTrue($status['ai_enabled']);
        $this->assertTrue($status['fallback_enabled']);
        $this->assertTrue($status['openai_available']);
    }

    /** @test */
    public function it_handles_openai_service_exceptions()
    {
        config(['chatbot.ai_enabled' => true]);

        $this->mockOpenAI
            ->shouldReceive('moderateContent')
            ->once()
            ->andThrow(new \Exception('OpenAI service error'));

        $result = $this->orchestrator->processMessage(
            'Test message',
            $this->testUser,
            [],
            'test-session'
        );

        // Should fallback to rule-based response
        $this->assertStringContainsString('asking about: Test message', $result['messages'][0]['text']);
    }

    /** @test */
    public function it_parses_tool_calls_correctly()
    {
        $reflection = new \ReflectionClass($this->orchestrator);
        $method = $reflection->getMethod('parseToolCalls');
        $method->setAccessible(true);

        // Valid tool call
        $content = 'Based on your request, I will search for documents. TOOL_CALL:document_search:{"query":"financial reports","limit":5}';
        $toolCalls = $method->invoke($this->orchestrator, $content);

        $this->assertCount(1, $toolCalls);
        $this->assertEquals('document_search', $toolCalls[0]['name']);
        $this->assertEquals(['query' => 'financial reports', 'limit' => 5], $toolCalls[0]['parameters']);

        // Invalid JSON
        $invalidContent = 'TOOL_CALL:document_search:{invalid json}';
        $invalidToolCalls = $method->invoke($this->orchestrator, $invalidContent);
        $this->assertEmpty($invalidToolCalls);

        // No tool call
        $noToolContent = 'Just a regular response without tool calls';
        $noToolCalls = $method->invoke($this->orchestrator, $noToolContent);
        $this->assertEmpty($noToolCalls);
    }

    /** @test */
    public function it_builds_tool_prompt_correctly()
    {
        $reflection = new \ReflectionClass($this->orchestrator);
        $method = $reflection->getMethod('buildToolPrompt');
        $method->setAccessible(true);

        $availableTools = [
            'document_search' => 'Search through documents using semantic search',
            'odoo_lead' => 'Create leads in Odoo CRM system',
        ];

        $prompt = $method->invoke($this->orchestrator, $availableTools);

        $this->assertStringContainsString('Available tools:', $prompt);
        $this->assertStringContainsString('document_search: Search through documents', $prompt);
        $this->assertStringContainsString('odoo_lead: Create leads in Odoo', $prompt);
        $this->assertStringContainsString('TOOL_CALL:', $prompt);
        $this->assertStringContainsString('JSON formatted', $prompt);
    }

    /** @test */
    public function it_creates_proper_response_formats()
    {
        $reflection = new \ReflectionClass($this->orchestrator);
        $successMethod = $reflection->getMethod('createSuccessResponse');
        $successMethod->setAccessible(true);

        $message = 'Test response message';
        $options = ['Option 1', 'Option 2'];
        $sessionId = 'test-session-123';
        $aiResponse = ['usage' => ['total_tokens' => 100], 'response_time_ms' => 1500];
        $toolResult = ['tool_name' => 'document_search'];

        $response = $successMethod->invoke(
            $this->orchestrator,
            $message,
            $options,
            $sessionId,
            $aiResponse,
            $toolResult
        );

        $this->assertArrayHasKey('messages', $response);
        $this->assertArrayHasKey('options', $response);
        $this->assertArrayHasKey('session_id', $response);
        $this->assertArrayHasKey('metadata', $response);

        $this->assertEquals($message, $response['messages'][0]['text']);
        $this->assertEquals($options, $response['options']);
        $this->assertEquals($sessionId, $response['session_id']);
        $this->assertTrue($response['metadata']['ai_powered']);
        $this->assertTrue($response['metadata']['tool_used']);
        $this->assertEquals(100, $response['metadata']['token_usage']['total_tokens']);
    }
}

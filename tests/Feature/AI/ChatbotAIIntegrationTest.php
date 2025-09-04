<?php

namespace Condoedge\Chatbot\Tests\Feature\AI;

use Tests\TestCase;
use App\Models\User;
use App\Models\Team;
use Condoedge\Chatbot\Models\ChatbotDocumentEmbedding;
use Condoedge\Chatbot\Services\AI\ChatbotOrchestratorService;
use Condoedge\Chatbot\Services\AI\OpenAIService;
use Condoedge\Chatbot\Services\AI\QdrantService;
use Condoedge\Chatbot\Services\AI\Neo4jService;
use Condoedge\Chatbot\Services\ChatbotPermissionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Mockery\MockInterface;

class ChatbotAIIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    protected User $testUser;
    protected Team $testTeam;
    protected MockInterface $mockOpenAI;
    protected MockInterface $mockQdrant;
    protected MockInterface $mockNeo4j;

    protected function setUp(): void
    {
        parent::setUp();

        // Create test user and team
        $this->testTeam = Team::factory()->create(['name' => 'Test Team']);
        $this->testUser = User::factory()->create();
        $this->testUser->current_team_id = $this->testTeam->id;
        $this->testUser->save();
        $this->testUser->teams()->attach($this->testTeam->id, ['role' => 'manager']);

        // Mock AI services for controlled testing
        $this->mockOpenAI = $this->mock(OpenAIService::class);
        $this->mockQdrant = $this->mock(QdrantService::class);
        $this->mockNeo4j = $this->mock(Neo4jService::class);

        // Configure AI as enabled for tests
        config(['chatbot.ai_enabled' => true]);
    }

    /** @test */
    public function authenticated_user_can_have_ai_conversation()
    {
        $sessionId = 'ai-test-session-' . uniqid();

        // Mock AI orchestrator availability
        $this->mockOpenAI
            ->shouldReceive('isAvailable')
            ->andReturn(true);

        // Mock content moderation
        $this->mockOpenAI
            ->shouldReceive('moderateContent')
            ->with('Tell me about CondoEdge features')
            ->andReturn(['flagged' => false]);

        // Mock system message building
        $this->mockOpenAI
            ->shouldReceive('buildSystemMessage')
            ->andReturn([
                'role' => 'system',
                'content' => 'You are a helpful assistant for CondoEdge...'
            ]);

        // Mock AI response
        $this->mockOpenAI
            ->shouldReceive('createChatCompletion')
            ->andReturn([
                'content' => 'CondoEdge is a comprehensive property management platform that helps you manage condominiums efficiently. Our key features include financial management, maintenance tracking, document management, and communication tools.',
                'usage' => [
                    'prompt_tokens' => 50,
                    'completion_tokens' => 35,
                    'total_tokens' => 85
                ],
                'response_time_ms' => 1200
            ]);

        $response = $this->actingAs($this->testUser)
            ->postJson('/api/chatbot/message', [
                'session_id' => $sessionId,
                'message' => 'Tell me about CondoEdge features'
            ]);

        $response->assertOk()
            ->assertJsonStructure([
                'messages' => [
                    ['author', 'text']
                ],
                'session_id',
                'user_context',
                'metadata' => [
                    'ai_powered',
                    'response_time_ms',
                    'token_usage'
                ]
            ])
            ->assertJsonPath('messages.0.author', 'bot')
            ->assertJsonPath('session_id', $sessionId)
            ->assertJsonPath('metadata.ai_powered', true);

        $this->assertStringContainsString('CondoEdge is a comprehensive', 
            $response->json('messages.0.text'));
    }

    /** @test */
    public function ai_conversation_uses_document_search_tool()
    {
        $sessionId = 'search-test-session-' . uniqid();

        // Create test document embeddings
        $document = ChatbotDocumentEmbedding::factory()->create([
            'document_path' => 'financial/budget-2024.pdf',
            'content' => 'The 2024 budget shows projected revenue of $500K with expenses of $400K, resulting in a net profit of $100K.',
            'document_type' => 'financial_document',
            'access_level' => 'financial',
            'team_id' => $this->testTeam->id,
            'chunk_id' => 'budget-chunk-1'
        ]);

        // Mock AI services for document search
        $this->mockOpenAI
            ->shouldReceive('isAvailable')
            ->andReturn(true);

        $this->mockOpenAI
            ->shouldReceive('moderateContent')
            ->andReturn(['flagged' => false]);

        $this->mockOpenAI
            ->shouldReceive('buildSystemMessage')
            ->andReturn([
                'role' => 'system',
                'content' => 'System message with tools...'
            ]);

        // Mock tool-based AI response
        $this->mockOpenAI
            ->shouldReceive('createChatCompletion')
            ->andReturn([
                'content' => 'I\'ll search for budget information. TOOL_CALL:document_search:{"query":"budget 2024","document_type":"financial_document","limit":5}',
                'usage' => ['total_tokens' => 75],
                'response_time_ms' => 800
            ]);

        // Mock document search embedding
        $this->mockOpenAI
            ->shouldReceive('createEmbedding')
            ->with('budget 2024')
            ->andReturn(array_fill(0, 1536, 0.1));

        // Mock vector search
        $this->mockQdrant
            ->shouldReceive('searchSimilar')
            ->andReturn([
                [
                    'id' => 'budget-chunk-1',
                    'score' => 0.95,
                    'metadata' => [
                        'chunk_id' => 'budget-chunk-1',
                        'document_path' => 'financial/budget-2024.pdf'
                    ]
                ]
            ]);

        // Mock Neo4j related documents
        $this->mockNeo4j
            ->shouldReceive('findRelatedDocuments')
            ->andReturn([]);

        // Mock AI synthesis
        $this->mockOpenAI
            ->shouldReceive('createChatCompletion')
            ->andReturn([
                'content' => 'Based on the 2024 budget document, I can see that the projected revenue is $500K with expenses of $400K, resulting in a net profit of $100K. This represents a healthy financial outlook for the year.',
                'usage' => ['total_tokens' => 120]
            ]);

        $response = $this->actingAs($this->testUser)
            ->postJson('/api/chatbot/message', [
                'session_id' => $sessionId,
                'message' => 'What does our 2024 budget look like?'
            ]);

        $response->assertOk()
            ->assertJsonPath('metadata.ai_powered', true)
            ->assertJsonPath('metadata.tool_used', true);

        $responseText = $response->json('messages.0.text');
        $this->assertStringContainsString('$500K', $responseText);
        $this->assertStringContainsString('$400K', $responseText);
        $this->assertStringContainsString('$100K', $responseText);
    }

    /** @test */
    public function ai_system_falls_back_gracefully_when_unavailable()
    {
        $sessionId = 'fallback-test-session-' . uniqid();

        // Mock AI as unavailable
        $this->mockOpenAI
            ->shouldReceive('isAvailable')
            ->andReturn(false);

        $response = $this->actingAs($this->testUser)
            ->postJson('/api/chatbot/message', [
                'session_id' => $sessionId,
                'message' => 'Help me with document search'
            ]);

        $response->assertOk()
            ->assertJsonPath('fallback_mode', true);

        $responseText = $response->json('messages.0.text');
        $this->assertStringContainsString('AI features temporarily unavailable', $responseText);
    }

    /** @test */
    public function content_moderation_blocks_inappropriate_content()
    {
        $sessionId = 'moderation-test-session-' . uniqid();

        $this->mockOpenAI
            ->shouldReceive('isAvailable')
            ->andReturn(true);

        // Mock content being flagged
        $this->mockOpenAI
            ->shouldReceive('moderateContent')
            ->with('inappropriate content here')
            ->andReturn([
                'flagged' => true,
                'categories' => ['hate' => true],
                'category_scores' => ['hate' => 0.95]
            ]);

        $response = $this->actingAs($this->testUser)
            ->postJson('/api/chatbot/message', [
                'session_id' => $sessionId,
                'message' => 'inappropriate content here'
            ]);

        $response->assertOk();
        $this->assertStringContainsString('flagged by moderation', 
            $response->json('messages.0.text'));
    }

    /** @test */
    public function special_commands_work_correctly()
    {
        $sessionId = 'commands-test-session-' . uniqid();

        // Test help command
        $response = $this->actingAs($this->testUser)
            ->postJson('/api/chatbot/message', [
                'session_id' => $sessionId,
                'message' => '/help'
            ]);

        $response->assertOk();
        $responseText = $response->json('messages.0.text');
        $this->assertStringContainsString('Available Commands:', $responseText);
        $this->assertStringContainsString('/help', $responseText);
        $this->assertStringContainsString('/status', $responseText);

        // Test status command
        $this->mockOpenAI
            ->shouldReceive('isAvailable')
            ->andReturn(true);

        $response = $this->actingAs($this->testUser)
            ->postJson('/api/chatbot/message', [
                'session_id' => $sessionId,
                'message' => '/status'
            ]);

        $response->assertOk();
        $statusText = $response->json('messages.0.text');
        $this->assertStringContainsString('AI System Status:', $statusText);
        $this->assertStringContainsString('AI Enabled:', $statusText);

        // Test reset command
        $response = $this->actingAs($this->testUser)
            ->postJson('/api/chatbot/message', [
                'session_id' => $sessionId,
                'message' => '/reset'
            ]);

        $response->assertOk();
        $resetText = $response->json('messages.0.text');
        $this->assertStringContainsString('reset our conversation', $resetText);
    }

    /** @test */
    public function conversation_context_is_maintained()
    {
        $sessionId = 'context-test-session-' . uniqid();

        // Mock AI for first message
        $this->mockOpenAI
            ->shouldReceive('isAvailable')
            ->andReturn(true);

        $this->mockOpenAI
            ->shouldReceive('moderateContent')
            ->andReturn(['flagged' => false]);

        $this->mockOpenAI
            ->shouldReceive('buildSystemMessage')
            ->andReturn(['role' => 'system', 'content' => 'System message']);

        $this->mockOpenAI
            ->shouldReceive('createChatCompletion')
            ->once()
            ->andReturn([
                'content' => 'Hello! How can I help you today?',
                'usage' => ['total_tokens' => 20],
                'response_time_ms' => 500
            ]);

        // First message
        $response1 = $this->actingAs($this->testUser)
            ->postJson('/api/chatbot/message', [
                'session_id' => $sessionId,
                'message' => 'Hello'
            ]);

        $response1->assertOk();

        // Mock AI for second message with context
        $this->mockOpenAI
            ->shouldReceive('moderateContent')
            ->andReturn(['flagged' => false]);

        $this->mockOpenAI
            ->shouldReceive('buildSystemMessage')
            ->andReturn(['role' => 'system', 'content' => 'System message']);

        $this->mockOpenAI
            ->shouldReceive('createChatCompletion')
            ->with(\Mockery::on(function ($messages) {
                // Should include previous conversation
                return count($messages) > 2; // system + previous messages + current
            }))
            ->once()
            ->andReturn([
                'content' => 'Based on our previous conversation, I can help you with that.',
                'usage' => ['total_tokens' => 30],
                'response_time_ms' => 600
            ]);

        // Second message
        $response2 = $this->actingAs($this->testUser)
            ->postJson('/api/chatbot/message', [
                'session_id' => $sessionId,
                'message' => 'Can you help me?'
            ]);

        $response2->assertOk();
        $this->assertStringContainsString('previous conversation', 
            $response2->json('messages.0.text'));
    }

    /** @test */
    public function permission_filtering_works_in_document_search()
    {
        $sessionId = 'permission-test-session-' . uniqid();

        // Create documents with different access levels
        $publicDoc = ChatbotDocumentEmbedding::factory()->create([
            'document_path' => 'general/help.pdf',
            'content' => 'General help information available to all users.',
            'document_type' => 'general_document',
            'access_level' => 'general',
            'team_id' => null
        ]);

        $teamDoc = ChatbotDocumentEmbedding::factory()->create([
            'document_path' => 'teams/' . $this->testTeam->id . '/meeting.pdf',
            'content' => 'Team meeting notes for authorized members only.',
            'document_type' => 'team_document',
            'access_level' => 'team',
            'team_id' => $this->testTeam->id
        ]);

        $financialDoc = ChatbotDocumentEmbedding::factory()->create([
            'document_path' => 'financial/confidential.pdf',
            'content' => 'Confidential financial information.',
            'document_type' => 'financial_document',
            'access_level' => 'financial',
            'team_id' => $this->testTeam->id
        ]);

        // Test with a basic user (no financial access)
        $basicUser = User::factory()->create();
        $basicUser->current_team_id = $this->testTeam->id;
        $basicUser->save();
        $basicUser->teams()->attach($this->testTeam->id, ['role' => 'contact']);

        // Mock AI services
        $this->mockOpenAI
            ->shouldReceive('isAvailable')
            ->andReturn(true);

        $this->mockOpenAI
            ->shouldReceive('moderateContent')
            ->andReturn(['flagged' => false]);

        $this->mockOpenAI
            ->shouldReceive('buildSystemMessage')
            ->andReturn(['role' => 'system', 'content' => 'System message']);

        $this->mockOpenAI
            ->shouldReceive('createChatCompletion')
            ->andReturn([
                'content' => 'TOOL_CALL:document_search:{"query":"information","limit":10}',
                'usage' => ['total_tokens' => 50]
            ]);

        $this->mockOpenAI
            ->shouldReceive('createEmbedding')
            ->andReturn(array_fill(0, 1536, 0.1));

        // Mock vector search returning all documents
        $this->mockQdrant
            ->shouldReceive('searchSimilar')
            ->andReturn([
                ['id' => $publicDoc->chunk_id, 'metadata' => ['chunk_id' => $publicDoc->chunk_id]],
                ['id' => $teamDoc->chunk_id, 'metadata' => ['chunk_id' => $teamDoc->chunk_id]],
                ['id' => $financialDoc->chunk_id, 'metadata' => ['chunk_id' => $financialDoc->chunk_id]]
            ]);

        $this->mockNeo4j
            ->shouldReceive('findRelatedDocuments')
            ->andReturn([]);

        // Mock AI synthesis - should only include accessible documents
        $this->mockOpenAI
            ->shouldReceive('createChatCompletion')
            ->andReturn([
                'content' => 'I found general help information and team meeting notes. I cannot access financial documents due to permission restrictions.',
                'usage' => ['total_tokens' => 80]
            ]);

        $response = $this->actingAs($basicUser)
            ->postJson('/api/chatbot/message', [
                'session_id' => $sessionId,
                'message' => 'Find all information'
            ]);

        $response->assertOk();
        $responseText = $response->json('messages.0.text');
        
        // Should mention accessible content but not financial
        $this->assertStringContainsString('help information', $responseText);
        $this->assertStringContainsString('meeting notes', $responseText);
        // Should either not mention financial or explicitly state no access
        $this->assertTrue(
            !str_contains($responseText, 'Confidential financial') ||
            str_contains($responseText, 'permission')
        );
    }

    /** @test */
    public function guest_users_still_use_lead_capture_flow()
    {
        $sessionId = 'guest-test-session-' . uniqid();

        // Test that guests still follow the original flow
        $response = $this->postJson('/api/chatbot/message', [
            'session_id' => $sessionId,
            'message' => 'start'
        ]);

        $response->assertOk()
            ->assertJsonPath('messages.0.text', 'Hello! I am here to help you. What is your full name?');

        // Verify no AI metadata for guests
        $this->assertArrayNotHasKey('metadata', $response->json());
    }

    /** @test */
    public function error_handling_works_correctly()
    {
        $sessionId = 'error-test-session-' . uniqid();

        // Mock OpenAI service throwing an exception
        $this->mockOpenAI
            ->shouldReceive('isAvailable')
            ->andReturn(true);

        $this->mockOpenAI
            ->shouldReceive('moderateContent')
            ->andThrow(new \Exception('OpenAI API Error'));

        $response = $this->actingAs($this->testUser)
            ->postJson('/api/chatbot/message', [
                'session_id' => $sessionId,
                'message' => 'Test error handling'
            ]);

        $response->assertOk()
            ->assertJsonPath('fallback_mode', true);

        // Should fall back to rule-based system
        $this->assertStringContainsString('AI features temporarily unavailable', 
            $response->json('messages.0.text'));
    }
}
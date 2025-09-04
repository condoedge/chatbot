<?php

namespace Condoedge\Chatbot\Tests\Unit\Tools;

use Tests\TestCase;
use Condoedge\Chatbot\Tools\SecureDocumentSearchTool;
use Condoedge\Chatbot\Services\AI\OpenAIService;
use Condoedge\Chatbot\Services\AI\QdrantService;
use Condoedge\Chatbot\Services\AI\Neo4jService;
use Condoedge\Chatbot\Services\ChatbotPermissionService;
use App\Models\User;
use Condoedge\Chatbot\Models\ChatbotDocumentEmbedding;
use Mockery\MockInterface;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;

class SecureDocumentSearchToolTest extends TestCase
{
    use WithFaker, DatabaseTransactions;

    protected SecureDocumentSearchTool $tool;
    protected MockInterface $mockOpenAI;
    protected MockInterface $mockQdrant;
    protected MockInterface $mockNeo4j;
    protected MockInterface $mockPermissionService;
    protected User $testUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockOpenAI = $this->mock(OpenAIService::class);
        $this->mockQdrant = $this->mock(QdrantService::class);
        $this->mockNeo4j = $this->mock(Neo4jService::class);
        $this->mockPermissionService = $this->mock(ChatbotPermissionService::class);

        $this->tool = new SecureDocumentSearchTool(
            $this->mockOpenAI,
            $this->mockQdrant,
            $this->mockNeo4j,
            $this->mockPermissionService
        );

        $this->testUser = User::factory()->create();
    }

    /** @test */
    public function it_has_correct_tool_metadata()
    {
        $this->assertEquals('document_search', $this->tool->getName());
        $this->assertStringContainsString('AI-powered semantic search', $this->tool->getDescription());
        
        $parameters = $this->tool->getParameters();
        $this->assertIsArray($parameters);
        
        $queryParam = collect($parameters)->firstWhere('name', 'query');
        $this->assertNotNull($queryParam);
        $this->assertTrue($queryParam['required']);
        $this->assertEquals('string', $queryParam['type']);
    }

    /** @test */
    public function it_requires_authentication()
    {
        $this->assertFalse($this->tool->canUse(null));
        $this->assertTrue($this->tool->canUse($this->testUser));
    }

    /** @test */
    public function it_validates_parameters_correctly()
    {
        // Valid parameters
        $validParams = [
            'query' => 'financial reports',
            'limit' => 5,
            'document_type' => 'financial_document',
            'include_context' => true
        ];
        $this->assertTrue($this->tool->validateParameters($validParams));

        // Missing required query
        $invalidParams = [
            'limit' => 5
        ];
        $this->assertFalse($this->tool->validateParameters($invalidParams));

        // Invalid document type
        $invalidTypeParams = [
            'query' => 'test',
            'document_type' => 'invalid_type'
        ];
        $this->assertFalse($this->tool->validateParameters($invalidTypeParams));
    }

    /** @test */
    public function it_performs_successful_document_search()
    {
        $parameters = [
            'query' => 'financial budget reports',
            'limit' => 3,
            'document_type' => 'financial_document',
            'include_context' => true
        ];

        $userContext = [
            'is_super_admin' => false,
            'can_access_financial' => true,
            'current_team_id' => 123
        ];

        $queryEmbedding = array_fill(0, 1536, 0.1);
        
        $vectorResults = [
            [
                'id' => 'doc1-chunk1',
                'score' => 0.95,
                'metadata' => [
                    'chunk_id' => 'doc1-chunk1',
                    'document_path' => 'financial/budget-2024.pdf',
                    'content_preview' => 'Annual budget overview...'
                ]
            ],
            [
                'id' => 'doc2-chunk1',
                'score' => 0.87,
                'metadata' => [
                    'chunk_id' => 'doc2-chunk1',
                    'document_path' => 'financial/report-q3.pdf',
                    'content_preview' => 'Q3 financial results...'
                ]
            ]
        ];

        // Mock permission service
        $this->mockPermissionService
            ->shouldReceive('getUserContext')
            ->with($this->testUser)
            ->once()
            ->andReturn($userContext);

        // Mock embedding generation
        $this->mockOpenAI
            ->shouldReceive('createEmbedding')
            ->with($parameters['query'])
            ->once()
            ->andReturn($queryEmbedding);

        // Mock vector search
        $permissionFilters = ['access_level' => ['general', 'financial']];
        $this->mockQdrant
            ->shouldReceive('searchSimilar')
            ->with($queryEmbedding, $permissionFilters, 6) // limit * 2
            ->once()
            ->andReturn($vectorResults);

        // Create test documents
        $documents = collect([
            ChatbotDocumentEmbedding::factory()->create([
                'chunk_id' => 'doc1-chunk1',
                'document_path' => 'financial/budget-2024.pdf',
                'content' => 'Annual budget overview for 2024 showing projected revenues and expenses...',
                'document_type' => 'financial_document',
                'access_level' => 'financial'
            ]),
            ChatbotDocumentEmbedding::factory()->create([
                'chunk_id' => 'doc2-chunk1', 
                'document_path' => 'financial/report-q3.pdf',
                'content' => 'Q3 financial results showing strong performance across all metrics...',
                'document_type' => 'financial_document',
                'access_level' => 'financial'
            ])
        ]);

        // Mock Neo4j related documents
        $this->mockNeo4j
            ->shouldReceive('findRelatedDocuments')
            ->twice()
            ->andReturn([]);

        // Mock AI synthesis
        $this->mockOpenAI
            ->shouldReceive('createChatCompletion')
            ->once()
            ->andReturn([
                'content' => 'Based on the financial documents, I found information about the 2024 budget and Q3 results. The budget shows projected growth while Q3 results demonstrate strong performance.',
                'usage' => ['total_tokens' => 150]
            ]);

        $result = $this->tool->execute($parameters, $this->testUser);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('2024 budget', $result['message']);
        $this->assertArrayHasKey('metadata', $result);
        $this->assertEquals(2, $result['metadata']['results_count']);
        $this->assertArrayHasKey('sources', $result['metadata']);
    }

    /** @test */
    public function it_handles_no_results_found()
    {
        $parameters = ['query' => 'nonexistent topic'];
        
        $userContext = ['is_super_admin' => false];
        $queryEmbedding = array_fill(0, 1536, 0.1);

        $this->mockPermissionService
            ->shouldReceive('getUserContext')
            ->once()
            ->andReturn($userContext);

        $this->mockOpenAI
            ->shouldReceive('createEmbedding')
            ->once()
            ->andReturn($queryEmbedding);

        $this->mockQdrant
            ->shouldReceive('searchSimilar')
            ->once()
            ->andReturn([]); // No results

        $result = $this->tool->execute($parameters, $this->testUser);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString("couldn't find any documents", $result['message']);
        $this->assertEquals(0, $result['metadata']['results_found']);
    }

    /** @test */
    public function it_filters_results_by_permissions()
    {
        $parameters = ['query' => 'sensitive documents'];
        
        $userContext = [
            'is_super_admin' => false,
            'can_access_financial' => false, // No financial access
            'current_team_id' => 123
        ];

        $vectorResults = [
            [
                'id' => 'financial-doc',
                'metadata' => ['chunk_id' => 'financial-doc']
            ]
        ];

        // Create a financial document the user shouldn't access
        $document = ChatbotDocumentEmbedding::factory()->create([
            'chunk_id' => 'financial-doc',
            'document_type' => 'financial_document',
            'access_level' => 'financial',
            'team_id' => 456 // Different team
        ]);

        $this->mockPermissionService
            ->shouldReceive('getUserContext')
            ->once()
            ->andReturn($userContext);

        $this->mockOpenAI
            ->shouldReceive('createEmbedding')
            ->once()
            ->andReturn(array_fill(0, 1536, 0.1));

        $this->mockQdrant
            ->shouldReceive('searchSimilar')
            ->once()
            ->andReturn($vectorResults);

        $result = $this->tool->execute($parameters, $this->testUser);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString("don't have permission", $result['message']);
        $this->assertEquals(0, $result['metadata']['results_found']);
        $this->assertEquals(1, $result['metadata']['filtered_out']);
    }

    /** @test */
    public function it_uses_cache_when_available()
    {
        Cache::shouldReceive('get')
            ->once()
            ->andReturn([
                'success' => true,
                'message' => 'Cached response',
                'metadata' => ['cache_hit' => true]
            ]);

        $result = $this->tool->execute(['query' => 'test'], $this->testUser);

        $this->assertTrue($result['success']);
        $this->assertEquals('Cached response', $result['message']);
    }

    /** @test */
    public function it_caches_successful_responses()
    {
        $parameters = ['query' => 'test query'];
        $userContext = ['is_super_admin' => true];

        $this->mockPermissionService
            ->shouldReceive('getUserContext')
            ->once()
            ->andReturn($userContext);

        $this->mockOpenAI
            ->shouldReceive('createEmbedding')
            ->once()
            ->andReturn(array_fill(0, 1536, 0.1));

        $this->mockQdrant
            ->shouldReceive('searchSimilar')
            ->once()
            ->andReturn([]);

        Cache::shouldReceive('get')
            ->once()
            ->andReturn(null);

        Cache::shouldReceive('put')
            ->once()
            ->with(
                \Mockery::pattern('/chatbot_search:/'),
                \Mockery::type('array'),
                300 // TTL
            );

        $result = $this->tool->execute($parameters, $this->testUser);

        $this->assertTrue($result['success']);
    }

    /** @test */
    public function it_builds_permission_filters_correctly()
    {
        $reflection = new \ReflectionClass($this->tool);
        $method = $reflection->getMethod('buildPermissionFilters');
        $method->setAccessible(true);

        $userContext = [
            'is_super_admin' => false,
            'can_access_financial' => true,
            'can_access_administrative' => false,
            'has_team_access' => true,
            'current_team_id' => 123
        ];

        $filters = $method->invoke($this->tool, $userContext, 'financial_document');

        $this->assertArrayHasKey('document_type', $filters);
        $this->assertEquals('financial_document', $filters['document_type']);
        
        $this->assertArrayHasKey('access_level', $filters);
        $this->assertContains('general', $filters['access_level']);
        $this->assertContains('financial', $filters['access_level']);
        $this->assertNotContains('administrative', $filters['access_level']);
        
        $this->assertArrayHasKey('team_id', $filters);
        $this->assertContains(123, $filters['team_id']);
        $this->assertContains(null, $filters['team_id']); // General docs
    }

    /** @test */
    public function it_handles_service_errors_gracefully()
    {
        $parameters = ['query' => 'test'];

        $this->mockPermissionService
            ->shouldReceive('getUserContext')
            ->once()
            ->andThrow(new \Exception('Permission service error'));

        $result = $this->tool->execute($parameters, $this->testUser);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('temporarily unavailable', $result['message']);
    }

    /** @test */
    public function it_calculates_relevance_scores()
    {
        $reflection = new \ReflectionClass($this->tool);
        $method = $reflection->getMethod('calculateRelevanceScore');
        $method->setAccessible(true);

        $content = 'This document contains financial budget information for the year 2024';
        $query = 'financial budget 2024';

        $score = $method->invoke($this->tool, $content, $query);

        $this->assertIsFloat($score);
        $this->assertGreaterThan(0, $score);
        $this->assertLessThanOrEqual(1, $score);
    }

    /** @test */
    public function it_synthesizes_results_with_ai()
    {
        $reflection = new \ReflectionClass($this->tool);
        $method = $reflection->getMethod('synthesizeResults');
        $method->setAccessible(true);

        $query = 'financial reports';
        $results = [
            [
                'document' => (object)[
                    'document_path' => 'finance/report.pdf',
                    'document_type' => 'financial_document',
                    'content' => 'Financial report content...'
                ],
                'content_preview' => 'Financial report showing...',
                'relevance_score' => 0.95
            ]
        ];
        $userContext = ['current_team' => 'Test Team'];

        $this->mockOpenAI
            ->shouldReceive('createChatCompletion')
            ->once()
            ->andReturn([
                'content' => 'Based on the financial report, here are the key findings...',
                'usage' => ['total_tokens' => 100]
            ]);

        $synthesis = $method->invoke($this->tool, $query, $results, $userContext, true);

        $this->assertArrayHasKey('answer', $synthesis);
        $this->assertArrayHasKey('sources', $synthesis);
        $this->assertArrayHasKey('confidence', $synthesis);
        $this->assertStringContainsString('key findings', $synthesis['answer']);
    }

    /** @test */
    public function it_provides_example_usage()
    {
        $example = $this->tool->getExampleUsage();

        $this->assertArrayHasKey('description', $example);
        $this->assertArrayHasKey('parameters', $example);
        $this->assertArrayHasKey('usage', $example);
        $this->assertStringContainsString('TOOL_CALL:document_search:', $example['usage']);
    }
}
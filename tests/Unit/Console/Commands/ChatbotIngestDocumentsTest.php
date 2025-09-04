<?php

namespace Condoedge\Chatbot\Tests\Unit\Console\Commands;

use Tests\TestCase;
use Condoedge\Chatbot\Console\Commands\ChatbotIngestDocuments;
use Condoedge\Chatbot\Services\AI\OpenAIService;
use Condoedge\Chatbot\Services\AI\QdrantService;
use Condoedge\Chatbot\Services\DocumentSearchService;
use Condoedge\Chatbot\Models\ChatbotDocumentEmbedding;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;

class ChatbotIngestDocumentsTest extends TestCase
{
    use DatabaseTransactions;

    protected MockInterface $mockOpenAI;
    protected MockInterface $mockQdrant;
    protected MockInterface $mockDocumentService;
    protected ChatbotIngestDocuments $command;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockOpenAI = $this->mock(OpenAIService::class);
        $this->mockQdrant = $this->mock(QdrantService::class);
        $this->mockDocumentService = $this->mock(\App\Services\DocumentSearchService::class);

        $this->command = new ChatbotIngestDocuments(
            $this->mockOpenAI,
            $this->mockQdrant,
            $this->mockDocumentService
        );
    }

    /** @test */
    public function it_initializes_qdrant_collection()
    {
        $this->mockQdrant
            ->shouldReceive('initializeCollection')
            ->once()
            ->andReturn(true);

        File::shouldReceive('exists')->andReturn(false);

        $exitCode = $this->artisan('chatbot:ingest-documents');

        $exitCode->expectsOutput('🚀 Starting document ingestion for AI chatbot...');
        $exitCode->expectsOutput('No documents found to process.');
        $exitCode->assertExitCode(0);
    }

    /** @test */
    public function it_processes_dry_run_correctly()
    {
        // Mock file system for test documents
        $testDocPath = storage_path('app/test-documents');
        File::shouldReceive('exists')
            ->with($testDocPath)
            ->andReturn(true);

        File::shouldReceive('allFiles')
            ->with($testDocPath)
            ->andReturn([
                new \SplFileInfo($testDocPath . '/test1.txt'),
                new \SplFileInfo($testDocPath . '/test2.pdf'),
                new \SplFileInfo($testDocPath . '/test3.md'),
            ]);

        // Mock file properties
        File::shouldReceive('getExtension')->andReturn('txt', 'pdf', 'md');
        File::shouldReceive('getSize')->andReturn(1024, 2048, 512);
        File::shouldReceive('getMTime')->andReturn(time(), time(), time());
        File::shouldReceive('getPathname')->andReturn(
            $testDocPath . '/test1.txt',
            $testDocPath . '/test2.pdf',
            $testDocPath . '/test3.md'
        );

        $exitCode = $this->artisan('chatbot:ingest-documents', [
            '--path' => 'test-documents',
            '--dry-run' => true
        ]);

        $exitCode->expectsOutput('📋 Dry run results:');
        $exitCode->expectsOutput('Total documents: 3');
        $exitCode->assertExitCode(0);
    }

    /** @test */
    public function it_processes_documents_with_embeddings()
    {
        $testContent = 'This is test document content for AI processing.';
        $testEmbedding = array_fill(0, 1536, 0.1);
        $testDocPath = storage_path('app/documents/test.txt');

        // Mock Qdrant initialization
        $this->mockQdrant
            ->shouldReceive('initializeCollection')
            ->once()
            ->andReturn(true);

        // Mock file system
        File::shouldReceive('exists')->andReturn(true);
        File::shouldReceive('allFiles')->andReturn([
            new \SplFileInfo($testDocPath)
        ]);
        File::shouldReceive('getExtension')->andReturn('txt');
        File::shouldReceive('getSize')->andReturn(strlen($testContent));
        File::shouldReceive('getMTime')->andReturn(time());
        File::shouldReceive('getPathname')->andReturn($testDocPath);
        File::shouldReceive('get')->with($testDocPath)->andReturn($testContent);

        // Mock OpenAI embedding generation
        $this->mockOpenAI
            ->shouldReceive('createEmbedding')
            ->with($testContent)
            ->once()
            ->andReturn($testEmbedding);

        // Mock Qdrant vector storage
        $this->mockQdrant
            ->shouldReceive('createDocumentPoint')
            ->once()
            ->andReturn([
                'id' => 'test-chunk-id',
                'vector' => $testEmbedding,
                'payload' => []
            ]);

        $this->mockQdrant
            ->shouldReceive('addVectors')
            ->once()
            ->andReturn(true);

        $exitCode = $this->artisan('chatbot:ingest-documents', [
            '--path' => 'test-documents',
            '--chunk-size' => 1000,
            '--batch-size' => 5
        ]);

        $exitCode->expectsOutput('✅ Document ingestion completed!');
        $exitCode->expectsOutput('📄 Documents processed: 1');
        $exitCode->expectsOutput('🧩 Chunks created: 1');
        $exitCode->assertExitCode(0);

        // Verify database record was created
        $this->assertDatabaseHas('chatbot_document_embeddings', [
            'document_path' => 'documents/test.txt',
            'content' => $testContent,
            'document_type' => 'general_document'
        ]);
    }

    /** @test */
    public function it_determines_document_types_correctly()
    {
        $reflection = new \ReflectionClass($this->command);
        $method = $reflection->getMethod('determineDocumentType');
        $method->setAccessible(true);

        $testCases = [
            'documents/teams/123/meeting.pdf' => 'team_document',
            'documents/unions/456/bylaws.pdf' => 'union_document',
            'documents/financial/budget.xlsx' => 'financial_document',
            'documents/admin/policies.pdf' => 'administrative_document',
            'documents/management/reports.pdf' => 'management_document',
            'documents/supplier/contracts.pdf' => 'supplier_document',
            'documents/help/guide.pdf' => 'help_document',
            'documents/other/random.pdf' => 'general_document',
        ];

        foreach ($testCases as $path => $expectedType) {
            $actualType = $method->invoke($this->command, $path);
            $this->assertEquals($expectedType, $actualType, "Failed for path: $path");
        }
    }

    /** @test */
    public function it_extracts_team_and_union_ids()
    {
        $reflection = new \ReflectionClass($this->command);
        $teamMethod = $reflection->getMethod('extractTeamId');
        $teamMethod->setAccessible(true);
        $unionMethod = $reflection->getMethod('extractUnionId');
        $unionMethod->setAccessible(true);

        // Test team ID extraction
        $this->assertEquals(1, $teamMethod->invoke($this->command, 'test-documents/teams/1/test_team.txt'));
        $this->assertEquals(1, $teamMethod->invoke($this->command, 'test-documents/teams/1/subfolder/test_team1.txt'));
        $this->assertNull($teamMethod->invoke($this->command, 'test-documents/general/test.txt'));

        // Test union ID extraction
        $this->assertEquals(1, $unionMethod->invoke($this->command, 'test-documents/unions/1/test_union.txt'));
        $this->assertEquals(1, $unionMethod->invoke($this->command, 'test-documents/unions/1/subfolder/test_union1.txt'));
        $this->assertNull($unionMethod->invoke($this->command, 'test-documents/general/test.txt'));
    }

    /** @test */
    public function it_determines_access_levels_correctly()
    {
        $reflection = new \ReflectionClass($this->command);
        $method = $reflection->getMethod('determineAccessLevel');
        $method->setAccessible(true);

        $testCases = [
            ['document' => ['type' => 'financial_document'], 'expected' => 'financial'],
            ['document' => ['type' => 'administrative_document'], 'expected' => 'administrative'],
            ['document' => ['type' => 'management_document'], 'expected' => 'management'],
            ['document' => ['type' => 'team_document'], 'expected' => 'team'],
            ['document' => ['type' => 'union_document'], 'expected' => 'union'],
            ['document' => ['type' => 'supplier_document'], 'expected' => 'supplier'],
            ['document' => ['type' => 'general_document'], 'expected' => 'general'],
            ['document' => ['type' => 'unknown_type'], 'expected' => 'general'],
        ];

        foreach ($testCases as $testCase) {
            $actualLevel = $method->invoke($this->command, $testCase['document']);
            $this->assertEquals($testCase['expected'], $actualLevel);
        }
    }

    /** @test */
    public function it_creates_text_chunks_properly()
    {
        $reflection = new \ReflectionClass($this->command);
        $method = $reflection->getMethod('createTextChunks');
        $method->setAccessible(true);

        $longContent = 'This is the first sentence. This is the second sentence. This is the third sentence. ' .
            'This is a much longer sentence that contains a lot of information and should potentially be split. ' .
            'This is the final sentence in our test content.';

        $chunks = $method->invoke($this->command, $longContent, 100);

        $this->assertIsArray($chunks);
        $this->assertGreaterThan(1, count($chunks));

        // Each chunk should be reasonably sized
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(150, strlen($chunk)); // Allow some flexibility
            $this->assertNotEmpty(trim($chunk));
        }
    }

    /** @test */
    public function it_skips_already_processed_documents()
    {
        $testDocPath = 'test-documents/general/existing.txt';
        $contentHash = md5('existing content');

        // Create existing document embedding
        ChatbotDocumentEmbedding::factory()->create([
            'document_path' => $testDocPath,
            'content_hash' => $contentHash,
            'content' => 'existing content'
        ]);

        $reflection = new \ReflectionClass($this->command);
        $method = $reflection->getMethod('processDocument');
        $method->setAccessible(true);

        $document = [
            'path' => $testDocPath,
            'full_path' => storage_path('app/' . $testDocPath),
            'size' => 100,
            'modified' => time(),
            'extension' => 'txt',
            'type' => 'general_document',
            'team_id' => null,
            'union_id' => null,
        ];

        // Mock file content hash
        File::shouldReceive('exists')->andReturn(true);

        $result = $method->invoke($this->command, $document, 1000, false);

        $this->assertArrayHasKey('chunks_created', $result);
        $this->assertArrayHasKey('skipped', $result);
        $this->assertEquals(0, $result['chunks_created']);
        $this->assertTrue($result['skipped']);
    }

    /** @test */
    public function it_forces_reprocessing_when_requested()
    {
        $testContent = 'Test content for force processing';
        $testEmbedding = array_fill(0, 1536, 0.2);
        $testDocPath = 'test-documents/general/force-test.txt';

        // Create existing document embedding
        ChatbotDocumentEmbedding::factory()->create([
            'document_path' => $testDocPath,
            'content_hash' => md5($testContent),
            'content' => $testContent
        ]);

        // Mock file operations
        File::shouldReceive('exists')->andReturn(true);
        File::shouldReceive('get')->andReturn($testContent);

        // Mock OpenAI embedding generation
        $this->mockOpenAI
            ->shouldReceive('createEmbedding')
            ->with($testContent)
            ->once()
            ->andReturn($testEmbedding);

        // Mock Qdrant operations
        $this->mockQdrant
            ->shouldReceive('createDocumentPoint')
            ->once()
            ->andReturn(['id' => 'test-id', 'vector' => $testEmbedding, 'payload' => []]);

        $this->mockQdrant
            ->shouldReceive('addVectors')
            ->once()
            ->andReturn(true);

        $reflection = new \ReflectionClass($this->command);
        $method = $reflection->getMethod('processDocument');
        $method->setAccessible(true);

        $document = [
            'path' => $testDocPath,
            'full_path' => storage_path('app/' . $testDocPath),
            'size' => strlen($testContent),
            'modified' => time(),
            'extension' => 'txt',
            'type' => 'general_document',
            'team_id' => null,
            'union_id' => null,
        ];

        $result = $method->invoke($this->command, $document, 1000, true); // Force = true

        $this->assertArrayHasKey('chunks_created', $result);
        $this->assertArrayHasKey('skipped', $result);
        $this->assertEquals(1, $result['chunks_created']);
        $this->assertFalse($result['skipped']);
    }

    /** @test */
    public function it_handles_unsupported_file_types()
    {
        $reflection = new \ReflectionClass($this->command);
        $method = $reflection->getMethod('readDocumentContent');
        $method->setAccessible(true);

        $document = [
            'extension' => 'unsupported',
            'full_path' => '/path/to/file.unsupported'
        ];

        $content = $method->invoke($this->command, $document);

        $this->assertEquals('', $content);
    }

    /** @test */
    public function it_handles_processing_errors_gracefully()
    {
        $testDocPath = storage_path('app/test-documents/general/error-test.md');

        // Mock Qdrant initialization
        $this->mockQdrant
            ->shouldReceive('initializeCollection')
            ->once()
            ->andReturn(true);

        // Mock file system
        File::shouldReceive('exists')->andReturn(true);
        File::shouldReceive('allFiles')->andReturn([
            new \SplFileInfo($testDocPath)
        ]);
        File::shouldReceive('getExtension')->andReturn('txt');
        File::shouldReceive('getSize')->andReturn(100);
        File::shouldReceive('getMTime')->andReturn(time());
        File::shouldReceive('getPathname')->andReturn($testDocPath);
        File::shouldReceive('get')->andThrow(new \Exception('File read error'));

        $exitCode = $this->artisan('chatbot:ingest-documents', [
            '--path' => 'documents'
        ]);

        $exitCode->expectsOutput('❌ Errors encountered: 1');
        $exitCode->assertExitCode(0);
    }

    /** @test */
    public function it_formats_bytes_correctly()
    {
        $reflection = new \ReflectionClass($this->command);
        $method = $reflection->getMethod('formatBytes');
        $method->setAccessible(true);

        $testCases = [
            512 => '512 B',
            1024 => '1 KB',
            1536 => '1.5 KB',
            1048576 => '1 MB',
            1073741824 => '1 GB',
        ];

        foreach ($testCases as $bytes => $expected) {
            $result = $method->invoke($this->command, $bytes);
            $this->assertEquals($expected, $result);
        }
    }
}

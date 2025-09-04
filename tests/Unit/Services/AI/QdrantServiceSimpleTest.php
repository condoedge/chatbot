<?php

namespace Condoedge\Chatbot\Tests\Unit\Services\AI;

use Tests\TestCase;
use Condoedge\Chatbot\Services\AI\QdrantService;
use Illuminate\Support\Facades\Cache;
use Mockery\MockInterface;
use Qdrant\Qdrant;

class QdrantServiceSimpleTest extends TestCase
{
    protected QdrantService $qdrantService;
    protected MockInterface $mockClient;
    protected MockInterface $mockCache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockClient = \Mockery::mock(Qdrant::class);
        $this->mockCache = \Mockery::mock(\Illuminate\Cache\Repository::class);

        // Default cache behavior
        $this->mockCache->shouldReceive('has')->andReturn(false)->byDefault();
        $this->mockCache->shouldReceive('get')->andReturn(null)->byDefault();
        $this->mockCache->shouldReceive('put')->andReturn(true)->byDefault();

        $this->qdrantService = new QdrantService($this->mockClient, $this->mockCache);

        // Clear any cache state for isolation
        Cache::flush();
    }

    /** @test */
    public function it_builds_permission_filters_correctly()
    {
        $userContext = [
            'current_team_id' => 123,
            'current_union_id' => 456,
            'roles' => ['manager']
        ];

        $filters = $this->qdrantService->buildPermissionFilter($userContext);

        $this->assertIsArray($filters);
        $this->assertArrayHasKey('team_id', $filters);
        $this->assertArrayHasKey('union_id', $filters);
        $this->assertArrayHasKey('access_level', $filters);

        $this->assertEquals(123, $filters['team_id']);
        $this->assertEquals(456, $filters['union_id']);
        $this->assertIsArray($filters['access_level']);
    }

    /** @test */
    public function it_builds_super_admin_filters_correctly()
    {
        $userContext = [
            'current_team_id' => 123,
            'roles' => ['super-admin']
        ];

        $filters = $this->qdrantService->buildPermissionFilter($userContext);

        // Super admin should have access to all levels
        $this->assertArrayHasKey('access_level', $filters);
        $expectedLevels = ['general', 'team', 'union', 'financial', 'administrative', 'management'];

        foreach ($expectedLevels as $level) {
            $this->assertContains($level, $filters['access_level']);
        }
    }

    /** @test */
    public function it_handles_team_id_filters()
    {
        $userContext = [
            'current_team_id' => 123,
            'roles' => ['contact']
        ];

        $filters = $this->qdrantService->buildPermissionFilter($userContext);

        $this->assertArrayHasKey('team_id', $filters);
        $this->assertEquals(123, $filters['team_id']);
    }

    /** @test */
    public function it_handles_union_id_filters()
    {
        $userContext = [
            'current_union_id' => 456,
            'roles' => ['contact']
        ];

        $filters = $this->qdrantService->buildPermissionFilter($userContext);

        $this->assertArrayHasKey('union_id', $filters);
        $this->assertEquals(456, $filters['union_id']);
    }

    /** @test */
    public function it_creates_document_points_correctly()
    {
        $documentPath = 'test/document.pdf';
        $chunkId = 'chunk-123';
        $embedding = array_fill(0, 1536, 0.3);
        $metadata = [
            'document_path' => $documentPath,
            'chunk_index' => 0,
            'document_type' => 'team_document',
            'team_id' => 123,
            'access_level' => 'team',
            'content_preview' => 'This is a test document...'
        ];

        $point = $this->qdrantService->createDocumentPoint($documentPath, $chunkId, $embedding, $metadata);

        $this->assertEquals($chunkId, $point['id']);
        $this->assertEquals($embedding, $point['vector']);

        $this->assertArrayHasKey('document_path', $point['payload']);
        $this->assertArrayHasKey('chunk_id', $point['payload']);
        $this->assertArrayHasKey('indexed_at', $point['payload']);

        $this->assertEquals($documentPath, $point['payload']['document_path']);
        $this->assertEquals($chunkId, $point['payload']['chunk_id']);
    }

    /** @test */
    public function it_validates_access_levels_for_different_roles()
    {
        $roles = [
            'super-admin' => ['general', 'team', 'union', 'financial', 'administrative', 'management'],
            'lead' => ['general', 'team', 'union', 'financial', 'administrative', 'management'],
            'manager' => ['general', 'team', 'union', 'financial', 'administrative', 'management'],
            'accountant' => ['general', 'team', 'union', 'financial'],
            'assistant' => ['general', 'team', 'union', 'administrative'],
            'contact' => ['general', 'team', 'union'],
            'supplier' => ['general', 'supplier']
        ];

        foreach ($roles as $role => $expectedLevels) {
            $userContext = ['roles' => [$role]];
            $filters = $this->qdrantService->buildPermissionFilter($userContext);

            $this->assertArrayHasKey('access_level', $filters);

            foreach ($expectedLevels as $level) {
                $this->assertContains($level, $filters['access_level'],
                    "Role '$role' should have access to '$level' level");
            }
        }
    }

    /** @test */
    public function it_handles_empty_user_context()
    {
        $userContext = [];

        $filters = $this->qdrantService->buildPermissionFilter($userContext);

        $this->assertIsArray($filters);

        // Should still have access_level for default role
        $this->assertArrayHasKey('access_level', $filters);
        $this->assertContains('general', $filters['access_level']);
    }

    /** @test */
    public function it_handles_missing_role_in_context()
    {
        $userContext = [
            'current_team_id' => 123,
            // No roles specified
        ];

        $filters = $this->qdrantService->buildPermissionFilter($userContext);

        $this->assertIsArray($filters);
        $this->assertArrayHasKey('team_id', $filters);
        $this->assertArrayHasKey('access_level', $filters);

        // Should default to contact level access
        $this->assertContains('general', $filters['access_level']);
        $this->assertContains('team', $filters['access_level']);
    }
}

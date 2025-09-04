<?php

namespace Condoedge\Chatbot\Tests\Unit\Services;

use Tests\TestCase;
use Condoedge\Chatbot\Services\DocumentSearchService;
use Condoedge\Chatbot\Services\ChatbotPermissionService;
use App\Models\User;
use App\Models\Team;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\File;
use Mockery\MockInterface;

class DocumentSearchServiceTest extends TestCase
{
    use WithFaker;

    protected DocumentSearchService $documentService;
    protected ChatbotPermissionService $permissionService;
    protected User $manager;
    protected User $basicUser;
    protected Team $team1;

    protected function setUp(): void
    {
        parent::setUp();
        
        $this->permissionService = $this->mock(ChatbotPermissionService::class);
        $this->documentService = new DocumentSearchService($this->permissionService);
        
        $this->setupTestUsers();
        $this->setupTestDocuments();
    }

    protected function setupTestUsers(): void
    {
        $this->team1 = Team::factory()->create(['name' => 'Test Team 1']);
        $timestamp = microtime(true) . '-' . getmypid();

        $this->manager = User::factory()->create(['email' => "manager-{$timestamp}@test.com"]);
        $this->manager->current_team_id = $this->team1->id;
        $this->manager->save();
        $this->manager->teams()->attach($this->team1->id, ['role' => 'manager']);

        $this->basicUser = User::factory()->create(['email' => "basic-{$timestamp}@test.com"]);
        $this->basicUser->current_team_id = $this->team1->id;
        $this->basicUser->save();
        $this->basicUser->teams()->attach($this->team1->id, ['role' => 'contact']);
    }

    protected function setupTestDocuments(): void
    {
        // Create test document directories and files
        $testDirs = [
            'documents/teams/' . $this->team1->id,
            'documents/general',
            'documents/financial',
            'documents/admin'
        ];

        foreach ($testDirs as $dir) {
            Storage::makeDirectory($dir);
        }

        // Create test documents with content
        $testDocuments = [
            'documents/teams/' . $this->team1->id . '/team-policy.txt' => 
                'Team Policy Document. This document contains important team guidelines and procedures for daily operations.',
            'documents/general/help-guide.txt' => 
                'General Help Guide. This guide provides assistance with common platform features and troubleshooting.',
            'documents/financial/budget-report.txt' => 
                'Financial Budget Report for 2024. Contains detailed budget analysis and financial projections.',
            'documents/admin/admin-procedures.txt' => 
                'Administrative Procedures Manual. Outlines administrative processes and workflows.'
        ];

        foreach ($testDocuments as $path => $content) {
            Storage::put($path, $content);
        }
    }

    protected function tearDown(): void
    {
        // Clean up test documents
        Storage::deleteDirectory('documents');
        parent::tearDown();
    }

    /** @test */
    public function search_returns_accessible_documents_only()
    {
        // Mock permission service to allow manager access to all documents
        $this->permissionService
            ->shouldReceive('canAccessDocument')
            ->with($this->manager, \Mockery::any())
            ->andReturn(true);

        // Mock permission service to deny basic user access to financial documents
        $this->permissionService
            ->shouldReceive('canAccessDocument')
            ->with($this->basicUser, \Mockery::pattern('/financial/'))
            ->andReturn(false);

        $this->permissionService
            ->shouldReceive('canAccessDocument')
            ->with($this->basicUser, \Mockery::pattern('/(?!financial)/'))
            ->andReturn(true);

        // Manager should find documents
        $managerResults = $this->documentService->search($this->manager, 'policy');
        $this->assertGreaterThan(0, $managerResults->count());

        // Basic user should have limited results
        $basicResults = $this->documentService->search($this->basicUser, 'budget');
        $this->assertEquals(0, $basicResults->count(), 'Basic user should not find financial documents');
    }

    /** @test */
    public function search_finds_relevant_documents_by_content()
    {
        $this->permissionService
            ->shouldReceive('canAccessDocument')
            ->andReturn(true);

        // Search for content that exists in team policy document
        $results = $this->documentService->search($this->manager, 'team guidelines');
        
        $this->assertGreaterThan(0, $results->count());
        
        $foundTeamPolicy = $results->first(function ($doc) {
            return str_contains($doc['path'], 'team-policy');
        });
        
        $this->assertNotNull($foundTeamPolicy, 'Should find team policy document');
        $this->assertArrayHasKey('relevance_score', $foundTeamPolicy);
        $this->assertGreaterThan(0, $foundTeamPolicy['relevance_score']);
    }

    /** @test */
    public function search_respects_filters()
    {
        $this->permissionService
            ->shouldReceive('canAccessDocument')
            ->andReturn(true);

        // Search with team filter
        $filters = ['team_id' => $this->team1->id];
        $results = $this->documentService->search($this->manager, 'policy', $filters);
        
        foreach ($results as $result) {
            $this->assertTrue(
                !isset($result['context']['team_id']) || 
                $result['context']['team_id'] == $this->team1->id,
                'Should only return documents from specified team'
            );
        }
    }

    /** @test */
    public function search_returns_empty_collection_when_no_access()
    {
        // Mock permission service to deny all access
        $this->permissionService
            ->shouldReceive('canAccessDocument')
            ->andReturn(false);

        $results = $this->documentService->search($this->manager, 'policy');
        $this->assertEquals(0, $results->count());
    }

    /** @test */
    public function search_handles_search_errors_gracefully()
    {
        // Create invalid permission service that throws exception
        $this->permissionService
            ->shouldReceive('canAccessDocument')
            ->andThrow(new \Exception('Permission check failed'));

        $results = $this->documentService->search($this->manager, 'test');
        $this->assertEquals(0, $results->count(), 'Should return empty collection on error');
    }

    /** @test */
    public function document_content_reading_works_for_supported_formats()
    {
        // Test TXT file reading
        $reflection = new \ReflectionClass($this->documentService);
        $method = $reflection->getMethod('readDocumentContent');
        $method->setAccessible(true);

        $txtContent = $method->invoke(
            $this->documentService, 
            'documents/general/help-guide.txt'
        );
        
        $this->assertNotNull($txtContent);
        $this->assertStringContainsString('General Help Guide', $txtContent);
    }

    /** @test */
    public function document_content_reading_handles_missing_files()
    {
        $reflection = new \ReflectionClass($this->documentService);
        $method = $reflection->getMethod('readDocumentContent');
        $method->setAccessible(true);

        $content = $method->invoke(
            $this->documentService, 
            'documents/nonexistent/file.txt'
        );
        
        $this->assertNull($content);
    }

    /** @test */
    public function relevance_score_calculation_works()
    {
        $reflection = new \ReflectionClass($this->documentService);
        $method = $reflection->getMethod('calculateRelevanceScore');
        $method->setAccessible(true);

        $content = 'This document contains policy information and guidelines for teams.';
        
        // Query with matching words should get higher score
        $score1 = $method->invoke($this->documentService, $content, 'policy guidelines');
        $this->assertGreaterThan(0, $score1);
        
        // Query with no matching words should get zero score
        $score2 = $method->invoke($this->documentService, $content, 'xyz abc');
        $this->assertEquals(0, $score2);
        
        // Longer matching words should get higher scores
        $score3 = $method->invoke($this->documentService, $content, 'guidelines');
        $score4 = $method->invoke($this->documentService, $content, 'and');
        $this->assertGreaterThan($score4, $score3);
    }

    /** @test */
    public function relevant_content_extraction_works()
    {
        $reflection = new \ReflectionClass($this->documentService);
        $method = $reflection->getMethod('extractRelevantContent');
        $method->setAccessible(true);

        $content = "Line 1: Introduction\nLine 2: This contains policy information\nLine 3: Guidelines for implementation\nLine 4: Conclusion";
        
        $snippet = $method->invoke($this->documentService, $content, 'policy guidelines', 100);
        
        $this->assertStringContainsString('policy', $snippet);
        $this->assertLessThanOrEqual(100, strlen($snippet));
    }

    /** @test */
    public function title_generation_from_path_works()
    {
        $reflection = new \ReflectionClass($this->documentService);
        $method = $reflection->getMethod('generateTitleFromPath');
        $method->setAccessible(true);

        $title = $method->invoke(
            $this->documentService, 
            'documents/teams/123/team-policy-document.txt'
        );
        
        $this->assertEquals('Team Policy Document', $title);
    }

    /** @test */
    public function document_type_determination_works()
    {
        $reflection = new \ReflectionClass($this->documentService);
        $method = $reflection->getMethod('determineDocumentType');
        $method->setAccessible(true);

        $tests = [
            'documents/teams/123/file.txt' => 'team_document',
            'documents/unions/456/file.txt' => 'union_document',
            'documents/financial/budget.txt' => 'financial_document',
            'documents/admin/policy.txt' => 'administrative_document',
            'documents/management/guide.txt' => 'management_document',
            'documents/supplier/contract.txt' => 'supplier_document',
            'documents/help/faq.txt' => 'help_document',
            'documents/other/random.txt' => 'general_document'
        ];

        foreach ($tests as $path => $expectedType) {
            $type = $method->invoke($this->documentService, $path);
            $this->assertEquals($expectedType, $type, "Path {$path} should be type {$expectedType}");
        }
    }

    /** @test */
    public function context_extraction_from_path_works()
    {
        $reflection = new \ReflectionClass($this->documentService);
        $method = $reflection->getMethod('extractContextFromPath');
        $method->setAccessible(true);

        // Test team ID extraction
        $context = $method->invoke($this->documentService, 'documents/teams/123/file.txt');
        $this->assertEquals(123, $context['team_id']);

        // Test union ID extraction  
        $context = $method->invoke($this->documentService, 'documents/unions/456/file.txt');
        $this->assertEquals(456, $context['union_id']);

        // Test category extraction
        $context = $method->invoke($this->documentService, 'documents/financial/budget.txt');
        $this->assertEquals('financial', $context['category']);
    }

    /** @test */
    public function get_document_suggestions_returns_user_appropriate_suggestions()
    {
        // Mock permission service for manager
        $this->permissionService
            ->shouldReceive('getAccessibleResources')
            ->with($this->manager)
            ->andReturn(['team_documents', 'financial_data', 'management_tools']);

        // Mock permission service for basic user
        $this->permissionService
            ->shouldReceive('getAccessibleResources')
            ->with($this->basicUser)
            ->andReturn(['general_help']);

        $managerSuggestions = $this->documentService->getDocumentSuggestions($this->manager);
        $basicSuggestions = $this->documentService->getDocumentSuggestions($this->basicUser);

        $this->assertGreaterThan(count($basicSuggestions), count($managerSuggestions));
        $this->assertContains('general help and FAQ', $basicSuggestions);
    }

    /** @test */
    public function search_results_are_properly_sorted_by_relevance()
    {
        $this->permissionService
            ->shouldReceive('canAccessDocument')
            ->andReturn(true);

        // Create documents with different relevance to search term
        Storage::put('documents/general/high-relevance.txt', 
            'This document contains multiple mentions of policy policy policy guidelines guidelines.');
        Storage::put('documents/general/low-relevance.txt', 
            'This document mentions policy once.');

        $results = $this->documentService->search($this->manager, 'policy guidelines');

        if ($results->count() >= 2) {
            $first = $results->first();
            $second = $results->skip(1)->first();
            
            $this->assertGreaterThanOrEqual(
                $second['relevance_score'], 
                $first['relevance_score'],
                'Results should be sorted by relevance score in descending order'
            );
        }
    }

    /** @test */
    public function search_limits_results_to_maximum_count()
    {
        $this->permissionService
            ->shouldReceive('canAccessDocument')
            ->andReturn(true);

        // Create many test documents
        for ($i = 1; $i <= 15; $i++) {
            Storage::put("documents/general/doc{$i}.txt", 
                "Document {$i} contains search term policy for testing.");
        }

        $results = $this->documentService->search($this->manager, 'policy');
        
        $this->assertLessThanOrEqual(10, $results->count(), 'Should limit results to 10');
    }

    /** @test */
    public function search_handles_empty_query_gracefully()
    {
        $this->permissionService
            ->shouldReceive('canAccessDocument')
            ->andReturn(true);

        $results = $this->documentService->search($this->manager, '');
        $this->assertEquals(0, $results->count(), 'Empty query should return no results');

        $results = $this->documentService->search($this->manager, '   ');
        $this->assertEquals(0, $results->count(), 'Whitespace-only query should return no results');
    }
}
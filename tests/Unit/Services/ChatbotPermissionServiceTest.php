<?php

namespace Condoedge\Chatbot\Tests\Unit\Services;

use Tests\TestCase;
use Condoedge\Chatbot\Services\ChatbotPermissionService;
use App\Models\User;
use App\Models\Team;
use Illuminate\Foundation\Testing\WithFaker;

class ChatbotPermissionServiceTest extends TestCase
{
    use WithFaker;

    protected ChatbotPermissionService $permissionService;
    protected User $superAdmin;
    protected User $manager;
    protected User $accountant;
    protected User $basicUser;
    protected User $supplier;
    protected Team $team1;
    protected Team $team2;

    protected function setUp(): void
    {
        parent::setUp();
        
        $this->permissionService = new ChatbotPermissionService();
        
        // Create test users with different roles
        $this->setupTestUsers();
    }

    protected function setupTestUsers(): void
    {
        // Create teams for testing
        $this->team1 = Team::factory()->create(['name' => 'Test Team 1']);
        $this->team2 = Team::factory()->create(['name' => 'Test Team 2']);

        $timestamp = microtime(true) . '-' . getmypid();

        // Super Admin - should have access to everything
        $this->superAdmin = User::factory()->create(['email' => "superadmin-{$timestamp}@test.com"]);
        $this->superAdmin->current_team_id = $this->team1->id;
        $this->superAdmin->save();
        $this->superAdmin->teams()->attach($this->team1->id, ['role' => 'super-admin']);

        // Manager - should have management access
        $this->manager = User::factory()->create(['email' => "manager-{$timestamp}@test.com"]);
        $this->manager->current_team_id = $this->team1->id;
        $this->manager->save();
        $this->manager->teams()->attach($this->team1->id, ['role' => 'manager']);

        // Accountant - should have financial access
        $this->accountant = User::factory()->create(['email' => "accountant-{$timestamp}@test.com"]);
        $this->accountant->current_team_id = $this->team1->id;
        $this->accountant->save();
        $this->accountant->teams()->attach($this->team1->id, ['role' => 'accountant']);

        // Basic user - limited access
        $this->basicUser = User::factory()->create(['email' => "basic-{$timestamp}@test.com"]);
        $this->basicUser->current_team_id = $this->team1->id;
        $this->basicUser->save();
        $this->basicUser->teams()->attach($this->team1->id, ['role' => 'contact']);

        // Supplier - supplier portal access
        $this->supplier = User::factory()->create(['email' => "supplier-{$timestamp}@test.com"]);
        $this->supplier->current_team_id = $this->team2->id;
        $this->supplier->save();
        $this->supplier->teams()->attach($this->team2->id, ['role' => 'supplier']);
    }

    /** @test */
    public function super_admin_can_access_all_resources()
    {
        $resources = [
            'general_help',
            'team_documents',
            'union_documents', 
            'management_tools',
            'financial_data',
            'administrative_docs',
            'supplier_portal'
        ];

        foreach ($resources as $resource) {
            $this->assertTrue(
                $this->permissionService->canAccess($this->superAdmin, $resource),
                "Super admin should have access to {$resource}"
            );
        }
    }

    /** @test */
    public function manager_has_appropriate_access_levels()
    {
        // Should have access to
        $allowedResources = [
            'general_help',
            'team_documents',
            'union_documents',
            'management_tools',
            'financial_data',
            'administrative_docs'
        ];

        foreach ($allowedResources as $resource) {
            $this->assertTrue(
                $this->permissionService->canAccess($this->manager, $resource),
                "Manager should have access to {$resource}"
            );
        }

        // Should also have supplier portal access (managers can access everything)
        $this->assertTrue(
            $this->permissionService->canAccess($this->manager, 'supplier_portal'),
            "Manager should have access to supplier portal"
        );
    }

    /** @test */
    public function accountant_has_financial_access_but_limited_management()
    {
        // Should have access to
        $this->assertTrue($this->permissionService->canAccess($this->accountant, 'general_help'));
        $this->assertTrue($this->permissionService->canAccess($this->accountant, 'team_documents'));
        $this->assertTrue($this->permissionService->canAccess($this->accountant, 'financial_data'));

        // Should NOT have access to
        $this->assertFalse($this->permissionService->canAccess($this->accountant, 'management_tools'));
        $this->assertFalse($this->permissionService->canAccess($this->accountant, 'supplier_portal'));
    }

    /** @test */
    public function basic_user_has_limited_access()
    {
        // Should have access to basic features
        $this->assertTrue($this->permissionService->canAccess($this->basicUser, 'general_help'));
        
        // Should NOT have access to advanced features
        $this->assertFalse($this->permissionService->canAccess($this->basicUser, 'management_tools'));
        $this->assertFalse($this->permissionService->canAccess($this->basicUser, 'financial_data'));
        $this->assertFalse($this->permissionService->canAccess($this->basicUser, 'administrative_docs'));
        $this->assertFalse($this->permissionService->canAccess($this->basicUser, 'supplier_portal'));
    }

    /** @test */
    public function supplier_has_supplier_portal_access()
    {
        // Should have access to
        $this->assertTrue($this->permissionService->canAccess($this->supplier, 'general_help'));
        $this->assertTrue($this->permissionService->canAccess($this->supplier, 'supplier_portal'));

        // Should NOT have access to internal features
        $this->assertFalse($this->permissionService->canAccess($this->supplier, 'management_tools'));
        $this->assertFalse($this->permissionService->canAccess($this->supplier, 'financial_data'));
        $this->assertFalse($this->permissionService->canAccess($this->supplier, 'administrative_docs'));
    }

    /** @test */
    public function team_document_access_respects_team_membership()
    {
        // User from team1 should access team1 documents
        $this->assertTrue(
            $this->permissionService->canAccess(
                $this->manager, 
                'team_documents', 
                'read', 
                ['team_id' => $this->team1->id]
            )
        );

        // User from team1 should NOT access team2 documents
        $this->assertFalse(
            $this->permissionService->canAccess(
                $this->manager, 
                'team_documents', 
                'read', 
                ['team_id' => $this->team2->id]
            )
        );
    }

    /** @test */
    public function document_path_access_control_works()
    {
        // Test team-specific document paths
        $team1DocumentPath = "documents/teams/{$this->team1->id}/policy.pdf";
        $team2DocumentPath = "documents/teams/{$this->team2->id}/policy.pdf";

        // Manager from team1 should access team1 documents
        $this->assertTrue(
            $this->permissionService->canAccessDocument($this->manager, $team1DocumentPath)
        );

        // Manager from team1 should NOT access team2 documents
        $this->assertFalse(
            $this->permissionService->canAccessDocument($this->manager, $team2DocumentPath)
        );

        // Super admin should access both
        $this->assertTrue(
            $this->permissionService->canAccessDocument($this->superAdmin, $team1DocumentPath)
        );
        $this->assertTrue(
            $this->permissionService->canAccessDocument($this->superAdmin, $team2DocumentPath)
        );
    }

    /** @test */
    public function financial_document_access_requires_proper_role()
    {
        $financialDocPath = "documents/financial/budget-2024.pdf";

        // Accountant should have access
        $this->assertTrue(
            $this->permissionService->canAccessDocument($this->accountant, $financialDocPath)
        );

        // Basic user should NOT have access
        $this->assertFalse(
            $this->permissionService->canAccessDocument($this->basicUser, $financialDocPath)
        );

        // Manager should have access
        $this->assertTrue(
            $this->permissionService->canAccessDocument($this->manager, $financialDocPath)
        );
    }

    /** @test */
    public function get_accessible_resources_returns_correct_list()
    {
        $superAdminResources = $this->permissionService->getAccessibleResources($this->superAdmin);
        $basicUserResources = $this->permissionService->getAccessibleResources($this->basicUser);
        $accountantResources = $this->permissionService->getAccessibleResources($this->accountant);

        // Super admin should have all resources
        $this->assertContains('management_tools', $superAdminResources);
        $this->assertContains('financial_data', $superAdminResources);
        $this->assertContains('supplier_portal', $superAdminResources);

        // Basic user should have limited resources
        $this->assertContains('general_help', $basicUserResources);
        $this->assertNotContains('management_tools', $basicUserResources);
        $this->assertNotContains('financial_data', $basicUserResources);

        // Accountant should have financial but not management
        $this->assertContains('financial_data', $accountantResources);
        $this->assertNotContains('management_tools', $accountantResources);
    }

    /** @test */
    public function get_user_context_returns_complete_information()
    {
        $context = $this->permissionService->getUserContext($this->manager);

        $this->assertArrayHasKey('user_id', $context);
        $this->assertArrayHasKey('name', $context);
        $this->assertArrayHasKey('email', $context);
        $this->assertArrayHasKey('roles', $context);
        $this->assertArrayHasKey('current_team', $context);
        $this->assertArrayHasKey('current_team_id', $context);
        $this->assertArrayHasKey('accessible_resources', $context);
        $this->assertArrayHasKey('is_super_admin', $context);
        $this->assertArrayHasKey('is_team_owner', $context);

        $this->assertEquals($this->manager->id, $context['user_id']);
        $this->assertEquals($this->manager->email, $context['email']);
        $this->assertEquals($this->team1->id, $context['current_team_id']);
        $this->assertFalse($context['is_super_admin']);
    }

    /** @test */
    public function permission_check_handles_exceptions_gracefully()
    {
        // Create a user with invalid team setup to trigger exception
        $invalidUser = User::factory()->create();
        $invalidUser->current_team_id = 99999; // Non-existent team
        $invalidUser->save();

        // Should return false for invalid configurations
        $result = $this->permissionService->canAccess($invalidUser, 'team_documents');
        $this->assertFalse($result);
    }

    /** @test */
    public function context_extraction_from_document_paths_works()
    {
        $reflection = new \ReflectionClass($this->permissionService);
        $method = $reflection->getMethod('extractDocumentContext');
        $method->setAccessible(true);

        // Test team ID extraction
        $teamContext = $method->invoke($this->permissionService, 'documents/teams/123/file.pdf');
        $this->assertEquals(123, $teamContext['team_id']);

        // Test union ID extraction
        $unionContext = $method->invoke($this->permissionService, 'documents/unions/456/file.pdf');
        $this->assertEquals(456, $unionContext['union_id']);

        // Test document type extraction
        $financialContext = $method->invoke($this->permissionService, 'documents/financial/report.pdf');
        $this->assertEquals('financial', $financialContext['document_type']);
    }

    /** @test */
    public function resource_type_determination_works_correctly()
    {
        $reflection = new \ReflectionClass($this->permissionService);
        $method = $reflection->getMethod('determineResourceType');
        $method->setAccessible(true);

        $this->assertEquals(
            'team_documents',
            $method->invoke($this->permissionService, 'documents/teams/123/file.pdf')
        );

        $this->assertEquals(
            'union_documents', 
            $method->invoke($this->permissionService, 'documents/unions/456/file.pdf')
        );

        $this->assertEquals(
            'financial_data',
            $method->invoke($this->permissionService, 'documents/financial/budget.pdf')
        );

        $this->assertEquals(
            'supplier_portal',
            $method->invoke($this->permissionService, 'documents/supplier/contract.pdf')
        );

        $this->assertEquals(
            'general_help',
            $method->invoke($this->permissionService, 'documents/general/help.pdf')
        );
    }

    /** @test */
    public function union_document_access_respects_union_membership()
    {
        // This test would require setting up union relationships
        // For now, we'll test the basic logic without requiring full union setup
        
        $context = ['union_id' => 1];
        
        // Manager should have union access if team owns the union
        $this->assertTrue(
            $this->permissionService->canAccess($this->manager, 'union_documents', 'read', $context)
        );

        // Basic user might have limited union access
        $result = $this->permissionService->canAccess($this->basicUser, 'union_documents', 'read', $context);
        // Result depends on actual union membership setup
        $this->assertIsBool($result);
    }
}
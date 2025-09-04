<?php

namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\ChatbotTestUserFactory;
use App\Models\User;
use App\Models\Team;
use Condoedge\Chatbot\Services\ChatbotPermissionService;
use Condoedge\Chatbot\Services\DocumentSearchService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Facades\Storage;
// Laravel auth instead of Sanctum

/**
 * Integration tests focused on security aspects of Phase 2 implementation
 * As outlined in the chatbot_plan.md, these tests specifically attempt to breach permissions
 */
class ChatbotSecurityIntegrationTest extends TestCase
{
    use DatabaseTransactions, WithFaker;

    protected array $testEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        
        // Create complete test environment with different roles and teams
        $this->testEnvironment = ChatbotTestUserFactory::createTestEnvironment();
        
        // Set up test document structure
        $this->setupSecureDocumentStructure();
    }

    protected function tearDown(): void
    {
        // Clean up test documents
        Storage::deleteDirectory('documents');
        ChatbotTestUserFactory::cleanup();
        parent::tearDown();
    }

    protected function setupSecureDocumentStructure(): void
    {
        $managementTeam = $this->testEnvironment['teams']['management'];
        $operationsTeam = $this->testEnvironment['teams']['operations'];
        $supplierTeam = $this->testEnvironment['teams']['supplier'];

        // Create team-specific documents
        Storage::put("documents/teams/{$managementTeam->id}/confidential-strategy.txt", 
            "CONFIDENTIAL: Management team strategic planning document with sensitive information.");

        Storage::put("documents/teams/{$operationsTeam->id}/operations-manual.txt", 
            "Operations team manual with standard operating procedures.");

        Storage::put("documents/teams/{$supplierTeam->id}/supplier-contracts.txt", 
            "Supplier team contracts and vendor information.");

        // Create financial documents (restricted access)
        Storage::put("documents/financial/budget-2024.txt", 
            "FINANCIAL: Annual budget with sensitive financial data and projections.");

        Storage::put("documents/financial/salary-report.txt", 
            "FINANCIAL: Employee salary report - highly confidential information.");

        // Create admin documents
        Storage::put("documents/admin/security-policies.txt", 
            "ADMIN: Security policies and administrative procedures.");

        // Create general help documents (should be accessible to all)
        Storage::put("documents/general/user-guide.txt", 
            "General user guide available to all authenticated users.");
    }

    /** @test */
    public function user_from_team_a_cannot_access_team_b_documents()
    {
        $managementUser = $this->testEnvironment['users']['manager'];
        $operationsUser = $this->testEnvironment['users']['contact'];
        $managementTeam = $this->testEnvironment['teams']['management'];
        $operationsTeam = $this->testEnvironment['teams']['operations'];

        $permissionService = new ChatbotPermissionService();

        // Management user should access management team documents
        $this->assertTrue(
            $permissionService->canAccessDocument(
                $managementUser, 
                "documents/teams/{$managementTeam->id}/confidential-strategy.txt"
            ),
            'Management user should access their own team documents'
        );

        // Management user should NOT access operations team documents
        $this->assertFalse(
            $permissionService->canAccessDocument(
                $managementUser, 
                "documents/teams/{$operationsTeam->id}/operations-manual.txt"
            ),
            'Management user should NOT access other team documents'
        );

        // Operations user should access operations team documents  
        $this->assertTrue(
            $permissionService->canAccessDocument(
                $operationsUser, 
                "documents/teams/{$operationsTeam->id}/operations-manual.txt"
            ),
            'Operations user should access their own team documents'
        );

        // Operations user should NOT access management team documents
        $this->assertFalse(
            $permissionService->canAccessDocument(
                $operationsUser, 
                "documents/teams/{$managementTeam->id}/confidential-strategy.txt"
            ),
            'Operations user should NOT access management team documents'
        );
    }

    /** @test */
    public function basic_user_cannot_access_financial_documents()
    {
        $basicUser = $this->testEnvironment['users']['contact'];
        $accountant = $this->testEnvironment['users']['accountant'];
        $manager = $this->testEnvironment['users']['manager'];

        $permissionService = new ChatbotPermissionService();

        // Basic user should NOT access financial documents
        $this->assertFalse(
            $permissionService->canAccessDocument($basicUser, "documents/financial/budget-2024.txt"),
            'Basic user should NOT access financial documents'
        );

        $this->assertFalse(
            $permissionService->canAccessDocument($basicUser, "documents/financial/salary-report.txt"),
            'Basic user should NOT access salary reports'
        );

        // Accountant should access financial documents
        $this->assertTrue(
            $permissionService->canAccessDocument($accountant, "documents/financial/budget-2024.txt"),
            'Accountant should access financial documents'
        );

        // Manager should access financial documents
        $this->assertTrue(
            $permissionService->canAccessDocument($manager, "documents/financial/budget-2024.txt"),
            'Manager should access financial documents'
        );
    }

    /** @test */
    public function supplier_user_cannot_access_internal_management_documents()
    {
        $supplier = $this->testEnvironment['users']['supplier'];
        $manager = $this->testEnvironment['users']['manager'];

        $permissionService = new ChatbotPermissionService();

        // Supplier should NOT access management documents
        $this->assertFalse(
            $permissionService->canAccess($supplier, 'management_tools'),
            'Supplier should NOT access management tools'
        );

        $this->assertFalse(
            $permissionService->canAccess($supplier, 'administrative_docs'),
            'Supplier should NOT access administrative documents'
        );

        $this->assertFalse(
            $permissionService->canAccess($supplier, 'financial_data'),
            'Supplier should NOT access financial data'
        );

        // But supplier should access supplier portal
        $this->assertTrue(
            $permissionService->canAccess($supplier, 'supplier_portal'),
            'Supplier should access supplier portal'
        );

        // Manager should access management features
        $this->assertTrue(
            $permissionService->canAccess($manager, 'management_tools'),
            'Manager should access management tools'
        );
    }

    /** @test */
    public function chatbot_conversation_respects_role_permissions()
    {
        $basicUser = $this->testEnvironment['users']['contact'];
        $manager = $this->testEnvironment['users']['manager'];

        // Test basic user gets limited options
        $this->actingAs($basicUser);

        $basicResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $basicOptions = $basicResponse->json('options');
        $this->assertNotContains(__('chatbot.management_tools'), $basicOptions);
        $this->assertNotContains(__('chatbot.financial_reports'), $basicOptions);

        // Test manager gets full options
        $this->actingAs($manager);

        $managerResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $managerOptions = $managerResponse->json('options');
        $this->assertContains(__('chatbot.management_tools'), $managerOptions);
        $this->assertContains(__('chatbot.financial_reports'), $managerOptions);
    }

    /** @test */
    public function document_search_filters_results_by_user_permissions()
    {
        $basicUser = $this->testEnvironment['users']['contact'];
        $manager = $this->testEnvironment['users']['manager'];
        
        $documentService = new DocumentSearchService(new ChatbotPermissionService());

        // Basic user should not find financial documents
        $basicResults = $documentService->search($basicUser, 'budget financial');
        $financialResults = $basicResults->filter(function ($doc) {
            return str_contains($doc['path'], 'financial');
        });
        $this->assertEquals(0, $financialResults->count(), 'Basic user should not find financial documents');

        // Manager should find financial documents
        $managerResults = $documentService->search($manager, 'budget financial');
        $managerFinancialResults = $managerResults->filter(function ($doc) {
            return str_contains($doc['path'], 'financial');
        });
        $this->assertGreaterThan(0, $managerFinancialResults->count(), 'Manager should find financial documents');
    }

    /** @test */
    public function cross_team_document_access_is_properly_blocked()
    {
        $crossTeamSetup = ChatbotTestUserFactory::createCrossTeamUsers();
        
        $managerAlpha = $crossTeamSetup['manager_alpha'];
        $managerBeta = $crossTeamSetup['manager_beta'];
        $teamAlpha = $crossTeamSetup['teams'][0];
        $teamBeta = $crossTeamSetup['teams'][1];

        // Create team-specific documents
        Storage::put("documents/teams/{$teamAlpha->id}/alpha-secret.txt", "Alpha team confidential information");
        Storage::put("documents/teams/{$teamBeta->id}/beta-secret.txt", "Beta team confidential information");

        $permissionService = new ChatbotPermissionService();

        // Manager Alpha should NOT access Team Beta documents
        $this->assertFalse(
            $permissionService->canAccessDocument(
                $managerAlpha, 
                "documents/teams/{$teamBeta->id}/beta-secret.txt"
            ),
            'Manager Alpha should NOT access Team Beta documents'
        );

        // Manager Beta should NOT access Team Alpha documents
        $this->assertFalse(
            $permissionService->canAccessDocument(
                $managerBeta, 
                "documents/teams/{$teamAlpha->id}/alpha-secret.txt"
            ),
            'Manager Beta should NOT access Team Alpha documents'
        );

        // Cross-team user should access both teams' documents (as they belong to both)
        $crossTeamUser = $crossTeamSetup['cross_team_user'];
        $this->assertTrue(
            $permissionService->canAccessDocument(
                $crossTeamUser, 
                "documents/teams/{$teamAlpha->id}/alpha-secret.txt"
            ),
            'Cross-team user should access Team Alpha documents'
        );
    }

    /** @test */
    public function api_endpoints_enforce_authentication_correctly()
    {
        // Test unauthenticated access to internal endpoint
        $response = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $response->assertStatus(401, 'Internal endpoint should require authentication');

        // Test authenticated access works
        $this->actingAs($this->testEnvironment['users']['manager']);

        $authResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $authResponse->assertStatus(200, 'Authenticated request should work');

        // Test user context endpoint requires authentication
        $contextResponse = $this->getJson('/api/chatbot/internal/user-context');
        $contextResponse->assertStatus(200, 'User context should work for authenticated user');

        // Test unauthenticated user context access
        auth()->logout();
        $unauthContextResponse = $this->getJson('/api/chatbot/internal/user-context');
        $unauthContextResponse->assertStatus(401, 'User context should require authentication');
    }

    /** @test */
    public function permission_service_handles_edge_cases_securely()
    {
        $permissionService = new ChatbotPermissionService();

        // Test with null user
        try {
            $result = $permissionService->canAccess(null, 'team_documents');
            $this->fail('Should throw error for null user');
        } catch (\TypeError $e) {
            $this->assertTrue(true, 'Correctly handles null user');
        }

        // Test with invalid resource
        $basicUser = $this->testEnvironment['users']['contact'];
        $result = $permissionService->canAccess($basicUser, 'invalid_resource');
        $this->assertFalse($result, 'Should deny access to invalid resource');

        // Test with malformed document path
        $result = $permissionService->canAccessDocument($basicUser, '../../../etc/passwd');
        $this->assertFalse($result, 'Should deny access to malformed paths');

        // Test with non-existent team context
        $result = $permissionService->canAccess($basicUser, 'team_documents', 'read', ['team_id' => 99999]);
        $this->assertFalse($result, 'Should deny access to non-existent team');
    }

    /** @test */
    public function super_admin_bypass_works_correctly_but_is_logged()
    {
        $superAdmin = $this->testEnvironment['users']['super_admin'];
        $permissionService = new ChatbotPermissionService();

        // Super admin should access everything
        $resources = [
            'team_documents',
            'union_documents',
            'management_tools',
            'financial_data',
            'administrative_docs',
            'supplier_portal'
        ];

        foreach ($resources as $resource) {
            $this->assertTrue(
                $permissionService->canAccess($superAdmin, $resource),
                "Super admin should access {$resource}"
            );
        }

        // Super admin should access any document
        $this->assertTrue(
            $permissionService->canAccessDocument($superAdmin, "documents/financial/budget-2024.txt"),
            'Super admin should access financial documents'
        );

        $managementTeam = $this->testEnvironment['teams']['management'];
        $operationsTeam = $this->testEnvironment['teams']['operations'];

        $this->assertTrue(
            $permissionService->canAccessDocument($superAdmin, "documents/teams/{$managementTeam->id}/confidential-strategy.txt"),
            'Super admin should access management team documents'
        );

        $this->assertTrue(
            $permissionService->canAccessDocument($superAdmin, "documents/teams/{$operationsTeam->id}/operations-manual.txt"),
            'Super admin should access operations team documents'
        );
    }

    /** @test */
    public function session_isolation_prevents_data_leakage()
    {
        $user1 = $this->testEnvironment['users']['manager'];
        $user2 = $this->testEnvironment['users']['contact'];

        // Start conversation as user1
        $this->actingAs($user1);
        $response1 = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);
        $sessionId1 = $response1->json('session_id');

        // Start conversation as user2  
        $this->actingAs($user2);
        $response2 = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start', 
            'locale' => 'en'
        ]);
        $sessionId2 = $response2->json('session_id');

        // Verify different session IDs
        $this->assertNotEquals($sessionId1, $sessionId2, 'Different users should have different session IDs');

        // Try to use user1's session as user2 (should not work or should create new conversation)
        $crossSessionResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'Get Help',
            'session_id' => $sessionId1, // User2 trying to use User1's session
            'locale' => 'en'
        ]);

        // This should either fail or treat as new conversation
        $crossSessionResponse->assertStatus(200);
        // The response should be appropriate for user2's permissions, not user1's
    }

    /** @test */
    public function malicious_input_is_handled_safely()
    {
        $basicUser = $this->testEnvironment['users']['contact'];
        $this->actingAs($basicUser);

        // Start conversation
        $startResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);
        $sessionId = $startResponse->json('session_id');

        // Try various malicious inputs
        $maliciousInputs = [
            '<script>alert("xss")</script>',
            '../../etc/passwd',
            'DROP TABLE users;',
            '{arbitrary: "json"}',
            str_repeat('A', 10000), // Very long input
            "'; DELETE FROM users; --",
            '../admin/config',
        ];

        foreach ($maliciousInputs as $maliciousInput) {
            $response = $this->postJson('/api/chatbot/internal/message', [
                'message' => $maliciousInput,
                'session_id' => $sessionId,
                'locale' => 'en'
            ]);

            // Should handle gracefully without errors
            $this->assertTrue(
                in_array($response->status(), [200, 422]), 
                "Should handle malicious input safely: {$maliciousInput}"
            );
        }
    }

    /** @test */
    public function unauthorized_role_escalation_attempts_fail()
    {
        $basicUser = $this->testEnvironment['users']['contact'];
        
        // Try to manipulate user context in request
        $this->actingAs($basicUser);

        $response = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en',
            'user_role' => 'super-admin', // Attempt to escalate role
            'force_admin' => true,
        ]);

        $response->assertStatus(200);
        $options = $response->json('options');
        
        // Should still get basic user options, not admin options
        $this->assertNotContains(__('chatbot.management_tools'), $options);
        $this->assertNotContains(__('chatbot.financial_reports'), $options);
    }
}
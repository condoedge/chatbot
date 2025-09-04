<?php

namespace Condoedge\Chatbot\Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Models\Team;
use Condoedge\Chatbot\Services\ChatbotPermissionService;
use Condoedge\Chatbot\Services\DocumentSearchService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Collection;
// Laravel auth instead of Sanctum
use Mockery\MockInterface;

class ChatbotAuthenticatedControllerTest extends TestCase
{
    use DatabaseTransactions, WithFaker;

    protected User $manager;
    protected User $basicUser;
    protected User $superAdmin;
    protected Team $team1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupTestUsers();
    }

    protected function setupTestUsers(): void
    {
        $this->team1 = Team::factory()->create(['name' => 'Test Team 1']);
        $timestamp = microtime(true) . '-' . getmypid();

        // Super Admin
        $this->superAdmin = User::factory()->create([
            'name' => 'Super Admin',
            'email' => "superadmin-{$timestamp}@test.com"
        ]);
        $this->superAdmin->current_team_id = $this->team1->id;
        $this->superAdmin->save();
        $this->superAdmin->teams()->attach($this->team1->id, ['role' => 'super-admin']);

        // Manager 
        $this->manager = User::factory()->create([
            'name' => 'Test Manager',
            'email' => "manager-{$timestamp}@test.com"
        ]);
        $this->manager->current_team_id = $this->team1->id;
        $this->manager->save();
        $this->manager->teams()->attach($this->team1->id, ['role' => 'manager']);

        // Basic User
        $this->basicUser = User::factory()->create([
            'name' => 'Basic User',
            'email' => "basic-{$timestamp}@test.com"
        ]);
        $this->basicUser->current_team_id = $this->team1->id;
        $this->basicUser->save();
        $this->basicUser->teams()->attach($this->team1->id, ['role' => 'contact']);
    }

    /** @test */
    public function unauthenticated_user_gets_guest_chatbot_flow()
    {
        $response = $this->postJson('/api/chatbot/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'messages' => [
                        '*' => ['author', 'text']
                    ],
                    'session_id'
                ])
                ->assertJsonPath('messages.0.text', __('chatbot.greeting'));
    }

    /** @test */
    public function authenticated_user_gets_internal_chatbot_flow()
    {
        $this->actingAs($this->manager);

        $response = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'messages' => [
                        '*' => ['author', 'text']
                    ],
                    'options',
                    'session_id'
                ]);

        $welcomeMessage = $response->json('messages.0.text');
        $this->assertStringContainsString('Test Manager', $welcomeMessage);
        $this->assertStringContainsString('Test Team 1', $welcomeMessage);
    }

    /** @test */
    public function authenticated_user_gets_role_specific_options()
    {
        // Test manager gets management options
        $this->actingAs($this->manager);

        $response = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $options = $response->json('options');
        $this->assertContains(__('chatbot.management_tools'), $options);
        $this->assertContains(__('chatbot.financial_reports'), $options);

        // Test basic user doesn't get management options
        $this->actingAs($this->basicUser);

        $response = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $options = $response->json('options');
        $this->assertNotContains(__('chatbot.management_tools'), $options);
        $this->assertNotContains(__('chatbot.financial_reports'), $options);
    }

    /** @test */
    public function document_search_works_for_authorized_users()
    {
        // Mock the document search service
        $this->mock(DocumentSearchService::class, function (MockInterface $mock) {
            $mock->shouldReceive('getDocumentSuggestions')
                 ->andReturn(['team procedures', 'financial reports']);
            
            $mock->shouldReceive('search')
                 ->with(\Mockery::any(), 'team policy')
                 ->andReturn(collect([
                     [
                         'title' => 'Team Policy Document',
                         'content' => 'This document contains team policy information...',
                         'type' => 'team_document',
                         'relevance_score' => 10
                     ]
                 ]));
        });

        $this->actingAs($this->manager);

        // Start conversation
        $startResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $sessionId = $startResponse->json('session_id');

        // Select document search
        $searchResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'Search Documents',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        $searchResponse->assertStatus(200);
        $this->assertStringContainsString('search for', $searchResponse->json('messages.0.text'));

        // Perform search
        $resultsResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'team policy',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        $resultsResponse->assertStatus(200);
        $messages = $resultsResponse->json('messages');
        
        $this->assertStringContainsString('Found 1', $messages[0]['text']);
        $this->assertStringContainsString('Team Policy Document', $messages[1]['text']);
    }

    /** @test */
    public function help_category_selection_works()
    {
        $this->actingAs($this->manager);

        // Start conversation
        $startResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $sessionId = $startResponse->json('session_id');

        // Select help
        $helpResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'Get Help',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        $helpResponse->assertStatus(200);
        $options = $helpResponse->json('options');
        $this->assertContains(__('chatbot.general_help'), $options);
        $this->assertContains(__('chatbot.platform_guide'), $options);
        $this->assertContains(__('chatbot.contact_support'), $options);

        // Select specific help category
        $categoryResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'General Help',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        $categoryResponse->assertStatus(200);
        $content = $categoryResponse->json('messages.0.text');
        $this->assertStringContainsString('general help topics', $content);
    }

    /** @test */
    public function quick_actions_menu_works()
    {
        $this->actingAs($this->manager);

        // Start conversation and select quick actions
        $startResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $sessionId = $startResponse->json('session_id');

        $actionsResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'Quick Actions',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        $actionsResponse->assertStatus(200);
        $options = $actionsResponse->json('options');
        $this->assertContains(__('chatbot.back_to_main'), $options);
    }

    /** @test */
    public function management_tools_available_for_managers()
    {
        $this->actingAs($this->manager);

        $startResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $sessionId = $startResponse->json('session_id');

        $managementResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'Management Tools',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        $managementResponse->assertStatus(200);
        $options = $managementResponse->json('options');
        $this->assertContains(__('chatbot.user_management'), $options);
        $this->assertContains(__('chatbot.team_settings'), $options);
    }

    /** @test */
    public function financial_reports_available_for_authorized_users()
    {
        $this->actingAs($this->manager);

        $startResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $sessionId = $startResponse->json('session_id');

        $financialResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'Financial Reports',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        $financialResponse->assertStatus(200);
        $options = $financialResponse->json('options');
        $this->assertContains(__('chatbot.monthly_reports'), $options);
        $this->assertContains(__('chatbot.budget_overview'), $options);
    }

    /** @test */
    public function fallback_interpretation_as_document_search()
    {
        // Mock document search for fallback behavior
        $this->mock(DocumentSearchService::class, function (MockInterface $mock) {
            $mock->shouldReceive('search')
                 ->with(\Mockery::any(), 'random query')
                 ->andReturn(collect([]));
        });

        $this->actingAs($this->manager);

        $startResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $sessionId = $startResponse->json('session_id');

        // Send unrecognized input that should trigger document search
        $fallbackResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'random query',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        $fallbackResponse->assertStatus(200);
        $message = $fallbackResponse->json('messages.0.text');
        $this->assertStringContainsString('No documents found', $message);
    }

    /** @test */
    public function conversation_state_persists_across_requests()
    {
        $this->actingAs($this->manager);

        // Start conversation
        $startResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $sessionId = $startResponse->json('session_id');

        // Verify session is cached
        $this->assertTrue(Cache::has($sessionId));

        // Continue conversation
        $continueResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'Get Help',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        $continueResponse->assertStatus(200);
        $this->assertTrue(Cache::has($sessionId));

        // Verify conversation context is maintained
        $conversation = Cache::get($sessionId);
        $this->assertEquals('authenticated', $conversation['type']);
        $this->assertEquals('auth_help_category', $conversation['step']);
    }

    /** @test */
    public function session_cleanup_after_conversation_completion()
    {
        $this->actingAs($this->manager);

        $startResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $sessionId = $startResponse->json('session_id');

        // Navigate to help and complete conversation
        $helpResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'Get Help',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        $completeResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'General Help',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        // Session should be cleaned up after completion
        $this->assertFalse(Cache::has($sessionId));
    }

    /** @test */
    public function user_context_endpoint_returns_proper_information()
    {
        $this->actingAs($this->manager);

        $response = $this->getJson('/api/chatbot/internal/user-context');

        $response->assertStatus(200)
                ->assertJsonStructure([
                    'user_context' => [
                        'user_id',
                        'name',
                        'email',
                        'roles',
                        'current_team',
                        'current_team_id',
                        'accessible_resources',
                        'is_super_admin',
                        'is_team_owner'
                    ],
                    'available_features' => [
                        'document_search',
                        'management_tools',
                        'financial_reports',
                        'admin_features'
                    ],
                    'document_suggestions'
                ]);

        $userContext = $response->json('user_context');
        $this->assertEquals($this->manager->id, $userContext['user_id']);
        $this->assertEquals('Test Manager', $userContext['name']);
        $this->assertEquals($this->team1->id, $userContext['current_team_id']);
        $this->assertFalse($userContext['is_super_admin']);

        $features = $response->json('available_features');
        $this->assertTrue($features['management_tools']);
        $this->assertTrue($features['financial_reports']);
    }

    /** @test */
    public function user_context_endpoint_requires_authentication()
    {
        $response = $this->getJson('/api/chatbot/internal/user-context');
        $response->assertStatus(401);
    }

    /** @test */
    public function search_error_handling_works()
    {
        // Mock document search to throw exception
        $this->mock(DocumentSearchService::class, function (MockInterface $mock) {
            $mock->shouldReceive('getDocumentSuggestions')
                 ->andReturn(['test']);
            
            $mock->shouldReceive('search')
                 ->andThrow(new \Exception('Search service error'));
        });

        $this->actingAs($this->manager);

        $startResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $sessionId = $startResponse->json('session_id');

        // Navigate to search
        $searchResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'Search Documents',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        // Trigger search error
        $errorResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'test query',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        $errorResponse->assertStatus(200);
        $message = $errorResponse->json('messages.0.text');
        $this->assertStringContainsString('error searching', $message);
    }

    /** @test */
    public function different_session_prefixes_for_auth_vs_guest()
    {
        // Guest session
        $guestResponse = $this->postJson('/api/chatbot/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $guestSessionId = $guestResponse->json('session_id');
        $this->assertStringStartsWith('guest_chat_', $guestSessionId);

        // Authenticated session
        $this->actingAs($this->manager);

        $authResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $authSessionId = $authResponse->json('session_id');
        $this->assertStringStartsWith('auth_chat_', $authSessionId);
    }

    /** @test */
    public function back_navigation_returns_to_main_menu()
    {
        $this->mock(DocumentSearchService::class, function (MockInterface $mock) {
            $mock->shouldReceive('getDocumentSuggestions')
                 ->andReturn(['test suggestions']);
        });

        $this->actingAs($this->manager);

        $startResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $sessionId = $startResponse->json('session_id');

        // Navigate to search
        $searchResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'Search Documents',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        // Navigate back
        $backResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'back',
            'session_id' => $sessionId,
            'locale' => 'en'
        ]);

        $backResponse->assertStatus(200);
        $options = $backResponse->json('options');
        $this->assertContains(__('chatbot.search_documents'), $options);
        $this->assertContains(__('chatbot.get_help'), $options);
    }

    /** @test */
    public function bilingual_support_works_for_authenticated_users()
    {
        $this->actingAs($this->manager);

        // Test French
        $frenchResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'fr'
        ]);

        $frenchResponse->assertStatus(200);
        $welcomeMessage = $frenchResponse->json('messages.0.text');
        $this->assertStringContainsString('Bonjour Test Manager', $welcomeMessage);

        // Test English
        $englishResponse = $this->postJson('/api/chatbot/internal/message', [
            'message' => 'start',
            'locale' => 'en'
        ]);

        $englishResponse->assertStatus(200);
        $welcomeMessage = $englishResponse->json('messages.0.text');
        $this->assertStringContainsString('Hello Test Manager', $welcomeMessage);
    }
}
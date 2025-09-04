<?php

namespace Condoedge\Chatbot\Tests\Feature;

use Condoedge\Chatbot\Services\OdooApiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Mockery\MockInterface;
use Tests\TestCase;

class ChatbotControllerTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(OdooApiService::class, function (MockInterface $mock) {
            $mock->shouldReceive('createPartner')->andReturn(123);
            $mock->shouldReceive('createLead')->andReturn(456);
        });
    }

    public function test_can_have_a_full_conversation()
    {
        $sessionId = 'test-session-id';

        // Start conversation
        $response = $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'start']);
        $response->assertOk()->assertJsonPath('messages.0.text', 'Hello! I am here to help you. What is your full name?');

        // Provide name
        $response = $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'John Doe']);
        $response->assertOk()->assertJsonPath('messages.0.text', 'Thank you, John Doe. What is your email address?');

        // Provide email
        $response = $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'john.doe@example.com']);
        $response->assertOk()
            ->assertJsonPath('messages.0.text', 'Great. What is the reason for your inquiry today?')
            ->assertJsonPath('options', ['Purchase', 'Management', 'Support', 'Other']);

        // Provide inquiry type
        $response = $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'Purchase']);
        $response->assertOk()->assertJsonPath('messages.0.text', 'Thank you for your inquiry. Our team will get back to you shortly.');

        // Ensure cache is cleared
        $this->assertNull(Cache::get($sessionId));
    }

    public function test_it_handles_invalid_email()
    {
        $sessionId = 'test-session-id';

        // Start and provide name
        $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'start']);
        $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'Jane Doe']);

        // Provide invalid email
        $response = $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'invalid-email']);
        $response->assertOk()->assertJsonPath('messages.0.text', 'Please provide a valid email address.');

        // Ensure conversation step has not advanced
        $conversation = Cache::get($sessionId);
        $this->assertEquals('get_email', $conversation['step']);
    }

    public function test_it_handles_odoo_partner_creation_failure()
    {
        $this->mock(OdooApiService::class, function (MockInterface $mock) {
            $mock->shouldReceive('createPartner')->andReturn(null);
        });

        $sessionId = 'test-session-id';

        // Proceed until the final step
        $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'start']);
        $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'John Doe']);
        $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'john.doe@example.com']);
        $response = $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'Purchase']);

        $response->assertJsonPath(
            'messages.0.text',
            'I am sorry, there was an error creating your contact. Please try again later.'
        );
    }

    public function test_it_handles_odoo_lead_creation_failure()
    {
        $this->mock(OdooApiService::class, function (MockInterface $mock) {
            $mock->shouldReceive('createPartner')->andReturn(123);
            $mock->shouldReceive('createLead')->andReturn(null);
        });

        $sessionId = 'test-session-id';

        // Proceed until the final step
        $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'start']);
        $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'John Doe']);
        $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'john.doe@example.com']);
        $response = $this->postJson('/api/chatbot/message', ['session_id' => $sessionId, 'message' => 'Purchase']);

        // When partner creation succeeds but lead creation fails, 
        // the user still gets a success message since their contact was created
        $response->assertJsonPath(
            'messages.0.text',
            'Thank you for your inquiry. Our team will get back to you shortly.'
        );
    }
}

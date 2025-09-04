<?php

namespace Condoedge\Chatbot\Console\Commands;

use Condoedge\Chatbot\Http\Controllers\ChatbotController;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class TestChatbotFlow extends Command
{
    protected $signature = 'test:chatbot';
    protected $description = 'Test the complete chatbot flow with Odoo integration';

    public function handle()
    {
        $this->info('🤖 Testing Complete Chatbot Flow...');
        $this->newLine();

        $controller = app(ChatbotController::class);
        $sessionId = 'test_session_' . time();

        try {
            // Step 1: Start conversation
            $this->line('Step 1: Starting conversation...');
            $request = new Request(['message' => 'start', 'session_id' => $sessionId, 'locale' => 'en']);
            $response1 = $controller->message($request);
            $data1 = $response1->getData(true);
            $this->info('Bot: ' . $data1['messages'][0]['text']);
            $this->newLine();

            // Step 2: Provide name
            $this->line('Step 2: Providing name...');
            $request = new Request(['message' => 'John Test User', 'session_id' => $sessionId, 'locale' => 'en']);
            $response2 = $controller->message($request);
            $data2 = $response2->getData(true);
            $this->info('Bot: ' . $data2['messages'][0]['text']);
            $this->newLine();

            // Step 3: Provide email
            $this->line('Step 3: Providing email...');
            $request = new Request(['message' => 'john.test@condoedge-chatbot-test.com', 'session_id' => $sessionId, 'locale' => 'en']);
            $response3 = $controller->message($request);
            $data3 = $response3->getData(true);
            $this->info('Bot: ' . $data3['messages'][0]['text']);
            if (isset($data3['options'])) {
                $this->line('Options: ' . implode(', ', $data3['options']));
            }
            $this->newLine();

            // Step 4: Select inquiry type (this should create partner and lead)
            $this->line('Step 4: Selecting inquiry type (this will create partner and lead)...');
            $request = new Request(['message' => 'Purchase', 'session_id' => $sessionId, 'locale' => 'en']);
            $response4 = $controller->message($request);
            $data4 = $response4->getData(true);
            $this->info('Bot: ' . $data4['messages'][0]['text']);
            $this->newLine();

            $this->info('✅ Chatbot flow completed successfully!');
            $this->line('Check Odoo to verify both partner and lead were created.');
            $this->line('Also check Laravel logs for any integration details.');

        } catch (\Exception $e) {
            $this->error('❌ Chatbot flow failed: ' . $e->getMessage());
            $this->line('Error details: ' . $e->getTraceAsString());
        }
    }
}
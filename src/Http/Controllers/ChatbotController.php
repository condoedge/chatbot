<?php

namespace Condoedge\Chatbot\Http\Controllers;

use App\Http\Controllers\Controller;
use Condoedge\Chatbot\Services\OdooApiService;
use Condoedge\Chatbot\Services\ChatbotPermissionService;
use Condoedge\Chatbot\Services\DocumentSearchService;
use Condoedge\Chatbot\Services\AI\ChatbotOrchestratorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class ChatbotController extends Controller
{
    protected $odooApiService;
    protected $permissionService;
    protected $documentService;
    protected $aiOrchestrator;

    public function __construct(
        OdooApiService $odooApiService,
        ChatbotPermissionService $permissionService,
        DocumentSearchService $documentService,
        ChatbotOrchestratorService $aiOrchestrator
    ) {
        $this->odooApiService = $odooApiService;
        $this->permissionService = $permissionService;
        $this->documentService = $documentService;
        $this->aiOrchestrator = $aiOrchestrator;
    }

    public function message(Request $request)
    {
        // Set locale if provided
        if ($request->has('locale')) {
            app()->setLocale($request->input('locale'));
        } else {
            app()->setLocale('en');
        }

        $user = Auth::user();
        $isAuthenticated = $user !== null;

        // Use different session prefixes for authenticated vs guest users
        $sessionPrefix = $isAuthenticated ? 'auth_chat_' : 'guest_chat_';
        $sessionId = $request->input('session_id') ?: $sessionPrefix . session()->getId() . ($isAuthenticated ? '_' . $user->id : '');

        // Route to appropriate conversation handler
        if ($isAuthenticated) {
            return $this->handleAuthenticatedConversation($request, $user, $sessionId);
        } else {
            return $this->handleGuestConversation($request, $sessionId);
        }
    }

    /**
     * Handle conversation for guest users with AI support and lead capture fallback
     */
    protected function handleGuestConversation(Request $request, string $sessionId)
    {
        $conversation = Cache::get($sessionId, [
            'step' => 'start',
            'data' => [],
            'type' => 'guest',
            'mode' => 'ai' // Start with AI mode
        ]);

        $userInput = $request->input('message');

        // Try AI first if available and not in lead capture mode
        if ($conversation['mode'] === 'ai' && $this->shouldUseAIForGuest($userInput, $conversation)) {
            try {
                $aiResponse = $this->handleGuestAIConversation($userInput, $conversation, $sessionId);
                if ($aiResponse) {
                    Cache::put($sessionId, $conversation, now()->addMinutes(30));
                    $aiResponse['session_id'] = $sessionId;
                    return response()->json($aiResponse);
                }
            } catch (\Exception $e) {
                Log::info('Guest AI conversation failed, falling back to lead capture', [
                    'error' => $e->getMessage(),
                    'session_id' => $sessionId
                ]);
            }
        }

        // Fallback to traditional lead capture flow
        $response = $this->handleGuestLeadCapture($userInput, $conversation);

        if ($conversation['step'] === 'complete') {
            Cache::forget($sessionId);
        } else {
            Cache::put($sessionId, $conversation, now()->addMinutes(30));
        }

        $response['session_id'] = $sessionId;
        return response()->json($response);
    }

    /**
     * Handle AI conversation for guest users
     */
    protected function handleGuestAIConversation(string $userInput, array &$conversation, string $sessionId): ?array
    {
        // Check if AI orchestrator is available
        if (!$this->aiOrchestrator->isAvailable()) {
            return null;
        }

        // Note: Removed automatic lead capture fallback to let AI handle lead collection with tools

        try {
            // Get conversation history for AI context
            $conversationHistory = $conversation['messages'] ?? [];

            // Get current locale
            $locale = app()->getLocale();
            
            // Process with AI orchestrator (no user context for guests)
            $aiResponse = $this->aiOrchestrator->processMessage(
                $userInput,
                null, // No user for guests
                $conversationHistory,
                $sessionId,
                ['locale' => $locale] // Pass locale in additional context
            );

            // Update conversation history
            $conversation['messages'][] = [
                'role' => 'user',
                'content' => $userInput,
                'timestamp' => now()->toISOString()
            ];

            if (isset($aiResponse['messages'][0]['text'])) {
                $conversation['messages'][] = [
                    'role' => 'assistant',
                    'content' => $aiResponse['messages'][0]['text'],
                    'timestamp' => now()->toISOString()
                ];
            }

            // Limit conversation history
            $maxMessages = config('chatbot.conversation.context_window', 10) * 2;
            if (count($conversation['messages']) > $maxMessages) {
                $conversation['messages'] = array_slice($conversation['messages'], -$maxMessages);
            }

            // Only add lead capture options if the AI response suggests it or user seems stuck
            if (!isset($aiResponse['options']) || empty($aiResponse['options'])) {
                // Don't automatically add options - let the conversation be natural
                // Options will be added by the AI itself if needed or if conversation gets stuck
            }

            return $aiResponse;

        } catch (\Exception $e) {
            Log::error('Guest AI conversation failed', [
                'error' => $e->getMessage(),
                'session_id' => $sessionId,
                'user_input' => $userInput
            ]);
            return null;
        }
    }

    /**
     * Handle traditional lead capture flow for guests
     */
    protected function handleGuestLeadCapture(string $userInput, array &$conversation): array
    {
        $response = [];

        switch ($conversation['step']) {
            case 'start':
                $response = $this->handleGuestStart($conversation);
                break;
            case 'get_name':
                $response = $this->handleGetName($userInput, $conversation);
                break;
            case 'get_email':
                $response = $this->handleGetEmail($userInput, $conversation);
                break;
            case 'get_inquiry_type':
                $response = $this->handleGetInquiryType($userInput, $conversation);
                break;
            default:
                $response = $this->jsonResponse([__('chatbot.sorry_not_understand')]);
                break;
        }

        return $response;
    }

    /**
     * Determine if we should use AI for guest conversation
     */
    protected function shouldUseAIForGuest(string $userInput, array $conversation): bool
    {
        // Don't use AI if explicitly in lead capture mode
        if ($conversation['mode'] === 'lead_capture') {
            return false;
        }

        // Don't use AI if already in middle of lead capture flow
        if (in_array($conversation['step'] ?? 'start', ['get_name', 'get_email', 'get_inquiry_type'])) {
            return false;
        }

        // Use AI if available and enabled for guests
        return config('chatbot.guest_ai_enabled', true) && $this->aiOrchestrator->isAvailable();
    }

    /**
     * Check if user input is requesting lead capture
     */
    protected function isLeadCaptureRequest(string $userInput): bool
    {
        $leadTriggers = [
            'contact', 'quote', 'sales', 'demo', 'pricing', 'buy', 'purchase',
            'talk to someone', 'speak to', 'human', 'representative'
        ];

        $inputLower = strtolower($userInput);
        
        foreach ($leadTriggers as $trigger) {
            if (str_contains($inputLower, $trigger)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Handle conversation for authenticated users using AI orchestrator
     */
    protected function handleAuthenticatedConversation(Request $request, $user, string $sessionId)
    {
        $conversation = Cache::get($sessionId, [
            'messages' => [],
            'type' => 'authenticated',
            'user_context' => $this->permissionService->getUserContext($user),
            'ai_enabled' => true
        ]);

        $userInput = $request->input('message');
        
        // Handle special commands that bypass AI
        if ($this->shouldBypassAI($userInput)) {
            return $this->handleSpecialCommands($userInput, $user, $conversation, $sessionId);
        }

        try {
            // Check if AI orchestrator is available
            if (!$this->aiOrchestrator->isAvailable()) {
                Log::warning('AI orchestrator unavailable, falling back to rule-based system', [
                    'user_id' => $user->id,
                    'session_id' => $sessionId
                ]);
                return $this->handleFallbackConversation($userInput, $user, $conversation, $sessionId);
            }

            // Additional safety check for OpenAI configuration
            if (empty(config('openai.api_key'))) {
                Log::warning('OpenAI API key not configured, falling back to rule-based system', [
                    'user_id' => $user->id,
                    'session_id' => $sessionId
                ]);
                return $this->handleFallbackConversation($userInput, $user, $conversation, $sessionId);
            }

            // Get conversation history for context
            $conversationHistory = $conversation['messages'] ?? [];

            // Get current locale
            $locale = app()->getLocale();

            // Process message with AI orchestrator
            $aiResponse = $this->aiOrchestrator->processMessage(
                $userInput,
                $user,
                $conversationHistory,
                $sessionId,
                ['locale' => $locale] // Pass locale in additional context
            );

            // Update conversation history
            $conversation['messages'][] = [
                'role' => 'user',
                'content' => $userInput,
                'timestamp' => now()->toISOString()
            ];

            if (isset($aiResponse['messages'][0]['text'])) {
                $conversation['messages'][] = [
                    'role' => 'assistant',
                    'content' => $aiResponse['messages'][0]['text'],
                    'timestamp' => now()->toISOString(),
                    'metadata' => $aiResponse['metadata'] ?? []
                ];
            }

            // Limit conversation history to prevent cache bloat
            $maxMessages = config('chatbot.conversation.context_window', 10) * 2; // user + assistant pairs
            if (count($conversation['messages']) > $maxMessages) {
                $conversation['messages'] = array_slice($conversation['messages'], -$maxMessages);
            }

            // Cache the updated conversation
            Cache::put($sessionId, $conversation, now()->addMinutes(30));

            // Add session metadata
            $aiResponse['session_id'] = $sessionId;
            $aiResponse['user_context'] = $conversation['user_context'];

            return response()->json($aiResponse);

        } catch (\Exception $e) {
            Log::error('AI conversation failed, falling back to rule-based system', [
                'user_id' => $user->id,
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
                'user_input' => $userInput
            ]);

            // Fallback to rule-based system
            return $this->handleFallbackConversation($userInput, $user, $conversation, $sessionId);
        }
    }

    // Helper to format all responses consistently
    protected function jsonResponse($messages = [], $options = [])
    {
        $payload = [];
        if($messages) {
            $payload['messages'] = collect($messages)->map(fn($msg) => ['author' => 'bot', 'text' => $msg])->all();
        }
        if($options) {
            $payload['options'] = $options; // For future use with buttons
        }
        return $payload;
    }

    protected function handleGuestStart(&$conversation)
    {
        $conversation['step'] = 'get_name';
        return $this->jsonResponse([__('chatbot.greeting')]);
    }

    /**
     * Handle start for authenticated users
     */
    protected function handleAuthStart($user, &$conversation)
    {
        $userName = $user->name ?? $user->email;
        $teamName = $user->getCurrentTeam()?->name ?? 'your team';

        $conversation['step'] = 'auth_main_menu';

        $welcomeMessage = __('chatbot.auth_welcome', [
            'name' => $userName,
            'team' => $teamName
        ]);

        $options = [
            __('chatbot.search_documents'),
            __('chatbot.get_help'),
            __('chatbot.quick_actions'),
        ];

        // Add role-specific options
        if ($this->permissionService->canAccess($user, 'management_tools')) {
            $options[] = __('chatbot.management_tools');
        }

        if ($this->permissionService->canAccess($user, 'financial_data')) {
            $options[] = __('chatbot.financial_reports');
        }

        return $this->jsonResponse([$welcomeMessage], $options);
    }

    /**
     * Handle main menu selection for authenticated users
     */
    protected function handleAuthMainMenu($userInput, $user, &$conversation)
    {
        $input = strtolower(trim($userInput));

        // Handle 'start' message - reset to main menu
        if ($input === 'start') {
            return $this->handleAuthStart($user, $conversation);
        }

        if (str_contains($input, 'document') || str_contains($input, 'search')) {
            $conversation['step'] = 'auth_document_search';

            $suggestions = $this->documentService->getDocumentSuggestions($user);
            $message = __('chatbot.document_search_prompt') . "\n\n" .
                      __('chatbot.suggestions') . ": " . implode(', ', $suggestions);

            return $this->jsonResponse([$message]);

        } elseif (str_contains($input, 'help')) {
            $conversation['step'] = 'auth_help_category';

            $options = [
                __('chatbot.general_help'),
                __('chatbot.platform_guide'),
                __('chatbot.contact_support'),
            ];

            return $this->jsonResponse([__('chatbot.help_category_prompt')], $options);

        } elseif (str_contains($input, 'action')) {
            return $this->handleQuickActions($user, $conversation);

        } elseif (str_contains($input, 'management') &&
                  $this->permissionService->canAccess($user, 'management_tools')) {
            return $this->handleManagementTools($user, $conversation);

        } elseif (str_contains($input, 'financial') &&
                  $this->permissionService->canAccess($user, 'financial_data')) {
            return $this->handleFinancialReports($user, $conversation);

        } else {
            return $this->handleAuthDefault($userInput, $user, $conversation);
        }
    }

    /**
     * Handle document search for authenticated users
     */
    protected function handleDocumentSearch($userInput, $user, &$conversation)
    {
        if (strtolower(trim($userInput)) === 'back') {
            $conversation['step'] = 'auth_main_menu';
            return $this->handleAuthStart($user, $conversation);
        }

        try {
            $results = $this->documentService->search($user, $userInput);

            if ($results->isEmpty()) {
                $message = __('chatbot.no_documents_found', ['query' => $userInput]);
                $conversation['step'] = 'auth_main_menu';
                return $this->jsonResponse([$message]);
            }

            $responseMessages = [__('chatbot.documents_found', ['count' => $results->count()])];

            foreach ($results->take(3) as $index => $result) {
                $responseMessages[] = sprintf(
                    "%d. **%s**\n%s\n*Type: %s*",
                    $index + 1,
                    $result['title'],
                    $result['content'],
                    $result['type']
                );
            }

            if ($results->count() > 3) {
                $responseMessages[] = __('chatbot.more_results_available');
            }

            $responseMessages[] = __('chatbot.search_again_prompt');

            return $this->jsonResponse($responseMessages);

        } catch (\Exception $e) {
            \Log::error('Document search failed for user ' . $user->id, [
                'query' => $userInput,
                'error' => $e->getMessage()
            ]);

            $conversation['step'] = 'auth_main_menu';
            return $this->jsonResponse([__('chatbot.search_error')]);
        }
    }

    /**
     * Handle help category selection
     */
    protected function handleHelpCategory($userInput, $user, &$conversation)
    {
        $input = strtolower(trim($userInput));

        if (str_contains($input, 'general')) {
            $conversation['step'] = 'complete';
            return $this->jsonResponse([__('chatbot.general_help_content')]);

        } elseif (str_contains($input, 'platform')) {
            $conversation['step'] = 'complete';
            return $this->jsonResponse([__('chatbot.platform_guide_content')]);

        } elseif (str_contains($input, 'support')) {
            $conversation['step'] = 'complete';
            return $this->jsonResponse([__('chatbot.contact_support_info')]);

        } else {
            return $this->jsonResponse([__('chatbot.invalid_help_option')]);
        }
    }

    /**
     * Handle quick actions
     */
    protected function handleQuickActions($user, &$conversation)
    {
        $actions = [];

        if ($this->permissionService->canAccess($user, 'team_documents')) {
            $actions[] = __('chatbot.view_team_updates');
        }

        if ($this->permissionService->canAccess($user, 'union_documents')) {
            $actions[] = __('chatbot.check_union_status');
        }

        $actions[] = __('chatbot.view_notifications');
        $actions[] = __('chatbot.back_to_main');

        $conversation['step'] = 'auth_main_menu';
        return $this->jsonResponse([__('chatbot.quick_actions_available')], $actions);
    }

    /**
     * Handle management tools
     */
    protected function handleManagementTools($user, &$conversation)
    {
        $tools = [
            __('chatbot.user_management'),
            __('chatbot.team_settings'),
            __('chatbot.reports_dashboard'),
            __('chatbot.back_to_main'),
        ];

        $conversation['step'] = 'auth_main_menu';
        return $this->jsonResponse([__('chatbot.management_tools_available')], $tools);
    }

    /**
     * Handle financial reports
     */
    protected function handleFinancialReports($user, &$conversation)
    {
        $reports = [
            __('chatbot.monthly_reports'),
            __('chatbot.budget_overview'),
            __('chatbot.expense_tracking'),
            __('chatbot.back_to_main'),
        ];

        $conversation['step'] = 'auth_main_menu';
        return $this->jsonResponse([__('chatbot.financial_reports_available')], $reports);
    }

    /**
     * Handle default/fallback for authenticated users
     */
    protected function handleAuthDefault($userInput, $user, &$conversation)
    {
        // Try to interpret the input as a document search
        if (strlen($userInput) > 3) {
            $conversation['step'] = 'auth_document_search';
            return $this->handleDocumentSearch($userInput, $user, $conversation);
        }

        // Fallback to main menu
        $conversation['step'] = 'auth_main_menu';
        return $this->jsonResponse([__('chatbot.not_understood_auth')]);
    }

    protected function handleGetName($name, &$conversation)
    {
        $conversation['data']['name'] = $name;
        $conversation['step'] = 'get_email';
        return $this->jsonResponse([__('chatbot.thank_you_name', ['name' => $name])]);
    }

    protected function handleGetEmail($email, &$conversation)
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->jsonResponse([__('chatbot.invalid_email')]);
        }

        $conversation['data']['email'] = $email;
        $conversation['step'] = 'get_inquiry_type';
        return $this->jsonResponse(
            [__('chatbot.inquiry_question')],
            array_values(__('chatbot.inquiry_options'))
        );
    }

    protected function handleGetInquiryType($inquiryType, &$conversation)
    {
        $conversation['data']['inquiry_type'] = $inquiryType;

        try {
            $partnerId = $this->odooApiService->createPartner([
                'name' => $conversation['data']['name'],
                'email' => $conversation['data']['email'],
            ]);

            if (!$partnerId) {
                return $this->jsonResponse([__('chatbot.error_creating_contact')]);
            }

            $leadId = $this->odooApiService->createLead([
                'name' => "New Lead from CondoEdge Chatbot: {$inquiryType}",
                'partner_id' => $partnerId,
                'type' => 'lead',
                'description' => "Lead generated from CondoEdge chatbot. Inquiry type: {$inquiryType}. Source: CondoEdge Chatbot",
            ]);

            if (!$leadId) {
                \Log::error('Chatbot: Failed to create lead for partner ' . $partnerId);
                // Continue anyway since partner was created successfully
            } else {
                \Log::info('Chatbot: Successfully created lead ' . $leadId . ' for partner ' . $partnerId);
            }

            $conversation['step'] = 'complete';

            return $this->jsonResponse([__('chatbot.thank_you_complete')]);
        } catch (\Exception $e) {
            // Log the error for debugging but provide a user-friendly message
            \Log::error('Chatbot Odoo API Error: ' . $e->getMessage());

            $conversation['step'] = 'complete';

            return $this->jsonResponse([__('chatbot.thank_you_error')]);
        }
    }

    /**
     * Check if user input should bypass AI processing
     */
    protected function shouldBypassAI(string $userInput): bool
    {
        $bypassCommands = [
            '/help', '/status', '/reset', '/debug', '/menu', '/fallback'
        ];

        $input = strtolower(trim($userInput));
        
        foreach ($bypassCommands as $command) {
            if (str_starts_with($input, $command)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Handle special commands that bypass AI
     */
    protected function handleSpecialCommands(string $userInput, $user, array $conversation, string $sessionId)
    {
        $input = strtolower(trim($userInput));

        if (str_starts_with($input, '/help')) {
            return $this->handleHelpCommand($user, $sessionId);
        }

        if (str_starts_with($input, '/status')) {
            return $this->handleStatusCommand($user, $sessionId);
        }

        if (str_starts_with($input, '/reset')) {
            return $this->handleResetCommand($user, $sessionId);
        }

        if (str_starts_with($input, '/menu')) {
            return $this->handleMenuCommand($user, $sessionId);
        }

        if (str_starts_with($input, '/fallback')) {
            return $this->handleFallbackConversation($userInput, $user, $conversation, $sessionId);
        }

        // Default fallback for unrecognized commands
        return response()->json([
            'messages' => [
                ['author' => 'bot', 'text' => 'Unknown command. Type /help for available commands.']
            ],
            'session_id' => $sessionId
        ]);
    }

    /**
     * Handle help command
     */
    protected function handleHelpCommand($user, string $sessionId)
    {
        $helpText = "**Available Commands:**\n\n";
        $helpText .= "• `/help` - Show this help message\n";
        $helpText .= "• `/status` - Check AI system status\n";
        $helpText .= "• `/reset` - Reset conversation\n";
        $helpText .= "• `/menu` - Show main menu options\n";
        $helpText .= "• `/fallback` - Use rule-based system\n\n";
        $helpText .= "**AI Features:**\n";
        $helpText .= "• Ask questions in natural language\n";
        $helpText .= "• Search documents with semantic search\n";
        $helpText .= "• Get help with CondoEdge features\n";
        $helpText .= "• Create leads and contacts\n";

        return response()->json([
            'messages' => [
                ['author' => 'bot', 'text' => $helpText]
            ],
            'options' => ['Search Documents', 'Get Help', 'Ask a Question'],
            'session_id' => $sessionId
        ]);
    }

    /**
     * Handle status command
     */
    protected function handleStatusCommand($user, string $sessionId)
    {
        $status = $this->aiOrchestrator->getStatus();
        
        $statusText = "**AI System Status:**\n\n";
        $statusText .= "• AI Enabled: " . ($status['ai_enabled'] ? '✅ Yes' : '❌ No') . "\n";
        $statusText .= "• OpenAI Available: " . ($status['openai_available'] ? '✅ Yes' : '❌ No') . "\n";
        $statusText .= "• Fallback Enabled: " . ($status['fallback_enabled'] ? '✅ Yes' : '❌ No') . "\n";
        $statusText .= "• Tools Registered: " . $status['tools_registered'] . "\n";
        
        if (!empty($status['available_tools'])) {
            $statusText .= "• Available Tools: " . implode(', ', $status['available_tools']) . "\n";
        }

        return response()->json([
            'messages' => [
                ['author' => 'bot', 'text' => $statusText]
            ],
            'session_id' => $sessionId
        ]);
    }

    /**
     * Handle reset command
     */
    protected function handleResetCommand($user, string $sessionId)
    {
        // Clear the conversation cache
        Cache::forget($sessionId);

        $userName = $user->name ?? $user->email;
        $welcomeMessage = "Hello {$userName}! I've reset our conversation. How can I help you today?";

        return response()->json([
            'messages' => [
                ['author' => 'bot', 'text' => $welcomeMessage]
            ],
            'options' => ['Search Documents', 'Get Help', 'Ask a Question'],
            'session_id' => $sessionId
        ]);
    }

    /**
     * Handle menu command
     */
    protected function handleMenuCommand($user, string $sessionId)
    {
        $options = ['Search Documents', 'Get Help', 'Ask a Question'];

        // Add role-specific options
        if ($this->permissionService->canAccess($user, 'management_tools')) {
            $options[] = 'Management Tools';
        }

        if ($this->permissionService->canAccess($user, 'financial_data')) {
            $options[] = 'Financial Reports';
        }

        return response()->json([
            'messages' => [
                ['author' => 'bot', 'text' => 'Here are the available options:']
            ],
            'options' => $options,
            'session_id' => $sessionId
        ]);
    }

    /**
     * Handle fallback to rule-based conversation when AI is unavailable
     */
    protected function handleFallbackConversation(string $userInput, $user, array $conversation, string $sessionId)
    {
        // Convert AI conversation format to rule-based format
        $legacyConversation = [
            'step' => 'auth_main_menu',
            'data' => [],
            'type' => 'authenticated',
            'user_context' => $conversation['user_context'] ?? $this->permissionService->getUserContext($user)
        ];

        // Route to legacy handler based on input
        $input = strtolower(trim($userInput));
        
        if ($input === 'start' || $input === '/menu') {
            $response = $this->handleAuthStart($user, $legacyConversation);
        } elseif (str_contains($input, 'document') || str_contains($input, 'search')) {
            $legacyConversation['step'] = 'auth_document_search';
            $response = $this->handleDocumentSearch($userInput, $user, $legacyConversation);
        } elseif (str_contains($input, 'help')) {
            $legacyConversation['step'] = 'auth_help_category';
            $response = $this->handleHelpCategory($userInput, $user, $legacyConversation);
        } else {
            $response = $this->handleAuthDefault($userInput, $user, $legacyConversation);
        }

        // Add fallback indicator
        if (isset($response['messages']) && is_array($response['messages'])) {
            $response['messages'][] = [
                'author' => 'bot', 
                'text' => '*Note: Using fallback mode. AI features temporarily unavailable.*'
            ];
        }

        $response['session_id'] = $sessionId;
        $response['fallback_mode'] = true;

        return response()->json($response);
    }

    /**
     * Get user context for authenticated chatbot interface
     */
    public function getUserContext(Request $request)
    {
        $user = Auth::user();

        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $context = $this->permissionService->getUserContext($user);

        return response()->json([
            'user_context' => $context,
            'available_features' => [
                'document_search' => $this->permissionService->canAccess($user, 'team_documents') ||
                                   $this->permissionService->canAccess($user, 'union_documents'),
                'management_tools' => $this->permissionService->canAccess($user, 'management_tools'),
                'financial_reports' => $this->permissionService->canAccess($user, 'financial_data'),
                'admin_features' => $this->permissionService->canAccess($user, 'administrative_docs'),
                'ai_enabled' => $this->aiOrchestrator->isAvailable(),
            ],
            'document_suggestions' => $this->documentService->getDocumentSuggestions($user),
            'ai_status' => $this->aiOrchestrator->getStatus()
        ]);
    }
}

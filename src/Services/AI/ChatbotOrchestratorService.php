<?php

namespace Condoedge\Chatbot\Services\AI;

use App\Models\User;
use Condoedge\Chatbot\Services\ChatbotPermissionService;
use Condoedge\Chatbot\Services\AI\ToolRegistryService;
use Condoedge\Chatbot\Services\AI\ChatbotMonitoringService;
use Condoedge\Chatbot\Services\AI\ChatbotAnalyticsService;
use Condoedge\Chatbot\Services\AI\CondoEdgeKnowledgeService;
use Condoedge\Chatbot\Services\AI\ConversationContextService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class ChatbotOrchestratorService
{
    protected OpenAIService $openAIService;
    protected ChatbotPermissionService $permissionService;
    protected ToolRegistryService $toolRegistry;
    protected ChatbotMonitoringService $monitoringService;
    protected ChatbotAnalyticsService $analyticsService;
    protected array $config;

    public function __construct(
        OpenAIService $openAIService,
        ChatbotPermissionService $permissionService,
        ToolRegistryService $toolRegistry,
        ChatbotMonitoringService $monitoringService,
        ChatbotAnalyticsService $analyticsService
    ) {
        $this->openAIService = $openAIService;
        $this->permissionService = $permissionService;
        $this->toolRegistry = $toolRegistry;
        $this->monitoringService = $monitoringService;
        $this->analyticsService = $analyticsService;
        $this->config = config('chatbot', []);
    }

    /**
     * Register available tools (delegates to ToolRegistry)
     */
    public function registerTool(string $name, $tool): void
    {
        $this->toolRegistry->registerTool($name, $tool);
    }

    /**
     * Process user message with AI orchestration
     */
    public function processMessage(
        string $userMessage, 
        User $user = null, 
        array $conversationHistory = [], 
        string $sessionId = null,
        array $additionalContext = []
    ): array {
        $startTime = microtime(true);
        $response = null;
        $error = null;
        
        try {
            // Check if AI is enabled, otherwise fallback
            if (!($this->config['ai_enabled'] ?? true)) {
                $response = $this->fallbackToRuleBasedSystem($userMessage, $user, $conversationHistory);
                return $response;
            }

            // Moderate content for safety
            $moderation = $this->openAIService->moderateContent($userMessage);
            if ($moderation['flagged']) {
                $error = 'Content flagged by moderation system';
                $response = $this->createErrorResponse($error, $sessionId);
                return $response;
            }

            // Build conversation context
            $context = $this->buildConversationContext($user, $conversationHistory, $additionalContext);
            
            // Prepare messages for AI
            $messages = $this->prepareMessages($userMessage, $context, $conversationHistory);

            // Determine if tools should be used
            $shouldUseTool = $this->shouldUseTool($userMessage, $user);
            
            if ($shouldUseTool) {
                $response = $this->processWithTools($messages, $user, $sessionId);
            } else {
                $response = $this->processWithoutTools($messages, $user, $sessionId);
            }

            return $response;

        } catch (\Exception $e) {
            $error = $e->getMessage();
            
            Log::error('Chatbot orchestrator failed', [
                'error' => $error,
                'user_id' => $user?->id,
                'message' => $userMessage,
                'session_id' => $sessionId
            ]);

            // Log error with monitoring service
            $this->monitoringService->logError('orchestrator', $e, [
                'user_id' => $user?->id,
                'session_id' => $sessionId,
                'user_message' => $userMessage
            ]);

            // Fallback to rule-based system on error
            $response = $this->fallbackToRuleBasedSystem($userMessage, $user, $conversationHistory);
            return $response;
            
        } finally {
            // Log conversation metrics
            $responseTime = (microtime(true) - $startTime) * 1000;
            
            $this->monitoringService->logConversation([
                'user_id' => $user?->id,
                'session_id' => $sessionId,
                'message_type' => $user ? 'authenticated' : 'guest',
                'ai_powered' => isset($response['metadata']['ai_powered']) ? $response['metadata']['ai_powered'] : false,
                'tool_used' => isset($response['metadata']['tool_used']) ? $response['metadata']['tool_used'] : null,
                'response_time_ms' => $responseTime,
                'token_usage' => $response['metadata']['token_usage'] ?? null,
                'error_occurred' => $error !== null,
                'error_type' => $error ? 'orchestrator_error' : null,
                'user_input' => $userMessage,
                'bot_response' => $response['messages'][0]['text'] ?? null,
            ]);

            // Log analytics to database
            if ($sessionId) {
                try {
                    // Log user message
                    $this->analyticsService->logMessage($sessionId, 'user', $userMessage, $user);

                    // Log bot response
                    if (isset($response['messages'][0]['text'])) {
                        $this->analyticsService->logMessage($sessionId, 'assistant', $response['messages'][0]['text'], $user, $response['metadata'] ?? []);
                    }

                    // Log error if occurred
                    if ($error) {
                        $this->analyticsService->logError($sessionId, 'orchestrator_error', $error, $user, [
                            'user_message' => $userMessage,
                            'fallback_used' => true,
                        ]);
                    }
                } catch (\Exception $analyticsError) {
                    Log::warning('Failed to log analytics', [
                        'session_id' => $sessionId,
                        'error' => $analyticsError->getMessage(),
                    ]);
                }
            }
        }
    }

    /**
     * Process message with tool usage
     */
    protected function processWithTools(array $messages, User $user = null, string $sessionId = null): array
    {
        // Get available tools for user
        $availableTools = $this->getAvailableTools($user);
        
        // Add tool information to system message
        $toolPrompt = $this->buildToolPrompt($availableTools);
        $messages[0]['content'] .= "\n\n" . $toolPrompt;

        // Get AI response
        $aiResponse = $this->openAIService->createChatCompletion($messages);
        
        // Log AI response to analytics
        if ($sessionId) {
            $this->analyticsService->logAIResponse(
                $sessionId, 
                $aiResponse, 
                $user, 
                null, 
                (int) $aiResponse['response_time_ms']
            );
        }
        
        // Parse AI response for tool calls
        $toolCalls = $this->parseToolCalls($aiResponse['content']);
        
        if (!empty($toolCalls)) {
            return $this->executeTool($toolCalls[0], $user, $sessionId, $aiResponse);
        }

        // Return direct AI response if no tools needed
        return $this->createSuccessResponse($aiResponse['content'], [], $sessionId, $aiResponse);
    }

    /**
     * Process message without tool usage
     */
    protected function processWithoutTools(array $messages, User $user = null, string $sessionId = null): array
    {
        $aiResponse = $this->openAIService->createChatCompletion($messages);
        
        return $this->createSuccessResponse($aiResponse['content'], [], $sessionId, $aiResponse);
    }

    /**
     * Build conversation context
     */
    protected function buildConversationContext(User $user = null, array $conversationHistory = [], array $additionalContext = []): array
    {
        $context = [];

        if ($user) {
            $userContext = $this->permissionService->getUserContext($user);
            $context = [
                'user_type' => 'authenticated',
                'user_name' => $user->name,
                'team_name' => $userContext['current_team'],
                'accessible_resources' => $userContext['accessible_resources'],
                'is_super_admin' => $userContext['is_super_admin'],
            ];
        } else {
            $context = [
                'user_type' => 'guest',
            ];
        }

        // Merge additional context (like locale)
        return array_merge($context, $additionalContext);
    }

    /**
     * Prepare messages for AI
     */
    protected function prepareMessages(string $userMessage, array $context, array $conversationHistory): array
    {
        $messages = [];

        // Add system message
        $systemMessage = $this->openAIService->buildSystemMessage($context['user_type'], $context);
        $messages[] = $systemMessage;

        // Add conversation history (limited)
        $historyLimit = $this->config['conversation']['context_window'] ?? 10;
        $recentHistory = array_slice($conversationHistory, -$historyLimit);
        
        foreach ($recentHistory as $message) {
            $messages[] = [
                'role' => $message['role'] ?? 'user',
                'content' => $message['content'] ?? $message['message'] ?? ''
            ];
        }

        // Add current user message
        $messages[] = [
            'role' => 'user',
            'content' => $userMessage
        ];

        return $messages;
    }

    /**
     * Determine if tools should be used
     */
    protected function shouldUseTool(string $userMessage, User $user = null): bool
    {
        $toolTriggers = [
            'search', 'find', 'document', 'file', 'help',
            'list', 'show', 'browse', 'available', 'accessible',
            'create', 'lead', 'contact', 'form',
            'report', 'financial', 'management', 'team',
            'presentation', 'demo', 'quote', 'pricing', 'sales',
            'interested', 'information', 'details', 'arrange',
            'setup', 'schedule', 'meeting', 'call', 'email',
            'name', 'phone', 'company', 'organization',
            // French equivalents
            'démo', 'démonstration', 'présentation', 'représentant',
            'contact', 'formulaire', 'créer', 'intéressé',
            'information', 'informations', 'détails', 'organiser',
            'planifier', 'réunion', 'appel', 'courriel',
            'nom', 'téléphone', 'compagnie', 'entreprise',
            'voir', 'liste', 'montrer', 'disponible'
        ];

        $messageLower = strtolower($userMessage);
        
        // Check for trigger words
        foreach ($toolTriggers as $trigger) {
            if (str_contains($messageLower, $trigger)) {
                return true;
            }
        }

        // Check if message contains contact information (email pattern)
        if (preg_match('/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Z|a-z]{2,}\b/', $userMessage)) {
            return true;
        }

        // Check if message contains phone number patterns
        if (preg_match('/\b(\+?1[-.\s]?)?(\(?[0-9]{3}\)?[-.\s]?)?[0-9]{3}[-.\s]?[0-9]{4}\b/', $userMessage)) {
            return true;
        }

        return false;
    }

    /**
     * Get available tools for user
     */
    protected function getAvailableTools(User $user = null): array
    {
        return $this->toolRegistry->getAvailableTools($user);
    }

    /**
     * Build tool prompt for AI
     */
    protected function buildToolPrompt(array $availableTools): string
    {
        if (empty($availableTools)) {
            return '';
        }

        $prompt = "Available tools:\n";
        foreach ($availableTools as $toolName => $toolInfo) {
            $prompt .= "- {$toolName}: {$toolInfo['description']}\n";
            if (!empty($toolInfo['example']) && isset($toolInfo['example']['usage'])) {
                $prompt .= "  Example: {$toolInfo['example']['usage']}\n";
            }
        }
        
        $prompt .= "\nTo use a tool, respond with: TOOL_CALL:{tool_name}:{parameters}\n";
        $prompt .= "Parameters should be JSON formatted. Example: TOOL_CALL:document_search:{\"query\":\"financial reports\"}";

        return $prompt;
    }

    /**
     * Parse tool calls from AI response
     */
    protected function parseToolCalls(string $content): array
    {
        $toolCalls = [];
        
        if (preg_match('/TOOL_CALL:(\w+):({.*?})/', $content, $matches)) {
            $toolName = $matches[1];
            $parameters = json_decode($matches[2], true);
            
            if ($parameters !== null) {
                $toolCalls[] = [
                    'name' => $toolName,
                    'parameters' => $parameters
                ];
            }
        }

        return $toolCalls;
    }

    /**
     * Execute tool call
     */
    protected function executeTool(array $toolCall, User $user = null, string $sessionId = null, array $aiResponse = []): array
    {
        $toolName = $toolCall['name'];
        $parameters = $toolCall['parameters'];
        $startTime = microtime(true);

        $toolResult = $this->toolRegistry->executeTool($toolName, $parameters, $user);
        $executionTime = (microtime(true) - $startTime) * 1000;

        // Log tool usage to analytics
        if ($sessionId) {
            $this->analyticsService->logToolUsage(
                $sessionId,
                $toolName,
                $parameters,
                $toolResult,
                $user,
                (int) $executionTime
            );
        }

        if (!$toolResult['success']) {
            return $this->createErrorResponse($toolResult['message'], $sessionId);
        }

        return $this->createSuccessResponse(
            $toolResult['message'],
            $toolResult['options'] ?? [],
            $sessionId,
            $aiResponse,
            $toolResult
        );
    }

    /**
     * Fallback to rule-based system
     */
    protected function fallbackToRuleBasedSystem(string $userMessage, User $user = null, array $conversationHistory = []): array
    {
        Log::info('Falling back to rule-based system', [
            'user_id' => $user?->id,
            'message' => $userMessage
        ]);

        // For guests, provide conversational responses without options
        if (!$user) {
            return $this->createSuccessResponse(
                "I understand you're asking about: " . $userMessage . ". I'm a CondoEdge assistant here to help answer questions about our condominium management platform. What would you like to know more about?",
                [], // No options for conversational flow
                null
            );
        }

        // For authenticated users, provide structured options
        return $this->createSuccessResponse(
            "I understand you're asking about: " . $userMessage . ". How can I help you further?",
            ['Get Help', 'Search Documents', 'Contact Support'],
            null
        );
    }

    /**
     * Create success response
     */
    protected function createSuccessResponse(
        string $message, 
        array $options = [], 
        string $sessionId = null, 
        array $aiResponse = [],
        array $toolResult = []
    ): array {
        return [
            'messages' => [
                [
                    'author' => 'bot',
                    'text' => $message
                ]
            ],
            'options' => $options,
            'session_id' => $sessionId,
            'metadata' => [
                'ai_powered' => !empty($aiResponse),
                'tool_used' => !empty($toolResult),
                'response_time_ms' => $aiResponse['response_time_ms'] ?? null,
                'token_usage' => $aiResponse['usage'] ?? null,
            ]
        ];
    }

    /**
     * Create error response
     */
    protected function createErrorResponse(string $error, string $sessionId = null): array
    {
        return [
            'messages' => [
                [
                    'author' => 'bot',
                    'text' => 'I apologize, but I encountered an error. Please try again or contact support if the issue persists.'
                ]
            ],
            'options' => ['Try Again', 'Contact Support'],
            'session_id' => $sessionId,
            'error' => $error,
            'metadata' => [
                'ai_powered' => false,
                'error_occurred' => true,
            ]
        ];
    }

    /**
     * Log tool usage for analytics
     */
    protected function logToolUsage(string $toolName, array $parameters, User $user = null, float $executionTime = null): void
    {
        if (!($this->config['monitoring']['enabled'] ?? true)) {
            return;
        }

        Log::info('Tool usage', [
            'tool' => $toolName,
            'parameters' => $parameters,
            'user_id' => $user?->id,
            'execution_time_ms' => $executionTime,
            'timestamp' => now()->toISOString(),
        ]);
    }

    /**
     * Check if AI orchestrator is available
     */
    public function isAvailable(): bool
    {
        return ($this->config['ai_enabled'] ?? true) && $this->openAIService->isAvailable();
    }

    /**
     * Get orchestrator status
     */
    public function getStatus(): array
    {
        $availableTools = $this->toolRegistry->getAvailableTools();
        
        return [
            'ai_enabled' => $this->config['ai_enabled'] ?? true,
            'fallback_enabled' => $this->config['fallback_enabled'] ?? true,
            'openai_available' => $this->openAIService->isAvailable(),
            'tools_registered' => count($availableTools),
            'available_tools' => array_keys($availableTools),
        ];
    }
}
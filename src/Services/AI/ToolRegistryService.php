<?php

namespace Condoedge\Chatbot\Services\AI;

use Condoedge\Chatbot\Contracts\ChatbotTool;
use App\Models\User;
use Condoedge\Chatbot\Tools\OdooLeadTool;
use Condoedge\Chatbot\Tools\GeneralAnswerTool;
use Condoedge\Chatbot\Tools\SecureDocumentSearchTool;
use Condoedge\Chatbot\Tools\ListAccessibleDocumentsTool;
use Condoedge\Chatbot\Services\OdooApiService;
use Condoedge\Chatbot\Services\ChatbotPermissionService;
use Illuminate\Support\Facades\Log;

class ToolRegistryService
{
    protected array $tools = [];
    protected array $toolInstances = [];

    public function __construct(
        OdooApiService $odooService,
        OpenAIService $openAIService,
        QdrantService $qdrantService,
        Neo4jService $neo4jService,
        ChatbotPermissionService $permissionService
    ) {
        $this->registerDefaultTools($odooService, $openAIService, $qdrantService, $neo4jService, $permissionService);
    }

    /**
     * Register default tools
     */
    protected function registerDefaultTools(
        OdooApiService $odooService, 
        OpenAIService $openAIService,
        QdrantService $qdrantService,
        Neo4jService $neo4jService,
        ChatbotPermissionService $permissionService
    ): void {
        $this->registerTool('odoo_lead', new OdooLeadTool($odooService));
        $this->registerTool('general_answer', new GeneralAnswerTool($openAIService));
        $this->registerTool('document_search', new SecureDocumentSearchTool(
            $openAIService,
            $qdrantService,
            $neo4jService,
            $permissionService
        ));
        $this->registerTool('list_documents', new ListAccessibleDocumentsTool($permissionService));
    }

    /**
     * Register a tool
     */
    public function registerTool(string $name, ChatbotTool $tool): void
    {
        $this->tools[$name] = $tool;
        $this->toolInstances[$name] = $tool;
    }

    /**
     * Get tool by name
     */
    public function getTool(string $name): ?ChatbotTool
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * Get all available tools for a user
     */
    public function getAvailableTools(User $user = null): array
    {
        $availableTools = [];

        foreach ($this->tools as $name => $tool) {
            if ($tool->canUse($user)) {
                $availableTools[$name] = [
                    'name' => $tool->getName(),
                    'description' => $tool->getDescription(),
                    'parameters' => $tool->getParameters(),
                    'example' => $tool->getExampleUsage(),
                ];
            }
        }

        return $availableTools;
    }

    /**
     * Execute a tool
     */
    public function executeTool(string $toolName, array $parameters, User $user = null): array
    {
        $tool = $this->getTool($toolName);
        
        if (!$tool) {
            return [
                'success' => false,
                'message' => "Tool '{$toolName}' not found",
                'error' => 'TOOL_NOT_FOUND'
            ];
        }

        if (!$tool->canUse($user)) {
            return [
                'success' => false,
                'message' => "You don't have permission to use this tool",
                'error' => 'PERMISSION_DENIED'
            ];
        }

        if (!$tool->validateParameters($parameters)) {
            return [
                'success' => false,
                'message' => "Invalid parameters for tool '{$toolName}'",
                'error' => 'INVALID_PARAMETERS',
                'expected_parameters' => $tool->getParameters()
            ];
        }

        try {
            $startTime = microtime(true);
            $result = $tool->execute($parameters, $user);
            $executionTime = (microtime(true) - $startTime) * 1000;

            // Add metadata
            $result['execution_time_ms'] = $executionTime;
            $result['tool_name'] = $toolName;

            Log::info('Tool executed successfully', [
                'tool' => $toolName,
                'user_id' => $user?->id,
                'execution_time_ms' => $executionTime,
                'success' => $result['success'] ?? false
            ]);

            return $result;

        } catch (\Exception $e) {
            Log::error('Tool execution failed', [
                'tool' => $toolName,
                'error' => $e->getMessage(),
                'user_id' => $user?->id,
                'parameters' => $parameters
            ]);

            return [
                'success' => false,
                'message' => "Tool execution failed: {$e->getMessage()}",
                'error' => 'EXECUTION_ERROR'
            ];
        }
    }

    /**
     * Get tool suggestions based on user input
     */
    public function suggestTools(string $userInput, User $user = null): array
    {
        $inputLower = strtolower($userInput);
        $suggestions = [];

        foreach ($this->tools as $name => $tool) {
            if (!$tool->canUse($user)) {
                continue;
            }

            $score = $this->calculateToolRelevance($inputLower, $tool);
            if ($score > 0) {
                $suggestions[] = [
                    'tool_name' => $name,
                    'description' => $tool->getDescription(),
                    'relevance_score' => $score,
                    'example' => $tool->getExampleUsage(),
                ];
            }
        }

        // Sort by relevance score
        usort($suggestions, function ($a, $b) {
            return $b['relevance_score'] <=> $a['relevance_score'];
        });

        return array_slice($suggestions, 0, 3); // Return top 3 suggestions
    }

    /**
     * Calculate tool relevance score
     */
    protected function calculateToolRelevance(string $input, ChatbotTool $tool): int
    {
        $score = 0;
        $toolName = strtolower($tool->getName());
        $description = strtolower($tool->getDescription());

        // Keywords that indicate tool usage
        $keywords = [
            'odoo_lead' => ['contact', 'lead', 'inquiry', 'information', 'quote', 'service', 'help', 'demo'],
            'general_answer' => ['what', 'how', 'why', 'explain', 'tell', 'about', 'service', 'feature', 'condoedge'],
            'document_search' => ['search', 'find', 'document', 'file', 'report', 'policy', 'manual', 'guide', 'procedure', 'financial', 'team', 'union'],
            'list_documents' => ['list', 'show', 'browse', 'available', 'accessible', 'documents', 'files', 'what documents', 'what files', 'voir documents', 'liste documents'],
        ];

        if (isset($keywords[$toolName])) {
            foreach ($keywords[$toolName] as $keyword) {
                if (str_contains($input, $keyword)) {
                    $score += 10;
                }
            }
        }

        // Check if input contains tool description words
        $descriptionWords = explode(' ', $description);
        foreach ($descriptionWords as $word) {
            if (strlen($word) > 3 && str_contains($input, $word)) {
                $score += 5;
            }
        }

        return $score;
    }

    /**
     * Get tool statistics
     */
    public function getToolStatistics(): array
    {
        $stats = [
            'total_tools' => count($this->tools),
            'tools' => [],
        ];

        foreach ($this->tools as $name => $tool) {
            $stats['tools'][$name] = [
                'name' => $tool->getName(),
                'description' => $tool->getDescription(),
                'parameters_count' => count($tool->getParameters()),
            ];
        }

        return $stats;
    }

    /**
     * Validate tool configuration
     */
    public function validateToolConfiguration(): array
    {
        $validation = [
            'valid' => true,
            'errors' => [],
            'warnings' => [],
        ];

        foreach ($this->tools as $name => $tool) {
            try {
                // Check if tool implements required methods
                $tool->getName();
                $tool->getDescription();
                $tool->getParameters();
                $tool->getExampleUsage();

                // Check if tool can validate parameters
                $tool->validateParameters([]);

            } catch (\Exception $e) {
                $validation['valid'] = false;
                $validation['errors'][] = "Tool '{$name}' configuration error: {$e->getMessage()}";
            }
        }

        if (empty($this->tools)) {
            $validation['warnings'][] = 'No tools registered';
        }

        return $validation;
    }

    /**
     * Get all registered tool names
     */
    public function getToolNames(): array
    {
        return array_keys($this->tools);
    }

    /**
     * Check if a tool is registered
     */
    public function hasToolRegistered(string $toolName): bool
    {
        return isset($this->tools[$toolName]);
    }

    /**
     * Unregister a tool
     */
    public function unregisterTool(string $toolName): bool
    {
        if (isset($this->tools[$toolName])) {
            unset($this->tools[$toolName]);
            unset($this->toolInstances[$toolName]);
            return true;
        }
        return false;
    }
}
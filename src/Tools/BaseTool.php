<?php

namespace Condoedge\Chatbot\Tools;

use Condoedge\Chatbot\Contracts\ChatbotTool;
use App\Models\User;
use Illuminate\Support\Facades\Log;

abstract class BaseTool implements ChatbotTool
{
    /**
     * Validate the provided parameters
     */
    public function validateParameters(array $parameters): bool
    {
        $requiredParams = $this->getParameters();
        
        foreach ($requiredParams as $param) {
            if ($param['required'] && !isset($parameters[$param['name']])) {
                return false;
            }
            
            if (isset($parameters[$param['name']])) {
                $value = $parameters[$param['name']];
                
                // Type validation
                if (isset($param['type'])) {
                    if (!$this->validateType($value, $param['type'])) {
                        return false;
                    }
                }
                
                // Length validation
                if (isset($param['max_length']) && is_string($value) && strlen($value) > $param['max_length']) {
                    return false;
                }
                
                // Pattern validation
                if (isset($param['pattern']) && is_string($value) && !preg_match($param['pattern'], $value)) {
                    return false;
                }
            }
        }
        
        return true;
    }

    /**
     * Validate parameter type
     */
    protected function validateType($value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'float' => is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value),
            'email' => is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL),
            default => true
        };
    }

    /**
     * Log tool usage
     */
    protected function logUsage(User $user = null, array $parameters = [], string $result = 'success'): void
    {
        Log::info('Chatbot tool executed', [
            'tool' => $this->getName(),
            'user_id' => $user?->id,
            'parameters' => $this->sanitizeParameters($parameters),
            'result' => $result,
            'timestamp' => now()->toISOString(),
        ]);
    }

    /**
     * Sanitize parameters for logging (remove sensitive data)
     */
    protected function sanitizeParameters(array $parameters): array
    {
        $sanitized = $parameters;
        
        // Remove sensitive fields
        $sensitiveFields = ['password', 'token', 'api_key', 'secret'];
        foreach ($sensitiveFields as $field) {
            if (isset($sanitized[$field])) {
                $sanitized[$field] = '[REDACTED]';
            }
        }
        
        return $sanitized;
    }

    /**
     * Create success response
     */
    protected function createSuccessResponse(string $message, array $data = [], array $options = []): array
    {
        return [
            'success' => true,
            'message' => $message,
            'data' => $data,
            'options' => $options,
            'tool' => $this->getName(),
        ];
    }

    /**
     * Create error response
     */
    protected function createErrorResponse(string $message, array $data = []): array
    {
        return [
            'success' => false,
            'message' => $message,
            'data' => $data,
            'tool' => $this->getName(),
        ];
    }

    /**
     * Get default example usage
     */
    public function getExampleUsage(): array
    {
        return [
            'description' => 'Example usage for ' . $this->getName(),
            'parameters' => array_map(function ($param) {
                return [
                    'name' => $param['name'],
                    'example' => $param['example'] ?? 'example_value',
                ];
            }, $this->getParameters()),
        ];
    }
}
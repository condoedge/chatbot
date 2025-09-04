<?php

namespace Condoedge\Chatbot\Contracts;

use App\Models\User;

interface ChatbotTool
{
    /**
     * Get the name of the tool
     */
    public function getName(): string;

    /**
     * Get the description of what this tool does
     */
    public function getDescription(): string;

    /**
     * Get the required parameters for this tool
     */
    public function getParameters(): array;

    /**
     * Check if the user has permission to use this tool
     */
    public function canUse(User $user = null): bool;

    /**
     * Execute the tool with given parameters
     */
    public function execute(array $parameters, User $user = null): array;

    /**
     * Validate the provided parameters
     */
    public function validateParameters(array $parameters): bool;

    /**
     * Get example usage for this tool
     */
    public function getExampleUsage(): array;
}
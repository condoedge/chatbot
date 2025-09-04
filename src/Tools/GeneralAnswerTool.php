<?php

namespace Condoedge\Chatbot\Tools;

use App\Models\User;
use Condoedge\Chatbot\Services\AI\OpenAIService;
use Illuminate\Support\Facades\Log;

class GeneralAnswerTool extends BaseTool
{
    protected OpenAIService $openAIService;

    public function __construct(OpenAIService $openAIService)
    {
        $this->openAIService = $openAIService;
    }

    public function getName(): string
    {
        return 'general_answer';
    }

    public function getDescription(): string
    {
        return 'Provide general information and answers about CondoEdge services, features, and condominium management';
    }

    public function getParameters(): array
    {
        return [
            [
                'name' => 'question',
                'type' => 'string',
                'required' => true,
                'description' => 'The question or topic to provide information about',
                'max_length' => 500,
                'example' => 'What services does CondoEdge provide?',
            ],
            [
                'name' => 'context',
                'type' => 'string',
                'required' => false,
                'description' => 'Additional context or specific area of interest',
                'max_length' => 200,
                'example' => 'financial management',
            ],
        ];
    }

    public function canUse(User $user = null): bool
    {
        // Available to all users, including guests
        return true;
    }

    public function execute(array $parameters, User $user = null): array
    {
        try {
            // Validate parameters
            if (!$this->validateParameters($parameters)) {
                return $this->createErrorResponse('Invalid parameters provided');
            }

            $question = $parameters['question'];
            $context = $parameters['context'] ?? null;

            // Build knowledge base prompt
            $knowledgeBase = $this->getCondoEdgeKnowledgeBase();
            $prompt = $this->buildPrompt($question, $context, $knowledgeBase, $user);

            // Get AI response
            $response = $this->openAIService->createChatCompletion([
                [
                    'role' => 'system',
                    'content' => $prompt
                ],
                [
                    'role' => 'user',
                    'content' => $question
                ]
            ]);

            // Extract answer
            $answer = $response['content'];

            // Generate follow-up options
            $options = $this->generateFollowUpOptions($question, $user);

            $this->logUsage($user, $parameters, 'success');

            return $this->createSuccessResponse(
                $answer,
                [
                    'question' => $question,
                    'context' => $context,
                    'token_usage' => $response['usage'] ?? null,
                ],
                $options
            );

        } catch (\Exception $e) {
            Log::error('General Answer Tool execution failed', [
                'error' => $e->getMessage(),
                'parameters' => $this->sanitizeParameters($parameters),
                'user_id' => $user?->id
            ]);

            $this->logUsage($user, $parameters, 'error');

            // Fallback to static answer
            return $this->getFallbackAnswer($parameters['question'], $user);
        }
    }

    /**
     * Build AI prompt with knowledge base
     */
    protected function buildPrompt(string $question, ?string $context, array $knowledgeBase, User $user = null): string
    {
        $prompt = "You are a helpful assistant for CondoEdge, a comprehensive condominium management platform. ";
        $prompt .= "Provide accurate, helpful information about our services and condominium management in general.\n\n";
        
        $prompt .= "KNOWLEDGE BASE:\n";
        foreach ($knowledgeBase as $topic => $info) {
            $prompt .= "- {$topic}: {$info}\n";
        }
        
        $prompt .= "\nGUIDELINES:\n";
        $prompt .= "- Be concise but informative\n";
        $prompt .= "- Focus on CondoEdge services when relevant\n";
        $prompt .= "- Provide practical advice for condominium management\n";
        $prompt .= "- If you don't know something specific, acknowledge it\n";
        $prompt .= "- Keep responses under 200 words\n";
        
        if ($user) {
            $prompt .= "- This is an authenticated user, so you can mention specific features they have access to\n";
        } else {
            $prompt .= "- This is a guest user, so focus on general information and encourage them to sign up\n";
        }
        
        if ($context) {
            $prompt .= "\nSPECIFIC CONTEXT: {$context}\n";
        }
        
        return $prompt;
    }

    /**
     * Get CondoEdge knowledge base
     */
    protected function getCondoEdgeKnowledgeBase(): array
    {
        return [
            'Platform Overview' => 'CondoEdge is a comprehensive condominium management platform that helps property managers, board members, and residents manage their properties efficiently.',
            
            'Core Services' => 'Property management, financial management, maintenance tracking, document management, communication tools, and resident portal.',
            
            'Financial Management' => 'Budget tracking, expense management, accounts receivable, financial reporting, and integration with accounting systems.',
            
            'Maintenance Management' => 'Work order management, vendor coordination, preventive maintenance scheduling, and maintenance request tracking.',
            
            'Document Management' => 'Secure document storage, version control, access permissions, and easy document sharing among stakeholders.',
            
            'Communication Tools' => 'Announcements, messaging system, meeting management, and resident communication portal.',
            
            'Reporting & Analytics' => 'Financial reports, maintenance reports, occupancy tracking, and custom analytics dashboards.',
            
            'Integration Capabilities' => 'Integrates with popular accounting software, payment processors, and third-party services.',
            
            'User Roles' => 'Different access levels for super admins, property managers, board members, accountants, and residents.',
            
            'Security Features' => 'Role-based access control, data encryption, secure authentication, and compliance with privacy regulations.',
            
            'Mobile Access' => 'Mobile-responsive design and mobile app for on-the-go management.',
            
            'Support Services' => '24/7 customer support, training resources, implementation assistance, and ongoing technical support.',
        ];
    }

    /**
     * Generate follow-up options based on question
     */
    protected function generateFollowUpOptions(string $question, User $user = null): array
    {
        $questionLower = strtolower($question);
        
        $baseOptions = [
            'Learn More About Our Services',
            'Contact Our Team',
            'Request a Demo',
        ];
        
        if ($user) {
            $authenticatedOptions = [
                'Search Documents',
                'Get Help',
                'Contact Support',
            ];
            return $authenticatedOptions;
        }
        
        // Topic-specific options for guests
        if (str_contains($questionLower, 'financial') || str_contains($questionLower, 'money') || str_contains($questionLower, 'budget')) {
            return ['Learn About Financial Management', 'Contact Our Team', 'Request a Demo'];
        }
        
        if (str_contains($questionLower, 'maintenance') || str_contains($questionLower, 'repair')) {
            return ['Learn About Maintenance Management', 'Contact Our Team', 'Request a Demo'];
        }
        
        if (str_contains($questionLower, 'document') || str_contains($questionLower, 'file')) {
            return ['Learn About Document Management', 'Contact Our Team', 'Request a Demo'];
        }
        
        return $baseOptions;
    }

    /**
     * Get fallback answer when AI is unavailable
     */
    protected function getFallbackAnswer(string $question, User $user = null): array
    {
        $questionLower = strtolower($question);
        
        // Topic-based fallback responses
        if (str_contains($questionLower, 'service') || str_contains($questionLower, 'offer') || str_contains($questionLower, 'do')) {
            $message = "CondoEdge offers comprehensive condominium management services including property management, financial management, maintenance tracking, document management, and communication tools. Our platform helps streamline operations for property managers, board members, and residents.";
        } elseif (str_contains($questionLower, 'financial') || str_contains($questionLower, 'money') || str_contains($questionLower, 'budget')) {
            $message = "CondoEdge provides robust financial management tools including budget tracking, expense management, accounts receivable, financial reporting, and integration with accounting systems. These tools help maintain transparent and accurate financial records for your condominium.";
        } elseif (str_contains($questionLower, 'maintenance') || str_contains($questionLower, 'repair')) {
            $message = "Our maintenance management system includes work order management, vendor coordination, preventive maintenance scheduling, and maintenance request tracking. This ensures efficient handling of all property maintenance needs.";
        } elseif (str_contains($questionLower, 'document') || str_contains($questionLower, 'file')) {
            $message = "CondoEdge offers secure document management with version control, access permissions, and easy document sharing. All stakeholders can access the documents they need while maintaining security and compliance.";
        } else {
            $message = "CondoEdge is a comprehensive condominium management platform designed to simplify property management tasks. We offer solutions for financial management, maintenance tracking, document management, and communication. How can I help you learn more about our services?";
        }
        
        return $this->createSuccessResponse(
            $message,
            ['fallback_response' => true],
            $this->generateFollowUpOptions($question, $user)
        );
    }

    public function getExampleUsage(): array
    {
        return [
            'description' => 'Get general information about CondoEdge services',
            'parameters' => [
                'question' => 'What financial management features does CondoEdge offer?',
                'context' => 'budget planning'
            ],
            'usage' => 'TOOL_CALL:general_answer:{"question":"What financial management features does CondoEdge offer?","context":"budget planning"}'
        ];
    }
}
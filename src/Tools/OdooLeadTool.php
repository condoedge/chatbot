<?php

namespace Condoedge\Chatbot\Tools;

use App\Models\User;
use Condoedge\Chatbot\Services\OdooApiService;
use Illuminate\Support\Facades\Log;

class OdooLeadTool extends BaseTool
{
    protected OdooApiService $odooService;

    public function __construct(OdooApiService $odooService)
    {
        $this->odooService = $odooService;
    }

    public function getName(): string
    {
        return 'odoo_lead';
    }

    public function getDescription(): string
    {
        return 'Create leads and capture contact information in Odoo CRM system';
    }

    public function getParameters(): array
    {
        return [
            [
                'name' => 'name',
                'type' => 'string',
                'required' => true,
                'description' => 'Contact person name',
                'max_length' => 100,
                'example' => 'John Doe',
            ],
            [
                'name' => 'email',
                'type' => 'email',
                'required' => true,
                'description' => 'Contact email address',
                'max_length' => 255,
                'example' => 'john.doe@example.com',
            ],
            [
                'name' => 'inquiry_type',
                'type' => 'string',
                'required' => true,
                'description' => 'Type of inquiry or service needed',
                'max_length' => 255,
                'example' => 'Property Management Services',
            ],
            [
                'name' => 'phone',
                'type' => 'string',
                'required' => false,
                'description' => 'Contact phone number',
                'max_length' => 20,
                'example' => '+1-555-123-4567',
            ],
            [
                'name' => 'company',
                'type' => 'string',
                'required' => false,
                'description' => 'Company name',
                'max_length' => 255,
                'example' => 'ABC Property Management',
            ],
            [
                'name' => 'message',
                'type' => 'string',
                'required' => false,
                'description' => 'Additional message or details',
                'max_length' => 1000,
                'example' => 'Looking for comprehensive property management services',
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

            // Extract parameters
            $name = $parameters['name'];
            $email = $parameters['email'];
            $inquiryType = $parameters['inquiry_type'];
            $phone = $parameters['phone'] ?? null;
            $company = $parameters['company'] ?? null;
            $message = $parameters['message'] ?? null;

            // Create partner in Odoo
            $partnerData = [
                'name' => $name,
                'email' => $email,
                'phone' => $phone,
                'company_name' => $company,
            ];

            $partnerId = $this->odooService->createPartner($partnerData);

            if (!$partnerId) {
                $this->logUsage($user, $parameters, 'partner_creation_failed');
                return $this->createErrorResponse('Failed to create contact in system');
            }

            // Create lead in Odoo
            $leadData = [
                'name' => "New Lead from CondoEdge Chatbot: {$inquiryType}",
                'partner_id' => $partnerId,
                'type' => 'lead',
                'description' => $this->buildLeadDescription($inquiryType, $message),
                'source_id' => 1, // Assuming 1 is the ID for 'Website' source
                'stage_id' => 1,  // Assuming 1 is the ID for 'New' stage
            ];

            $leadId = $this->odooService->createLead($leadData);

            if (!$leadId) {
                Log::warning('Lead creation failed but partner created', [
                    'partner_id' => $partnerId,
                    'lead_data' => $leadData
                ]);

                $this->logUsage($user, $parameters, 'lead_creation_failed');

                return $this->createSuccessResponse(
                    'Your contact information has been saved successfully. Our team will reach out to you soon!',
                    [
                        'partner_id' => $partnerId,
                        'lead_id' => null,
                        'warning' => 'Lead creation failed but contact saved'
                    ]
                );
            }

            // Success
            $this->logUsage($user, $parameters, 'success');

            // Detect language from inquiry type or use locale-aware messages
            $isfrench = $this->isFrenchContent($inquiryType);

            $message = $isfrench
                ? 'Merci pour votre intérêt ! Vos informations ont été transmises avec succès et notre équipe vous contactera dans les 24 heures.'
                : 'Thank you for your interest! Your information has been submitted successfully and our team will contact you within 24 hours.';

            return $this->createSuccessResponse(
                $message,
                [
                    'partner_id' => $partnerId,
                    'lead_id' => $leadId,
                    'inquiry_type' => $inquiryType,
                    'next_steps' => $isfrench
                        ? 'Notre équipe examinera votre demande et vous contactera bientôt.'
                        : 'Our team will review your inquiry and contact you soon.'
                ],
            );

        } catch (\Exception $e) {
            Log::error('Odoo Lead Tool execution failed', [
                'error' => $e->getMessage(),
                'parameters' => $this->sanitizeParameters($parameters),
                'user_id' => $user?->id
            ]);

            $this->logUsage($user, $parameters, 'error');

            return $this->createErrorResponse(
                'We apologize, but there was an issue submitting your information. Please try again or contact us directly.',
                ['error' => 'System temporarily unavailable']
            );
        }
    }

    /**
     * Build lead description from inquiry type and message
     */
    protected function buildLeadDescription(string $inquiryType, string $message = null): string
    {
        $description = "Lead generated from CondoEdge chatbot.\n\n";
        $description .= "Inquiry Type: {$inquiryType}\n";
        $description .= "Source: CondoEdge Chatbot\n";
        $description .= "Generated: " . now()->format('Y-m-d H:i:s') . "\n\n";

        if ($message) {
            $description .= "Additional Details:\n{$message}\n\n";
        }

        $description .= "Follow-up Required: Yes\n";
        $description .= "Priority: Normal";

        return $description;
    }

    /**
     * Detect if content is in French based on common French words/patterns
     */
    protected function isFrenchContent(string $content): bool
    {
        $frenchKeywords = [
            'démo', 'démonstration', 'présentation', 'demande', 'plateforme',
            'gestion', 'services', 'information', 'consultation', 'réunion',
            'équipe', 'contactez', 'appelez'
        ];

        $contentLower = strtolower($content);

        foreach ($frenchKeywords as $keyword) {
            if (str_contains($contentLower, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get common inquiry types for suggestions
     */
    public function getInquiryTypes(): array
    {
        return [
            'Property Management Services',
            'Maintenance Request',
            'Financial Services',
            'Legal Consultation',
            'Board Meeting Support',
            'Insurance Claims',
            'Vendor Services',
            'General Information',
            'Partnership Inquiry',
            'Software Demo'
        ];
    }

    public function getExampleUsage(): array
    {
        return [
            'description' => 'Create a new lead for a potential client',
            'parameters' => [
                'name' => 'John Doe',
                'email' => 'john.doe@example.com',
                'inquiry_type' => 'Property Management Services',
                'phone' => '+1-555-123-4567',
                'company' => 'ABC Properties',
                'message' => 'Looking for comprehensive property management services for our condo complex'
            ],
            'usage' => 'TOOL_CALL:odoo_lead:{"name":"John Doe","email":"john.doe@example.com","inquiry_type":"Property Management Services"}'
        ];
    }
}

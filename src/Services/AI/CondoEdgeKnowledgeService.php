<?php

namespace Condoedge\Chatbot\Services\AI;

use Illuminate\Support\Facades\Cache;

class CondoEdgeKnowledgeService
{
    protected array $knowledgeBase;

    public function __construct()
    {
        $this->knowledgeBase = $this->buildKnowledgeBase();
    }

    /**
     * Get CondoEdge-specific context for AI responses
     */
    public function getContextForUserType(string $userType, array $additionalContext = []): string
    {
        $baseKnowledge = $this->knowledgeBase['core'];
        $userSpecificKnowledge = $this->knowledgeBase[$userType] ?? '';
        
        $locale = $additionalContext['locale'] ?? 'en';
        
        $context = $baseKnowledge . "\n\n" . $userSpecificKnowledge;
        
        // Add locale-specific instructions
        if ($locale === 'fr') {
            $context .= "\n\nIMPORTANT: You MUST respond ONLY in French. Do not mix any English words or phrases. Use proper French terminology for condominium management.";
        } else {
            $context .= "\n\nIMPORTANT: You MUST respond ONLY in English. Use clear, professional English terminology.";
        }
        
        return $context;
    }

    /**
     * Get suggested responses based on common questions
     */
    public function getSuggestedResponses(string $query, string $locale = 'en'): array
    {
        $suggestions = $this->knowledgeBase['suggestions'][$locale] ?? $this->knowledgeBase['suggestions']['en'];
        
        $queryLower = strtolower($query);
        $relevantSuggestions = [];
        
        foreach ($suggestions as $category => $items) {
            foreach ($items as $keyword => $response) {
                if (str_contains($queryLower, $keyword)) {
                    $relevantSuggestions[] = $response;
                }
            }
        }
        
        return array_slice($relevantSuggestions, 0, 3); // Limit to 3 suggestions
    }

    /**
     * Build the comprehensive CondoEdge knowledge base
     */
    protected function buildKnowledgeBase(): array
    {
        return [
            'core' => "
CondoEdge is a comprehensive condominium management platform that helps property managers, condo boards, and residents manage their properties efficiently.

CORE FEATURES:
- Union Management: Manage multiple condominium unions (buildings/complexes)
- Financial Management: Budgets, accounts, transactions, bills, invoices, EFT payments
- Unit Management: Track individual condo units, owners, and tenants
- Board Management: Board member tracking, meetings, approvals
- Maintenance: Work orders, projects, supplier management, components
- Communication: Announcements, discussions, notifications, email accounts
- Document Management: File storage, document sharing, meeting minutes
- Reporting: Financial reports, building reports, compliance documents

TERMINOLOGY:
- Union: A condominium building or complex (similar to 'condo corporation')
- Team: The management company or organization managing unions
- Unit: Individual condominium apartments/units
- Board Members: Elected condo owners who make decisions
- Managers: Professional property managers hired by the board
- Suppliers: Contractors, service providers, vendors

FINANCIAL FEATURES:
- Account management with different levels (union-specific, consolidated)
- Budget creation and tracking
- Invoice and bill processing
- Electronic fund transfers (EFT) with multiple bank integrations
- Late payment interest calculations
- Financial approvals workflow
- Tax account management
- Mortgage tracking
",

            'guest' => "
As a guest, you can learn about CondoEdge's services:
- Property management services for condominiums
- Board of directors support and training
- Financial management and accounting services
- Maintenance coordination and project management
- Communication tools for residents and boards
- Compliance and regulatory support
- Technology solutions for modern condo management

If you're interested in our services, I can help connect you with our sales team for a consultation or demo.
",

            'authenticated' => "
As an authenticated user, you have access to various CondoEdge features based on your role:
- Document search and management
- Financial reports and budgets
- Union and unit information
- Board meeting materials
- Maintenance requests and project tracking
- Communication tools and announcements
- User and team management (if authorized)

Your access level depends on your role (manager, board member, resident) and the permissions set by your team administrator.
",

            'suggestions' => [
                'en' => [
                    'features' => [
                        'feature' => 'CondoEdge offers comprehensive condo management including financial tracking, maintenance coordination, board management, and communication tools.',
                        'service' => 'Our services include property management, financial management, board support, maintenance coordination, and compliance assistance.',
                        'benefit' => 'CondoEdge streamlines condo management, reduces administrative burden, improves financial transparency, and enhances communication.'
                    ],
                    'pricing' => [
                        'cost' => 'For pricing information, I can connect you with our sales team who can provide a customized quote based on your needs.',
                        'price' => 'Pricing varies based on the number of units and features needed. Let me help you get in touch with our sales team.',
                        'quote' => 'I can arrange for you to speak with our sales team who will provide a detailed quote based on your specific requirements.'
                    ],
                    'support' => [
                        'help' => 'I can help you with questions about CondoEdge features, or connect you with our support team for technical assistance.',
                        'support' => 'Our support team is available to help with technical questions, training, and troubleshooting.',
                        'training' => 'We provide comprehensive training and onboarding support for new users and teams.'
                    ]
                ],
                'fr' => [
                    'features' => [
                        'fonctionnalité' => 'CondoEdge offre une gestion complète de copropriété incluant le suivi financier, la coordination de maintenance, la gestion du conseil et les outils de communication.',
                        'service' => 'Nos services incluent la gestion immobilière, la gestion financière, le support au conseil, la coordination de maintenance et l\'assistance à la conformité.',
                        'avantage' => 'CondoEdge simplifie la gestion de copropriété, réduit le fardeau administratif, améliore la transparence financière et renforce la communication.'
                    ],
                    'prix' => [
                        'coût' => 'Pour les informations de tarification, je peux vous mettre en contact avec notre équipe de vente qui peut fournir un devis personnalisé selon vos besoins.',
                        'prix' => 'Les prix varient selon le nombre d\'unités et les fonctionnalités nécessaires. Permettez-moi de vous aider à contacter notre équipe de vente.',
                        'devis' => 'Je peux organiser pour que vous parliez avec notre équipe de vente qui fournira un devis détaillé basé sur vos exigences spécifiques.'
                    ],
                    'support' => [
                        'aide' => 'Je peux vous aider avec des questions sur les fonctionnalités CondoEdge, ou vous connecter avec notre équipe de support pour assistance technique.',
                        'support' => 'Notre équipe de support est disponible pour aider avec les questions techniques, la formation et le dépannage.',
                        'formation' => 'Nous fournissons une formation complète et un support d\'intégration pour les nouveaux utilisateurs et équipes.'
                    ]
                ]
            ]
        ];
    }

    /**
     * Check if a query is related to CondoEdge topics
     */
    public function isCondoEdgeRelated(string $query): bool
    {
        $condoKeywords = [
            'condo', 'condominium', 'property management', 'board', 'union', 'unit',
            'maintenance', 'financial', 'budget', 'invoice', 'building', 'manager',
            'resident', 'tenant', 'copropriété', 'syndicat', 'conseil', 'gestion',
            'immeuble', 'appartement', 'maintenance', 'financier', 'budget'
        ];

        $queryLower = strtolower($query);
        
        foreach ($condoKeywords as $keyword) {
            if (str_contains($queryLower, $keyword)) {
                return true;
            }
        }
        
        return false;
    }

    /**
     * Get locale-specific terminology translations
     */
    public function getTerminologyTranslations(string $locale): array
    {
        $translations = [
            'fr' => [
                'union' => 'syndicat de copropriété',
                'unit' => 'unité/appartement',
                'board' => 'conseil d\'administration',
                'manager' => 'gestionnaire',
                'maintenance' => 'entretien',
                'budget' => 'budget',
                'invoice' => 'facture',
                'bill' => 'compte',
                'resident' => 'résident',
                'tenant' => 'locataire',
                'owner' => 'propriétaire',
                'building' => 'immeuble',
                'property' => 'propriété',
                'management' => 'gestion'
            ],
            'en' => [
                'union' => 'condominium union',
                'unit' => 'condo unit',
                'board' => 'board of directors',
                'manager' => 'property manager',
                'maintenance' => 'maintenance',
                'budget' => 'budget',
                'invoice' => 'invoice',
                'bill' => 'bill',
                'resident' => 'resident',
                'tenant' => 'tenant',
                'owner' => 'owner',
                'building' => 'building',
                'property' => 'property',
                'management' => 'management'
            ]
        ];

        return $translations[$locale] ?? $translations['en'];
    }
}
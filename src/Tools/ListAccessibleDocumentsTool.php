<?php

namespace Condoedge\Chatbot\Tools;

use App\Models\User;
use Condoedge\Chatbot\Models\ChatbotDocumentEmbedding;
use Condoedge\Chatbot\Services\ChatbotPermissionService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Collection;

class ListAccessibleDocumentsTool extends BaseTool
{
    protected ChatbotPermissionService $permissionService;

    public function __construct(ChatbotPermissionService $permissionService)
    {
        $this->permissionService = $permissionService;
    }

    public function getName(): string
    {
        return 'list_documents';
    }

    public function getDescription(): string
    {
        return 'List documents and files that the user has access to for searching, organized by type and team/union';
    }

    public function getParameters(): array
    {
        return [
            [
                'name' => 'document_type',
                'type' => 'string',
                'required' => false,
                'description' => 'Filter by specific document type (financial_document, team_document, etc.)',
                'enum' => ['financial_document', 'team_document', 'union_document', 'administrative_document', 'management_document', 'supplier_document', 'general_document'],
                'example' => 'financial_document',
            ],
            [
                'name' => 'limit',
                'type' => 'integer',
                'required' => false,
                'description' => 'Maximum number of documents to return',
                'default' => 20,
                'min' => 1,
                'max' => 50,
                'example' => 20,
            ],
            [
                'name' => 'show_preview',
                'type' => 'boolean',
                'required' => false,
                'description' => 'Whether to include content preview for each document',
                'default' => false,
                'example' => false,
            ],
        ];
    }

    public function canUse(User $user = null): bool
    {
        return $user !== null;
    }

    public function execute(array $parameters, User $user = null): array
    {
        try {
            if (!$user) {
                return $this->createErrorResponse('Authentication required to list documents');
            }

            $documentType = $parameters['document_type'] ?? null;
            $limit = $parameters['limit'] ?? 20;
            $showPreview = $parameters['show_preview'] ?? false;

            $userContext = $this->permissionService->getUserContext($user);

            $permissionFilters = $this->buildPermissionFilters($userContext, $documentType);
            
            $documentsQuery = ChatbotDocumentEmbedding::query()
                ->select(['document_path', 'document_type', 'metadata', 'created_at']);
            
            $this->applyPermissionFiltering($documentsQuery, $userContext, $documentType);

            $allDocuments = $documentsQuery->orderBy('created_at', 'desc')->get();
            
            $uniqueDocuments = $allDocuments->groupBy('document_path')
                ->map(function ($group) {
                    return $group->sortByDesc('created_at')->first();
                })
                ->values();
            
            $documents = $uniqueDocuments->take($limit);

            if ($documents->isEmpty()) {
                $locale = $userContext['locale'] ?? 'en';
                $message = $locale === 'fr' 
                    ? "Vous n'avez accès à aucun document pour la recherche. Cela pourrait être dû au fait que :\n• Aucun document n'a été indexé pour le chatbot\n• Vos permissions d'accès sont limitées\n• Les documents n'ont pas encore été traités\n\nContactez votre administrateur si vous pensez que vous devriez avoir accès à plus de documents."
                    : "You don't have access to any documents for searching. This might be because:\n• No documents have been indexed for the chatbot\n• Your access permissions are limited\n• Documents haven't been processed yet\n\nContact your administrator if you believe you should have access to more documents.";

                return $this->createSuccessResponse($message, [], []);
            }
            
            $organizedDocs = $this->organizeDocuments($documents, $userContext);
            
            $message = $this->buildDocumentListMessage($organizedDocs, $userContext, $showPreview, count($documents), $limit);

            return $this->createSuccessResponse(
                $message,
                [
                    'total_documents' => count($documents),
                    'documents_by_type' => $organizedDocs,
                    'user_permissions' => [
                        'can_access_financial' => $userContext['can_access_financial'],
                        'can_access_administrative' => $userContext['can_access_administrative'],
                        'can_access_management' => $userContext['can_access_management'],
                        'has_team_access' => $userContext['has_team_access'],
                        'has_union_access' => $userContext['has_union_access'],
                    ],
                ],
                []
            );

        } catch (\Exception $e) {
            Log::error('List documents failed', [
                'error' => $e->getMessage(),
                'parameters' => $parameters,
                'user_id' => $user?->id
            ]);

            return $this->createErrorResponse(
                'Unable to retrieve document list at the moment. Please try again or contact support.'
            );
        }
    }

    /**
     * Apply permission filtering to the query
     */
    protected function applyPermissionFiltering($query, array $userContext, ?string $documentType): void
    {
        if ($documentType) {
            $query->where('document_type', $documentType);
        }
        
        if (!$userContext['is_super_admin']) {
            $query->where(function ($q) use ($userContext) {
                // Always allow general documents
                $q->where('metadata->access_level', 'general');

                // Add specific access levels based on permissions
                if ($userContext['can_access_financial']) {
                    $q->orWhere('metadata->access_level', 'financial');
                }
                if ($userContext['can_access_administrative']) {
                    $q->orWhere('metadata->access_level', 'administrative');
                }
                if ($userContext['can_access_management']) {
                    $q->orWhere('metadata->access_level', 'management');
                }
                if ($userContext['has_team_access']) {
                    $q->orWhere('metadata->access_level', 'team');
                }
                if ($userContext['has_union_access']) {
                    $q->orWhere('metadata->access_level', 'union');
                }
            });
        }
        
        if ($userContext['current_team_id'] && $userContext['has_team_access']) {
            $query->where(function ($q) use ($userContext) {
                $q->whereNull('metadata->team_id')
                  ->orWhere('metadata->team_id', $userContext['current_team_id']);
            });
        }
        
        if ($userContext['current_union_id'] && $userContext['has_union_access']) {
            $query->where(function ($q) use ($userContext) {
                $q->whereNull('metadata->union_id')
                  ->orWhere('metadata->union_id', $userContext['current_union_id']);
            });
        }
    }

    /**
     * Build permission filters (reuse from SecureDocumentSearchTool)
     */
    protected function buildPermissionFilters(array $userContext, ?string $documentType): array
    {
        $filters = [];

        if ($documentType) {
            $filters['document_type'] = $documentType;
        }

        $allowedAccessLevels = ['general'];

        if ($userContext['is_super_admin']) {
            $allowedAccessLevels = ['general', 'team', 'union', 'financial', 'administrative', 'management', 'supplier'];
        } else {
            if ($userContext['can_access_financial']) {
                $allowedAccessLevels[] = 'financial';
            }
            if ($userContext['can_access_administrative']) {
                $allowedAccessLevels[] = 'administrative';
            }
            if ($userContext['can_access_management']) {
                $allowedAccessLevels[] = 'management';
            }
            if ($userContext['has_team_access']) {
                $allowedAccessLevels[] = 'team';
            }
            if ($userContext['has_union_access']) {
                $allowedAccessLevels[] = 'union';
            }
        }

        $filters['access_level'] = $allowedAccessLevels;

        return $filters;
    }

    /**
     * Organize documents by type and context
     */
    protected function organizeDocuments(Collection $documents, array $userContext): array
    {
        $organized = [];

        foreach ($documents as $document) {
            $type = $document->document_type ?: 'general_document';
            $metadata = is_array($document->metadata) ? $document->metadata : json_decode($document->metadata, true) ?? [];
            
            if (!isset($organized[$type])) {
                $organized[$type] = [];
            }

            $docInfo = [
                'path' => $document->document_path,
                'name' => basename($document->document_path),
                'access_level' => $metadata['access_level'] ?? 'general',
                'team_id' => $metadata['team_id'] ?? null,
                'union_id' => $metadata['union_id'] ?? null,
                'created_at' => $document->created_at,
            ];

            $organized[$type][] = $docInfo;
        }

        // Sort each type by creation date (newest first)
        foreach ($organized as $type => &$docs) {
            usort($docs, function ($a, $b) {
                return strtotime($b['created_at']) - strtotime($a['created_at']);
            });
        }

        return $organized;
    }

    /**
     * Build the response message
     */
    protected function buildDocumentListMessage(array $organizedDocs, array $userContext, bool $showPreview, int $totalCount, int $limit): string
    {
        $locale = $userContext['locale'] ?? 'en';
        
        if ($locale === 'fr') {
            $message = "📚 **Documents accessibles pour la recherche**\n\n";
            $message .= "Vous avez accès à **{$totalCount}** document(s) indexé(s) dans le chatbot";
            if ($totalCount >= $limit) {
                $message .= " (limité à {$limit} résultats)";
            }
            $message .= ".\n\n";

            $typeLabels = [
                'financial_document' => '💰 Documents financiers',
                'team_document' => '👥 Documents d\'équipe',
                'union_document' => '🏢 Documents de syndicat',
                'administrative_document' => '📋 Documents administratifs',
                'management_document' => '👔 Documents de gestion',
                'supplier_document' => '🔧 Documents de fournisseur',
                'general_document' => '📄 Documents généraux',
            ];
        } else {
            $message = "📚 **Accessible Documents for Search**\n\n";
            $message .= "You have access to **{$totalCount}** document(s) indexed in the chatbot";
            if ($totalCount >= $limit) {
                $message .= " (limited to {$limit} results)";
            }
            $message .= ".\n\n";

            $typeLabels = [
                'financial_document' => '💰 Financial Documents',
                'team_document' => '👥 Team Documents',
                'union_document' => '🏢 Union Documents',
                'administrative_document' => '📋 Administrative Documents',
                'management_document' => '👔 Management Documents',
                'supplier_document' => '🔧 Supplier Documents',
                'general_document' => '📄 General Documents',
            ];
        }

        foreach ($organizedDocs as $type => $documents) {
            $label = $typeLabels[$type] ?? ucfirst(str_replace('_', ' ', $type));
            $message .= "**{$label}** (" . count($documents) . ")\n";
            
            foreach (array_slice($documents, 0, 5) as $doc) { // Show max 5 per type
                $message .= "• " . $doc['name'];
                if ($doc['access_level'] !== 'general') {
                    $accessLabel = $locale === 'fr' ? 
                        ['team' => 'équipe', 'union' => 'syndicat', 'financial' => 'financier', 'administrative' => 'admin', 'management' => 'gestion'][$doc['access_level']] ?? $doc['access_level']
                        : $doc['access_level'];
                    $message .= " *({$accessLabel})*";
                }
                $message .= "\n";
            }
            
            if (count($documents) > 5) {
                $remaining = count($documents) - 5;
                $message .= $locale === 'fr' ? "  ... et {$remaining} autre(s)\n" : "  ... and {$remaining} more\n";
            }
            $message .= "\n";
        }

        $message .= $locale === 'fr' 
            ? "💡 **Conseil:** Utilisez des mots-clés spécifiques pour rechercher dans ces documents. Par exemple: \"rapport financier Q3\", \"contrat maintenance\", ou \"procès-verbal réunion\"."
            : "💡 **Tip:** Use specific keywords to search through these documents. For example: \"financial report Q3\", \"maintenance contract\", or \"meeting minutes\".";

        return $message;
    }

    public function getExampleUsage(): array
    {
        return [
            'description' => 'List documents accessible to the user for searching',
            'parameters' => [
                'document_type' => 'financial_document',
                'limit' => 20,
                'show_preview' => false
            ],
            'usage' => 'TOOL_CALL:list_documents:{"document_type":"financial_document","limit":20}'
        ];
    }
}
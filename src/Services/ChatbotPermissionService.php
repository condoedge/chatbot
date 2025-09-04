<?php

namespace Condoedge\Chatbot\Services;

use App\Models\User;
use Illuminate\Support\Facades\Log;

class ChatbotPermissionService
{
    /**
     * Core permission check for chatbot access
     * 
     * @param User $user
     * @param string $resource - The resource type (e.g., 'document', 'team_data', 'union_data')
     * @param string $action - The action (e.g., 'read', 'search', 'access')
     * @param array $context - Additional context like team_id, union_id, document_path
     * @return bool
     */
    public function canAccess(User $user, string $resource, string $action = 'read', array $context = []): bool
    {
        try {
            // Log the permission check for debugging
            Log::info('Chatbot permission check', [
                'user_id' => $user->id,
                'user_email' => $user->email,
                'resource' => $resource,
                'action' => $action,
                'context' => $context,
                'current_team_id' => $user->current_team_id,
                'current_union_id' => $user->current_union_id,
            ]);

            // Super admins have access to everything
            if ($user->isSuperAdmin()) {
                return true;
            }

            // Check resource-specific permissions
            return match ($resource) {
                'general_help' => $this->canAccessGeneralHelp($user),
                'team_documents' => $this->canAccessTeamDocuments($user, $context),
                'union_documents' => $this->canAccessUnionDocuments($user, $context),
                'management_tools' => $this->canAccessManagementTools($user),
                'financial_data' => $this->canAccessFinancialData($user),
                'administrative_docs' => $this->canAccessAdministrativeDocs($user),
                'supplier_portal' => $this->canAccessSupplierPortal($user),
                default => false
            };

        } catch (\Exception $e) {
            Log::error('Chatbot permission check failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
                'resource' => $resource,
                'action' => $action
            ]);
            return false;
        }
    }

    /**
     * Check if user can access general help content
     */
    protected function canAccessGeneralHelp(User $user): bool
    {
        // All authenticated users can access general help
        return true;
    }

    /**
     * Check if user can access team-specific documents
     */
    protected function canAccessTeamDocuments(User $user, array $context): bool
    {
        $teamId = $context['team_id'] ?? $user->current_team_id;
        
        if (!$teamId) {
            return false;
        }

        // Check if user belongs to the team
        if (!$user->belongsToTeam($user->teams()->find($teamId))) {
            return false;
        }

        // Team owners and managers have full access
        $team = $user->teams()->find($teamId);
        if ($user->hasTeamRole($team, 'owner') || 
            $user->hasTeamRole($team, 'manager') ||
            $user->hasTeamRole($team, 'super-admin')) {
            return true;
        }

        // Regular team members have read access including accountants
        return $user->hasTeamRole($team, 'editor') || 
               $user->hasTeamRole($team, 'basic') ||
               $user->hasTeamRole($team, 'contact') ||
               $user->hasTeamRole($team, 'accountant');
    }

    /**
     * Check if user can access union-specific documents
     */
    protected function canAccessUnionDocuments(User $user, array $context): bool
    {
        $userRole = $user->getRole();
        
        // Super admins, leads, and managers have access to all union documents
        if (in_array($userRole, ['lead', 'manager', 'super-admin'])) {
            return true;
        }
        
        $unionId = $context['union_id'] ?? $user->current_union_id;
        
        if (!$unionId) {
            // For basic users, require a specific union context
            return false;
        }

        // Check if user has access to this union through their team
        $currentTeam = $user->getCurrentTeam();
        if (!$currentTeam || !$currentTeam->unions()->where('id', $unionId)->exists()) {
            return false;
        }

        // Accountants can access financial union documents
        if ($userRole === 'accountant' && 
            isset($context['document_type']) && 
            in_array($context['document_type'], ['financial', 'budget', 'reports'])) {
            return true;
        }

        // Basic team members can access general union info if they belong to team
        return $user->belongsToTeam($currentTeam);
    }

    /**
     * Check if user can access management tools
     */
    protected function canAccessManagementTools(User $user): bool
    {
        $userRole = $user->getRole();
        return in_array($userRole, ['lead', 'manager', 'super-admin']);
    }

    /**
     * Check if user can access financial data
     */
    protected function canAccessFinancialData(User $user): bool
    {
        $userRole = $user->getRole();
        return in_array($userRole, ['lead', 'manager', 'accountant', 'super-admin']);
    }

    /**
     * Check if user can access administrative documents
     */
    protected function canAccessAdministrativeDocs(User $user): bool
    {
        $userRole = $user->getRole();
        return in_array($userRole, ['lead', 'manager', 'assistant', 'super-admin']);
    }

    /**
     * Check if user can access supplier portal features
     */
    protected function canAccessSupplierPortal(User $user): bool
    {
        $userRole = $user->getRole();
        return in_array($userRole, ['supplier', 'lead', 'manager', 'super-admin']);
    }

    /**
     * Get user's accessible resource types for chatbot suggestions
     */
    public function getAccessibleResources(User $user): array
    {
        $resources = [];

        if ($this->canAccess($user, 'general_help')) {
            $resources[] = 'general_help';
        }

        if ($this->canAccess($user, 'team_documents')) {
            $resources[] = 'team_documents';
        }

        if ($this->canAccess($user, 'union_documents')) {
            $resources[] = 'union_documents';
        }

        if ($this->canAccess($user, 'management_tools')) {
            $resources[] = 'management_tools';
        }

        if ($this->canAccess($user, 'financial_data')) {
            $resources[] = 'financial_data';
        }

        if ($this->canAccess($user, 'administrative_docs')) {
            $resources[] = 'administrative_docs';
        }

        if ($this->canAccess($user, 'supplier_portal')) {
            $resources[] = 'supplier_portal';
        }

        return $resources;
    }

    /**
     * Get user context summary for chatbot personalization
     */
    public function getUserContext(User $user): array
    {
        return [
            'user_id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'roles' => [$user->getRole()],
            'current_team' => $user->getCurrentTeam()?->name,
            'current_team_id' => $user->current_team_id,
            'current_union_id' => $user->current_union_id,
            'locale' => $user->preferredLocale(),
            'accessible_resources' => $this->getAccessibleResources($user),
            'is_super_admin' => $user->isSuperAdmin(),
            'is_team_owner' => $user->getCurrentTeam() ? $user->hasTeamRole($user->getCurrentTeam(), 'owner') : false,
            // Permission flags expected by SecureDocumentSearchTool
            'can_access_financial' => $this->canAccess($user, 'financial_data'),
            'can_access_administrative' => $this->canAccess($user, 'administrative_docs'),
            'can_access_management' => $this->canAccess($user, 'management_tools'),
            'has_team_access' => $this->canAccess($user, 'team_documents'),
            'has_union_access' => $this->canAccess($user, 'union_documents'),
        ];
    }

    /**
     * Check if a specific document path is accessible to the user
     */
    public function canAccessDocument(User $user, string $documentPath): bool
    {
        // Security check: prevent path traversal attacks
        if (str_contains($documentPath, '..') || 
            str_contains($documentPath, '~') || 
            str_starts_with($documentPath, '/') ||
            (!str_starts_with($documentPath, 'documents/') && !str_starts_with($documentPath, 'test-documents/') && !str_starts_with($documentPath, 'resources/'))) {
            return false;
        }
        
        // Extract context from document path
        $context = $this->extractDocumentContext($documentPath);
        
        // Determine resource type based on document path
        $resourceType = $this->determineResourceType($documentPath);
        
        return $this->canAccess($user, $resourceType, 'read', $context);
    }

    /**
     * Extract context information from document path
     */
    protected function extractDocumentContext(string $documentPath): array
    {
        $context = [];
        
        // Extract team ID from path if present
        if (preg_match('/\/teams\/(\d+)\//', $documentPath, $matches)) {
            $context['team_id'] = (int) $matches[1];
        }
        
        // Extract union ID from path if present
        if (preg_match('/\/unions\/(\d+)\//', $documentPath, $matches)) {
            $context['union_id'] = (int) $matches[1];
        }
        
        // Determine document type from path
        if (str_contains($documentPath, '/financial/')) {
            $context['document_type'] = 'financial';
        } elseif (str_contains($documentPath, '/admin/')) {
            $context['document_type'] = 'administrative';
        } elseif (str_contains($documentPath, '/management/')) {
            $context['document_type'] = 'management';
        }
        
        return $context;
    }

    /**
     * Determine resource type from document path
     */
    protected function determineResourceType(string $documentPath): string
    {
        if (str_contains($documentPath, '/teams/')) {
            return 'team_documents';
        }
        
        if (str_contains($documentPath, '/unions/')) {
            return 'union_documents';
        }
        
        if (str_contains($documentPath, '/financial/') || str_contains($documentPath, '/budget/')) {
            return 'financial_data';
        }
        
        if (str_contains($documentPath, '/admin/') || str_contains($documentPath, '/management/')) {
            return 'administrative_docs';
        }
        
        if (str_contains($documentPath, '/supplier/')) {
            return 'supplier_portal';
        }
        
        return 'general_help';
    }
}
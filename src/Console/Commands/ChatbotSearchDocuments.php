<?php

namespace Condoedge\Chatbot\Console\Commands;

use App\Models\User;
use Condoedge\Chatbot\Services\DocumentSearchService;
use Condoedge\Chatbot\Services\ChatbotPermissionService;
use Condoedge\Chatbot\Tools\SecureDocumentSearchTool;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ChatbotSearchDocuments extends Command
{
    protected $signature = 'chatbot:search-documents
                            {query : The search query to test}
                            {--user= : User ID to test permissions (required)}
                            {--basic : Use basic DocumentSearchService instead of AI-powered search}
                            {--limit=5 : Maximum number of results to return}
                            {--show-content : Show document content in results}
                            {--show-permissions : Show user permissions and accessible resources}';

    protected $description = 'Manually test the document search functionality with different users and queries';

    private DocumentSearchService $documentSearchService;
    private ChatbotPermissionService $permissionService;
    private SecureDocumentSearchTool $searchTool;

    public function __construct(
        DocumentSearchService $documentSearchService,
        ChatbotPermissionService $permissionService,
        SecureDocumentSearchTool $searchTool
    ) {
        parent::__construct();
        $this->documentSearchService = $documentSearchService;
        $this->permissionService = $permissionService;
        $this->searchTool = $searchTool;
    }

    public function handle(): int
    {
        $query = $this->argument('query');
        $userId = $this->option('user');
        $useBasic = $this->option('basic');
        $limit = (int) $this->option('limit');
        $showContent = $this->option('show-content');
        $showPermissions = $this->option('show-permissions');

        if (!$userId) {
            $this->error('--user option is required. Please provide a user ID.');
            return Command::FAILURE;
        }

        // Load user
        $user = User::find($userId);
        if (!$user) {
            $this->error("User with ID {$userId} not found.");
            return Command::FAILURE;
        }

        $this->info("=== Document Search Test ===");
        $this->info("Query: {$query}");
        $this->info("User: {$user->name} (ID: {$user->id})");
        $this->info("Search Type: " . ($useBasic ? 'Basic Text Search' : 'AI-Powered Semantic Search'));
        $this->info("Limit: {$limit}");
        $this->newLine();

        // Show user permissions if requested
        if ($showPermissions) {
            $this->showUserPermissions($user);
        }

        try {
            if ($useBasic) {
                $this->performBasicSearch($user, $query, $limit, $showContent);
            } else {
                $this->performAISearch($user, $query, $limit, $showContent);
            }
        } catch (\Exception $e) {
            $this->error("Search failed: " . $e->getMessage());
            $this->error("Stack trace: " . $e->getTraceAsString());
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function showUserPermissions(User $user): void
    {
        $this->info("=== User Permissions ===");

        $context = $this->permissionService->getUserContext($user);
        $this->info("User Context:");
        foreach ($context as $key => $value) {
            $this->line("  {$key}: " . (is_array($value) ? implode(', ', $value) : $value));
        }
        $this->newLine();

        $accessibleResources = $this->permissionService->getAccessibleResources($user);
        $this->info("Accessible Resources:");
        foreach ($accessibleResources as $resource => $description) {
            $canAccess = $this->permissionService->canAccess($user, $resource) ? '✓' : '✗';
            $this->line("  {$canAccess} {$resource}: {$description}");
        }
        $this->newLine();
    }

    private function performBasicSearch(User $user, string $query, int $limit, bool $showContent): void
    {
        $this->info("=== Basic Document Search Results ===");

        $results = $this->documentSearchService->search($user, $query, ['limit' => $limit]);

        Log::info($results);

        if (empty($results)) {
            $this->warn("No documents found matching your query.");
            return;
        }

        $this->info("Found " . count($results) . " document(s):");
        $this->newLine();

        foreach ($results as $index => $result) {
            $this->line("<fg=cyan>Result " . ($index + 1) . ":</>");
            $this->line("  File: {$result['file_path']}");
            $this->line("  Score: " . number_format($result['relevance_score'], 2));
            $this->line("  Size: " . number_format($result['file_size']) . " bytes");
            $this->line("  Modified: {$result['last_modified']}");

            if (isset($result['excerpt'])) {
                $this->line("  Excerpt: " . substr($result['excerpt'], 0, 150) . "...");
            }

            if ($showContent && isset($result['content'])) {
                $this->line("  Content Preview:");
                $this->line("    " . substr($result['content'], 0, 300) . "...");
            }

            $this->newLine();
        }
    }

    private function performAISearch(User $user, string $query, int $limit, bool $showContent): void
    {
        $this->info("=== AI-Powered Document Search Results ===");

        // Use the SecureDocumentSearchTool for AI-powered search
        $searchParams = [
            'query' => $query,
            'max_results' => $limit,
            'include_content' => $showContent
        ];

        $result = $this->searchTool->execute($searchParams, $user);

        Log::info($result);

        if (!$result || !isset($result['documents'])) {
            $this->warn("No documents found or search failed.");
            if (isset($result['error'])) {
                $this->error("Error: " . $result['error']);
            }
            return;
        }

        $documents = $result['documents'];
        $this->info("Found " . count($documents) . " document(s):");

        if (isset($result['summary'])) {
            $this->info("AI Summary: " . $result['summary']);
        }

        $this->newLine();

        foreach ($documents as $index => $doc) {
            $this->line("<fg=cyan>Result " . ($index + 1) . ":</>");
            $this->line("  File: {$doc['file_path']}");
            $this->line("  Similarity: " . number_format($doc['similarity_score'], 3));

            if (isset($doc['chunk_text'])) {
                $this->line("  Relevant Content: " . substr($doc['chunk_text'], 0, 200) . "...");
            }

            if ($showContent && isset($doc['full_content'])) {
                $this->line("  Full Content Preview:");
                $this->line("    " . substr($doc['full_content'], 0, 300) . "...");
            }

            if (isset($doc['metadata'])) {
                $this->line("  Metadata: " . json_encode($doc['metadata']));
            }

            $this->newLine();
        }
    }
}

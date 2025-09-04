<?php

namespace Condoedge\Chatbot\Services;

use App\Models\User;
use Condoedge\Chatbot\Services\ChatbotPermissionService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Collection;

class DocumentSearchService
{
    protected ChatbotPermissionService $permissionService;
    
    /**
     * Searchable document directories
     */
    protected array $searchDirectories = [
        'test-documents/teams',
        'test-documents/unions', 
        'test-documents/general',
        'documents/teams',
        'documents/unions',
        'documents/general',
        'documents/admin',
        'documents/financial',
        'documents/management',
        'documents/supplier',
        'resources/help',
    ];

    /**
     * Supported file extensions for search
     */
    protected array $supportedExtensions = [
        'txt', 'md', 'pdf', 'doc', 'docx', 'rtf', 'html', 'htm'
    ];

    public function __construct(ChatbotPermissionService $permissionService)
    {
        $this->permissionService = $permissionService;
    }

    /**
     * Search for documents based on user query and permissions
     * 
     * @param User $user
     * @param string $query
     * @param array $filters - Optional filters like document_type, team_id, etc.
     * @return Collection
     */
    public function search(User $user, string $query, array $filters = []): Collection
    {
        try {
            Log::info('Document search initiated', [
                'user_id' => $user->id,
                'query' => $query,
                'filters' => $filters
            ]);

            $results = collect();
            
            // Get all accessible documents for the user
            $accessibleDocuments = $this->getAccessibleDocuments($user);
            
            // Filter documents based on search query
            $matchingDocuments = $this->filterDocumentsByQuery($accessibleDocuments, $query, $filters);
            
            // Read and score document contents
            foreach ($matchingDocuments as $document) {
                $content = $this->readDocumentContent($document['path']);
                if ($content !== null) {
                    $relevanceScore = $this->calculateRelevanceScore($content, $query);
                    
                    if ($relevanceScore > 0) {
                        $results->push([
                            'path' => $document['path'],
                            'title' => $document['title'],
                            'type' => $document['type'],
                            'content' => $this->extractRelevantContent($content, $query),
                            'relevance_score' => $relevanceScore,
                            'context' => $document['context'],
                        ]);
                    }
                }
            }
            
            // Sort by relevance score
            return $results->sortByDesc('relevance_score')->take(10);
            
        } catch (\Exception $e) {
            Log::error('Document search failed', [
                'user_id' => $user->id,
                'query' => $query,
                'error' => $e->getMessage()
            ]);
            
            return collect();
        }
    }

    /**
     * Get all documents accessible to the user based on permissions
     */
    protected function getAccessibleDocuments(User $user): Collection
    {
        $documents = collect();
        
        foreach ($this->searchDirectories as $directory) {
            $directoryPath = storage_path("app/{$directory}");
            
            if (!File::exists($directoryPath)) {
                continue;
            }
            
            $files = $this->scanDirectoryRecursive($directoryPath, $directory);
            
            foreach ($files as $file) {
                if ($this->permissionService->canAccessDocument($user, $file['path'])) {
                    $documents->push($file);
                }
            }
        }
        
        return $documents;
    }

    /**
     * Recursively scan directory for documents
     */
    protected function scanDirectoryRecursive(string $fullPath, string $relativePath): array
    {
        $files = [];
        
        if (!File::exists($fullPath)) {
            return $files;
        }
        
        $items = File::allFiles($fullPath);
        
        foreach ($items as $item) {
            $extension = $item->getExtension();
            
            if (in_array(strtolower($extension), $this->supportedExtensions)) {
                $itemPath = str_replace(storage_path('app/'), '', $item->getPathname());
                // Normalize path separators for cross-platform compatibility
                $itemPath = str_replace('\\', '/', $itemPath);
                
                $files[] = [
                    'path' => $itemPath,
                    'title' => $this->generateTitleFromPath($itemPath),
                    'type' => $this->determineDocumentType($itemPath),
                    'context' => $this->extractContextFromPath($itemPath),
                    'size' => $item->getSize(),
                    'modified' => $item->getMTime(),
                ];
            }
        }
        
        return $files;
    }

    /**
     * Filter documents based on search query and filters
     */
    protected function filterDocumentsByQuery(Collection $documents, string $query, array $filters): Collection
    {
        return $documents->filter(function ($document) use ($query, $filters) {
            // Apply filters first
            if (!empty($filters['document_type']) && $document['type'] !== $filters['document_type']) {
                return false;
            }
            
            if (!empty($filters['team_id']) && 
                (!isset($document['context']['team_id']) || $document['context']['team_id'] != $filters['team_id'])) {
                return false;
            }
            
            if (!empty($filters['union_id']) && 
                (!isset($document['context']['union_id']) || $document['context']['union_id'] != $filters['union_id'])) {
                return false;
            }
            
            // Check if document title or path matches query
            $searchText = strtolower($document['title'] . ' ' . $document['path']);
            $queryWords = explode(' ', strtolower(trim($query)));
            
            foreach ($queryWords as $word) {
                if (strlen($word) > 2 && str_contains($searchText, $word)) {
                    return true;
                }
            }
            
            return false;
        });
    }

    /**
     * Read document content safely
     */
    protected function readDocumentContent(string $filePath): ?string
    {
        try {
            $fullPath = storage_path("app/{$filePath}");
            
            if (!File::exists($fullPath)) {
                return null;
            }
            
            $extension = pathinfo($fullPath, PATHINFO_EXTENSION);
            
            return match (strtolower($extension)) {
                'txt', 'md', 'html', 'htm' => File::get($fullPath),
                'pdf' => $this->extractPdfText($fullPath),
                'doc', 'docx' => $this->extractDocText($fullPath),
                'rtf' => $this->extractRtfText($fullPath),
                default => null
            };
            
        } catch (\Exception $e) {
            Log::warning('Failed to read document content', [
                'file_path' => $filePath,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    /**
     * Extract text from PDF (basic implementation)
     */
    protected function extractPdfText(string $filePath): ?string
    {
        // This is a basic implementation. For production, consider using
        // libraries like smalot/pdfparser or pdftotext command
        
        try {
            if (class_exists('\Smalot\PdfParser\Parser')) {
                $parser = new \Smalot\PdfParser\Parser();
                $pdf = $parser->parseFile($filePath);
                return $pdf->getText();
            }
            
            // Fallback: Try using pdftotext if available
            if (shell_exec('which pdftotext')) {
                $tempFile = tempnam(sys_get_temp_dir(), 'pdf_extract_');
                $command = "pdftotext '" . escapeshellarg($filePath) . "' '$tempFile'";
                shell_exec($command);
                
                if (file_exists($tempFile)) {
                    $content = file_get_contents($tempFile);
                    unlink($tempFile);
                    return $content;
                }
            }
            
            return '[PDF content - extraction not available]';
            
        } catch (\Exception $e) {
            return '[PDF content - extraction failed]';
        }
    }

    /**
     * Extract text from DOC/DOCX files (basic implementation)
     */
    protected function extractDocText(string $filePath): ?string
    {
        // Basic implementation. For production, consider using
        // PhpOffice/PhpWord or similar libraries
        
        try {
            if (class_exists('\PhpOffice\PhpWord\IOFactory')) {
                $phpWord = \PhpOffice\PhpWord\IOFactory::load($filePath);
                $content = '';
                
                foreach ($phpWord->getSections() as $section) {
                    foreach ($section->getElements() as $element) {
                        if (method_exists($element, 'getText')) {
                            $content .= $element->getText() . "\n";
                        }
                    }
                }
                
                return $content;
            }
            
            return '[DOC content - extraction not available]';
            
        } catch (\Exception $e) {
            return '[DOC content - extraction failed]';
        }
    }

    /**
     * Extract text from RTF files (basic implementation)  
     */
    protected function extractRtfText(string $filePath): ?string
    {
        try {
            $content = file_get_contents($filePath);
            // Basic RTF text extraction - remove RTF formatting
            $content = preg_replace('/\{[^}]*\}/', '', $content);
            $content = preg_replace('/\\\\[a-z]+\d*/', '', $content);
            return trim($content);
        } catch (\Exception $e) {
            return '[RTF content - extraction failed]';
        }
    }

    /**
     * Calculate relevance score for search results
     */
    protected function calculateRelevanceScore(string $content, string $query): int
    {
        $score = 0;
        $queryWords = explode(' ', strtolower(trim($query)));
        $contentLower = strtolower($content);
        
        foreach ($queryWords as $word) {
            if (strlen($word) > 2) {
                $count = substr_count($contentLower, $word);
                $score += $count * (strlen($word) > 4 ? 2 : 1);
            }
        }
        
        return $score;
    }

    /**
     * Extract relevant content snippet for search results
     */
    protected function extractRelevantContent(string $content, string $query, int $maxLength = 300): string
    {
        $queryWords = explode(' ', strtolower(trim($query)));
        $contentLines = explode("\n", $content);
        
        // Find lines containing query words
        $relevantLines = [];
        foreach ($contentLines as $line) {
            $lineLower = strtolower($line);
            foreach ($queryWords as $word) {
                if (strlen($word) > 2 && str_contains($lineLower, $word)) {
                    $relevantLines[] = trim($line);
                    break;
                }
            }
        }
        
        // Join relevant lines and truncate if needed
        $snippet = implode(" ... ", array_slice($relevantLines, 0, 3));
        
        if (strlen($snippet) > $maxLength) {
            $snippet = substr($snippet, 0, $maxLength) . '...';
        }
        
        return $snippet ?: substr($content, 0, $maxLength) . '...';
    }

    /**
     * Generate human-readable title from file path
     */
    protected function generateTitleFromPath(string $path): string
    {
        $filename = pathinfo($path, PATHINFO_FILENAME);
        
        // Convert underscores and dashes to spaces
        $title = str_replace(['_', '-'], ' ', $filename);
        
        // Capitalize words
        $title = ucwords($title);
        
        return $title;
    }

    /**
     * Determine document type from path
     */
    protected function determineDocumentType(string $path): string
    {
        if (str_contains($path, '/teams/')) return 'team_document';
        if (str_contains($path, '/unions/')) return 'union_document';
        if (str_contains($path, '/financial/')) return 'financial_document';
        if (str_contains($path, '/admin/')) return 'administrative_document';
        if (str_contains($path, '/management/')) return 'management_document';
        if (str_contains($path, '/supplier/')) return 'supplier_document';
        if (str_contains($path, '/help/')) return 'help_document';
        
        return 'general_document';
    }

    /**
     * Extract context information from file path
     */
    protected function extractContextFromPath(string $path): array
    {
        $context = [];
        
        // Extract team ID
        if (preg_match('/\/teams\/(\d+)\//', $path, $matches)) {
            $context['team_id'] = (int) $matches[1];
        }
        
        // Extract union ID
        if (preg_match('/\/unions\/(\d+)\//', $path, $matches)) {
            $context['union_id'] = (int) $matches[1];
        }
        
        // Extract document category
        if (str_contains($path, '/financial/')) {
            $context['category'] = 'financial';
        } elseif (str_contains($path, '/admin/')) {
            $context['category'] = 'administrative';
        } elseif (str_contains($path, '/management/')) {
            $context['category'] = 'management';
        } elseif (str_contains($path, '/help/')) {
            $context['category'] = 'help';
        }
        
        return $context;
    }

    /**
     * Get document suggestions based on user's accessible resources
     */
    public function getDocumentSuggestions(User $user): array
    {
        $accessibleResources = $this->permissionService->getAccessibleResources($user);
        $suggestions = [];
        
        foreach ($accessibleResources as $resource) {
            $suggestions[] = match ($resource) {
                'team_documents' => 'team procedures and guidelines',
                'union_documents' => 'union bylaws and regulations',
                'financial_data' => 'financial reports and budgets',
                'administrative_docs' => 'administrative policies and forms',
                'management_tools' => 'management procedures and tools',
                'supplier_portal' => 'supplier documentation and contracts',
                'general_help' => 'general help and FAQ',
                default => $resource
            };
        }
        
        return $suggestions;
    }
}
<?php

namespace Condoedge\Chatbot\Console\Commands;

use Illuminate\Console\Command;
use Condoedge\Chatbot\Services\AI\OpenAIService;
use Condoedge\Chatbot\Services\AI\QdrantService;
use Condoedge\Chatbot\Services\DocumentSearchService;
use Condoedge\Chatbot\Models\ChatbotDocumentEmbedding;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class ChatbotIngestDocuments extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'chatbot:ingest-documents
                            {--path= : Specific path to ingest (relative to storage/app)}
                            {--force : Force re-ingestion of existing documents}
                            {--dry-run : Show what would be ingested without processing}
                            {--chunk-size=1000 : Size of text chunks for embeddings}
                            {--batch-size=10 : Number of documents to process in batch}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Ingest documents into vector database for AI chatbot search';

    protected OpenAIService $openAIService;
    protected QdrantService $qdrantService;
    protected DocumentSearchService $documentSearchService;

    public function __construct(
        OpenAIService $openAIService,
        QdrantService $qdrantService,
        DocumentSearchService $documentSearchService
    ) {
        parent::__construct();
        $this->openAIService = $openAIService;
        $this->qdrantService = $qdrantService;
        $this->documentSearchService = $documentSearchService;
    }

    /**
     * Get the command signature.
     */
    public function getSignature(): string
    {
        return $this->signature;
    }

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('🚀 Starting document ingestion for AI chatbot...');

        // Get options
        $specificPath = $this->option('path');
        $force = $this->option('force');
        $dryRun = $this->option('dry-run');
        $chunkSize = (int) $this->option('chunk-size');
        $batchSize = (int) $this->option('batch-size');

        // Initialize Qdrant collection
        if (!$dryRun) {
            $this->info('Initializing Qdrant collection...');
            if ($this->qdrantService->initializeCollection()) {
                $this->info('✓ Qdrant collection initialized successfully');
            } else {
                $this->error('✗ Failed to initialize Qdrant collection');
                return 1;
            }
        }

        // Find documents to process
        $documents = $this->findDocuments($specificPath);

        if (empty($documents)) {
            $this->warn('No documents found to process.');
            return;
        }

        $doc_count = count($documents);
        $this->info("Found {$doc_count} documents to process.");

        if ($dryRun) {
            $this->showDryRunResults($documents);
            return;
        }

        // Process documents in batches
        $batches = array_chunk($documents, $batchSize);
        $totalProcessed = 0;
        $totalChunks = 0;
        $errors = [];

        $progressBar = $this->output->createProgressBar(count($documents));
        $progressBar->start();

        foreach ($batches as $batch) {
            foreach ($batch as $document) {
                try {
                    $result = $this->processDocument($document, $chunkSize, $force);
                    $totalProcessed++;
                    $totalChunks += $result['chunks_created'];

                    $progressBar->advance();
                } catch (\Exception $e) {
                    $errors[] = [
                        'document' => $document['path'],
                        'error' => $e->getMessage()
                    ];
                    $progressBar->advance();
                }
            }

            // Small delay between batches to avoid overwhelming APIs
            if (count($batches) > 1) {
                sleep(1);
            }
        }

        $progressBar->finish();
        $this->newLine(2);

        // Show results
        $this->displayResults($totalProcessed, $totalChunks, $errors);
    }

    /**
     * Find documents to process
     */
    protected function findDocuments(?string $specificPath = null): array
    {
        $searchPaths = $specificPath ? [$specificPath] : [
            'documents/teams',
            'documents/unions',
            'documents/general',
            'documents/admin',
            'documents/financial',
            'documents/management',
            'documents/supplier',
            'resources/help',
        ];

        $supportedExtensions = ['txt', 'md', 'pdf', 'doc', 'docx', 'rtf', 'html', 'htm'];
        $documents = [];

        foreach ($searchPaths as $searchPath) {
            $fullPath = storage_path("app/{$searchPath}");

            if (!File::exists($fullPath)) {
                continue;
            }

            $files = File::allFiles($fullPath);

            foreach ($files as $file) {
                $extension = strtolower($file->getExtension());

                if (in_array($extension, $supportedExtensions)) {
                    $relativePath = str_replace(storage_path('app/'), '', $file->getPathname());
                    $relativePath = str_replace('\\', '/', $relativePath); // Normalize path separators

                    try {
                        $documents[] = [
                            'path' => $relativePath,
                            'full_path' => $file->getPathname(),
                            'size' => $file->getSize(),
                            'modified' => $file->getMTime(),
                            'extension' => $extension,
                            'type' => $this->determineDocumentType($relativePath),
                            'team_id' => $this->extractTeamId($relativePath),
                            'union_id' => $this->extractUnionId($relativePath),
                        ];
                    } catch (\Exception $e) {
                        // Skip files that can't be accessed
                        continue;
                    }
                }
            }
        }

        return $documents;
    }

    /**
     * Process a single document
     */
    protected function processDocument(array $document, int $chunkSize, bool $force): array
    {
        $documentPath = $document['path'];

        try {
            $contentHash = md5_file($document['full_path']);
        } catch (\Exception $e) {
            throw new \Exception("Could not read file for hashing: {$documentPath}");
        }

        // Check if document already processed (unless forced)
        if (!$force) {
            $existing = ChatbotDocumentEmbedding::where('document_path', $documentPath)
                ->where('content_hash', $contentHash)
                ->exists();

            if ($existing) {
                return ['chunks_created' => 0, 'skipped' => true];
            }
        }

        // Remove existing embeddings for this document
        ChatbotDocumentEmbedding::where('document_path', $documentPath)->delete();

        // Read document content
        $content = $this->readDocumentContent($document);
        if (empty($content)) {
            throw new \Exception("Could not read content from document: {$documentPath}");
        }

        // Create chunks
        $chunks = $this->createTextChunks($content, $chunkSize);
        $chunksCreated = 0;
        $vectors = [];

        foreach ($chunks as $index => $chunk) {
            $chunkId = $this->generateChunkId($documentPath, $index);

            // Generate embedding
            $embedding = $this->openAIService->createEmbedding($chunk);

            // Store in database
            $embeddingRecord = ChatbotDocumentEmbedding::create([
                'document_path' => $documentPath,
                'chunk_id' => $chunkId,
                'content' => $chunk,
                'content_hash' => $contentHash,
                'team_id' => $document['team_id'],
                'union_id' => $document['union_id'],
                'document_type' => $document['type'],
                'access_level' => $this->determineAccessLevel($document),
                'metadata' => [
                    'chunk_index' => $index,
                    'total_chunks' => count($chunks),
                    'file_size' => $document['size'],
                    'file_extension' => $document['extension'],
                    'modified_at' => date('Y-m-d H:i:s', $document['modified']),
                ],
                'embedded_at' => now(),
            ]);

            // Prepare vector for Qdrant
            $vectors[] = $this->qdrantService->createDocumentPoint(
                $documentPath,
                $chunkId,
                $embedding,
                [
                    'document_path' => $documentPath,
                    'chunk_index' => $index,
                    'document_type' => $document['type'],
                    'team_id' => $document['team_id'],
                    'union_id' => $document['union_id'],
                    'access_level' => $this->determineAccessLevel($document),
                    'content_preview' => Str::limit($chunk, 200),
                ]
            );

            $embeddingRecord->update(['qdrant_point_id' => $chunkId]);
            $chunksCreated++;
        }

        // Add vectors to Qdrant in batch
        if (!empty($vectors)) {
            $this->qdrantService->addVectors($vectors);
        }

        return ['chunks_created' => $chunksCreated, 'skipped' => false];
    }

    /**
     * Read document content based on file type
     */
    protected function readDocumentContent(array $document): string
    {
        $extension = $document['extension'];
        $fullPath = $document['full_path'];

        return match ($extension) {
            'txt', 'md', 'html', 'htm' => File::get($fullPath),
            'pdf' => $this->extractPdfContent($fullPath),
            'doc', 'docx' => $this->extractDocContent($fullPath),
            'rtf' => $this->extractRtfContent($fullPath),
            default => ''
        };
    }

    /**
     * Extract PDF content (basic implementation)
     */
    protected function extractPdfContent(string $filePath): string
    {
        // Try using pdftotext if available
        if (shell_exec('which pdftotext 2>/dev/null')) {
            $tempFile = tempnam(sys_get_temp_dir(), 'pdf_extract_');
            $command = "pdftotext " . escapeshellarg($filePath) . " " . escapeshellarg($tempFile);
            shell_exec($command);

            if (file_exists($tempFile)) {
                $content = file_get_contents($tempFile);
                unlink($tempFile);
                return $content ?: '[PDF content could not be extracted]';
            }
        }

        return '[PDF content - extraction not available. Install pdftotext for PDF support.]';
    }

    /**
     * Extract DOC/DOCX content (basic implementation)
     */
    protected function extractDocContent(string $filePath): string
    {
        // This would require PhpOffice/PhpWord or similar
        return '[DOC content - extraction not available. Install PhpOffice/PhpWord for DOC support.]';
    }

    /**
     * Extract RTF content
     */
    protected function extractRtfContent(string $filePath): string
    {
        $content = file_get_contents($filePath);
        // Basic RTF text extraction - remove RTF formatting
        $content = preg_replace('/\{[^}]*\}/', '', $content);
        $content = preg_replace('/\\\\[a-z]+\d*/', '', $content);
        return trim($content);
    }

    /**
     * Create text chunks from content
     */
    protected function createTextChunks(string $content, int $chunkSize): array
    {
        $content = trim($content);
        if (empty($content)) {
            return [];
        }

        // Simple sentence-aware chunking
        $sentences = preg_split('/(?<=[.!?])\s+/', $content);
        $chunks = [];
        $currentChunk = '';

        foreach ($sentences as $sentence) {
            $sentence = trim($sentence);
            if (empty($sentence)) continue;

            // If adding this sentence would exceed chunk size, start new chunk
            if (strlen($currentChunk . ' ' . $sentence) > $chunkSize && !empty($currentChunk)) {
                $chunks[] = trim($currentChunk);
                $currentChunk = $sentence;
            } else {
                $currentChunk = empty($currentChunk) ? $sentence : $currentChunk . ' ' . $sentence;
            }
        }

        // Add the last chunk if not empty
        if (!empty($currentChunk)) {
            $chunks[] = trim($currentChunk);
        }

        return $chunks;
    }

    /**
     * Generate unique chunk ID
     */
    protected function generateChunkId(string $documentPath, int $index): string
    {
        return md5($documentPath . '_chunk_' . $index);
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
     * Extract team ID from path
     */
    protected function extractTeamId(string $path): ?int
    {
        if (preg_match('/\/teams\/(\d+)\//', $path, $matches)) {
            return (int) $matches[1];
        }
        return null;
    }

    /**
     * Extract union ID from path
     */
    protected function extractUnionId(string $path): ?int
    {
        if (preg_match('/\/unions\/(\d+)\//', $path, $matches)) {
            return (int) $matches[1];
        }
        return null;
    }

    /**
     * Determine access level for document
     */
    protected function determineAccessLevel(array $document): string
    {
        $type = $document['type'];

        return match ($type) {
            'financial_document' => 'financial',
            'administrative_document' => 'administrative',
            'management_document' => 'management',
            'team_document' => 'team',
            'union_document' => 'union',
            'supplier_document' => 'supplier',
            default => 'general'
        };
    }

    /**
     * Show dry run results
     */
    protected function showDryRunResults(array $documents): void
    {
        $this->info('📋 Dry run results:');

        $byType = [];
        $totalSize = 0;

        foreach ($documents as $doc) {
            $byType[$doc['type']] = ($byType[$doc['type']] ?? 0) + 1;
            $totalSize += $doc['size'];
        }

        $this->table(
            ['Document Type', 'Count'],
            collect($byType)->map(fn($count, $type) => [$type, $count])->toArray()
        );

        $this->info("Total documents: " . count($documents));
        $this->info("Total size: " . $this->formatBytes($totalSize));
        $this->info("Estimated chunks: ~" . (int)(count($documents) * 5));
    }

    /**
     * Display final results
     */
    protected function displayResults(int $processed, int $chunks, array $errors): void
    {
        $this->info("✅ Document ingestion completed!");
        $this->info("📄 Documents processed: {$processed}");
        $this->info("🧩 Chunks created: {$chunks}");

        if (!empty($errors)) {
            $this->error("❌ Errors encountered: " . count($errors));
            foreach ($errors as $error) {
                $this->line("  • {$error['document']}: {$error['error']}");
            }
        }
    }

    /**
     * Format bytes to human readable
     */
    protected function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;

        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return round($bytes, 2) . ' ' . $units[$i];
    }
}

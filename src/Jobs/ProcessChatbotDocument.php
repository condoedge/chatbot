<?php

namespace Condoedge\Chatbot\Jobs;

use App\Models\File;
use Condoedge\Chatbot\Models\ChatbotDocumentEmbedding;
use Condoedge\Chatbot\Services\AI\OpenAIService;
use Condoedge\Chatbot\Services\AI\QdrantService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProcessChatbotDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected File $file;

    public $timeout = 300;
    public $tries = 3;

    /**
     * Create a new job instance.
     */
    public function __construct(File $file)
    {
        $this->file = $file;
    }

    /**
     * Execute the job.
     */
    public function handle(OpenAIService $openAIService, QdrantService $qdrantService): void
    {
        try {
            if (!$this->isFileEligible()) {
                Log::info("Skipping file {$this->file->id}: not eligible for chatbot processing");
                return;
            }
            
            $content = $this->extractFileContent();
            if (empty($content)) {
                Log::warning("No content extracted from file {$this->file->id}: {$this->file->name}");
                return;
            }
            
            $contentHash = md5($content);
            
            if ($this->file->content_hash === $contentHash && $this->file->chatbot_indexed) {
                Log::info("File {$this->file->id} already processed with same content hash");
                return;
            }
            
            $this->cleanupExistingEmbeddings();


            $qdrantService->initializeCollection();
            
            $chunks = $this->createTextChunks($content);
            if (empty($chunks)) {
                Log::warning("No chunks created for file {$this->file->id}: {$this->file->name}");
                return;
            }

            $chunksCreated = 0;
            $vectors = [];

            foreach ($chunks as $index => $chunk) {
                $chunkId = $this->generateChunkId($index);
                
                $embedding = $openAIService->createEmbedding($chunk);
                if (!$embedding) {
                    Log::error("Failed to create embedding for chunk {$index} of file {$this->file->id}");
                    continue;
                }
                
                $embeddingRecord = ChatbotDocumentEmbedding::create([
                    'document_path' => $this->getDocumentPath(),
                    'chunk_id' => $chunkId,
                    'content' => $chunk,
                    'content_hash' => $contentHash,
                    'team_id' => $this->file->team_id,
                    'union_id' => $this->file->union_id,
                    'document_type' => 'uploaded_file',
                    'access_level' => $this->determineAccessLevel(),
                    'metadata' => [
                        'file_id' => $this->file->id,
                        'chunk_index' => $index,
                        'total_chunks' => count($chunks),
                        'file_size' => $this->file->size ?? 0,
                        'file_name' => $this->file->name,
                        'file_extension' => pathinfo($this->file->name, PATHINFO_EXTENSION),
                        'file_type' => $this->file->type,
                        'visibility' => $this->file->public,
                        'tags' => $this->file->tags->pluck('name')->toArray(),
                    ],
                    'embedded_at' => now(),
                ]);
                
                $vectors[] = $qdrantService->createDocumentPoint(
                    $this->getDocumentPath(),
                    $chunkId,
                    $embedding,
                    [
                        'file_id' => $this->file->id,
                        'file_owner_id' => $this->file->user_id,
                        'document_path' => $this->getDocumentPath(),
                        'chunk_index' => $index,
                        'document_type' => 'uploaded_file',
                        'team_id' => $this->file->team_id,
                        'union_id' => $this->file->union_id,
                        'access_level' => $this->determineAccessLevel(),
                        'visibility' => $this->file->public,
                        'file_name' => $this->file->name,
                        'file_type' => $this->file->type,
                        'tags' => $this->file->tags->pluck('name')->toArray(),
                        'content_preview' => Str::limit($chunk, 200),
                    ]
                );

                $embeddingRecord->update(['qdrant_point_id' => $chunkId]);
                $chunksCreated++;
            }
            
            if (!empty($vectors)) {
                $qdrantService->addVectors($vectors);
            }

            // Update file record
            $this->file->update([
                'chatbot_indexed' => true,
                'chatbot_indexed_at' => now(),
                'content_hash' => $contentHash,
            ]);

            Log::info("Successfully processed file {$this->file->id}: {$chunksCreated} chunks created");

        } catch (\Exception $e) {
            Log::error("Error processing file {$this->file->id} for chatbot: {$e->getMessage()}", [
                'exception' => $e,
                'file' => $this->file->toArray()
            ]);
            throw $e;
        }
    }

    /**
     * Check if file is eligible for chatbot processing
     */
    protected function isFileEligible(): bool
    {
        if (!$this->file->chatbot_indexing_enabled) {
            return false;
        }
        
        if (!Storage::disk('local')->exists($this->file->path)) {
            return false;
        }
        
        $extension = strtolower(pathinfo($this->file->name, PATHINFO_EXTENSION));
        $supportedExtensions = ['txt', 'md', 'pdf', 'doc', 'docx', 'rtf', 'html', 'htm'];

        return in_array($extension, $supportedExtensions);
    }

    /**
     * Extract content from file based on type
     */
    protected function extractFileContent(): string
    {
        $filePath = Storage::disk('local')->path($this->file->path);
        $extension = strtolower(pathinfo($this->file->name, PATHINFO_EXTENSION));

        return match ($extension) {
            'txt', 'md', 'html', 'htm' => file_get_contents($filePath),
            'pdf' => $this->extractPdfContent($filePath),
            'doc', 'docx' => $this->extractDocContent($filePath),
            'rtf' => $this->extractRtfContent($filePath),
            default => ''
        };
    }

    /**
     * Extract PDF content
     */
    protected function extractPdfContent(string $filePath): string
    {
        if (shell_exec('which pdftotext 2>/dev/null')) {
            $tempFile = tempnam(sys_get_temp_dir(), 'pdf_extract_');
            $command = "pdftotext " . escapeshellarg($filePath) . " " . escapeshellarg($tempFile) . " 2>/dev/null";
            shell_exec($command);

            if (file_exists($tempFile)) {
                $content = file_get_contents($tempFile);
                unlink($tempFile);
                return $content ?: '';
            }
        }

        return '';
    }

    /**
     * Extract DOC/DOCX content
     */
    protected function extractDocContent(string $filePath): string
    {
        // This would require PhpOffice/PhpWord or similar
        // For now, return empty - can be extended later
        return '';
    }

    /**
     * Extract RTF content
     */
    protected function extractRtfContent(string $filePath): string
    {
        $content = file_get_contents($filePath);
        $content = preg_replace('/\{[^}]*\}/', '', $content);
        $content = preg_replace('/\\\\[a-z]+\d*/', '', $content);
        return trim($content);
    }

    /**
     * Create text chunks from content
     */
    protected function createTextChunks(string $content, int $chunkSize = 1000): array
    {
        $content = trim($content);
        if (empty($content)) {
            return [];
        }
        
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
        
        if (!empty($currentChunk)) {
            $chunks[] = trim($currentChunk);
        }

        return $chunks;
    }

    /**
     * Generate unique chunk ID
     */
    protected function generateChunkId(int $index): string
    {
        return md5("file_{$this->file->id}_chunk_{$index}");
    }

    /**
     * Get document path for storage
     */
    protected function getDocumentPath(): string
    {
        return "uploaded_files/{$this->file->id}/{$this->file->name}";
    }

    /**
     * Determine access level based on file visibility and type
     */
    protected function determineAccessLevel(): string
    {
        return match ($this->file->public) {
            0 => 'private', // Private - only owner
            1 => 'team', // Public - team/union members
            2 => 'management', // Management only
            3 => 'admin', // Admin only
            default => 'general'
        };
    }

    /**
     * Clean up existing embeddings for this file
     */
    protected function cleanupExistingEmbeddings(): void
    {
        $existingEmbeddings = ChatbotDocumentEmbedding::where('metadata->file_id', $this->file->id)->get();

        foreach ($existingEmbeddings as $embedding) {
            if ($embedding->qdrant_point_id) {
                try {
                    app(QdrantService::class)->deleteVectors([$embedding->qdrant_point_id]);
                } catch (\Exception $e) {
                    Log::warning("Failed to delete Qdrant vector {$embedding->qdrant_point_id}: {$e->getMessage()}");
                }
            }
        }
        
        ChatbotDocumentEmbedding::where('metadata->file_id', $this->file->id)->delete();
    }

    /**
     * Handle job failure
     */
    public function failed(\Throwable $exception): void
    {
        Log::error("ProcessChatbotDocument job failed for file {$this->file->id}: {$exception->getMessage()}", [
            'exception' => $exception,
            'file_id' => $this->file->id,
        ]);
        
        $this->file->update([
            'chatbot_indexed' => false,
            'chatbot_indexed_at' => null,
        ]);
    }
}
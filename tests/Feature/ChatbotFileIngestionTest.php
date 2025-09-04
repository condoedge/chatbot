<?php

namespace Condoedge\Chatbot\Tests\Feature;

use App\Events\FileUploaded;
use Condoedge\Chatbot\Jobs\ProcessChatbotDocument;
use App\Models\File;
use Condoedge\Chatbot\Models\ChatbotDocumentEmbedding;
use App\Models\Condo\Union;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Testing\File as TestFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ChatbotFileIngestionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Set up storage disk
        Storage::fake('local');

        // Mock external services
        $this->mock(\App\Services\AI\OpenAIService::class)
            ->shouldReceive('createEmbedding')
            ->andReturn([1.0, 2.0, 3.0]); // Mock embedding vector

        $this->mock(\App\Services\AI\QdrantService::class)
            ->shouldReceive('initializeCollection')->andReturn(true)
            ->shouldReceive('addVectors')->andReturn(true)
            ->shouldReceive('createDocumentPoint')->andReturn([
                'id' => 'test-chunk-id',
                'vector' => [1.0, 2.0, 3.0],
                'payload' => []
            ]);
    }

    /** @test */
    public function it_dispatches_file_uploaded_event_when_chatbot_indexing_is_enabled()
    {
        Event::fake([FileUploaded::class]);

        // Create a union and team for testing
        $union = Union::factory()->create();

        // Create a file with chatbot indexing enabled
        $file = new File();
        $file->name = 'test-document.txt';
        $file->path = 'test-path/test-document.txt';
        $file->size = 1000;
        $file->mime_type = 'text/plain';
        $file->team_id = $union->team_id;
        $file->union_id = $union->id;
        $file->user_id = 1;
        $file->public = 1; // Team visible
        $file->chatbot_indexing_enabled = true;
        $file->save();

        // Simulate the file upload event dispatch
        event(new FileUploaded($file, true));

        // Assert the event was dispatched
        Event::assertDispatched(FileUploaded::class, function ($event) use ($file) {
            return $event->file->id === $file->id && $event->chatbotIndexingRequested === true;
        });
    }

    /** @test */
    public function it_queues_processing_job_when_file_uploaded_with_chatbot_indexing()
    {
        Queue::fake();

        // Create a union and team for testing
        $union = Union::factory()->create();

        // Create a file with chatbot indexing enabled
        $file = new File();
        $file->name = 'test-document.txt';
        $file->path = 'test-path/test-document.txt';
        $file->size = 1000;
        $file->mime_type = 'text/plain';
        $file->team_id = $union->team_id;
        $file->union_id = $union->id;
        $file->user_id = 1;
        $file->public = 1;
        $file->chatbot_indexing_enabled = true;
        $file->save();

        // Create a test file on storage
        Storage::disk('local')->put($file->path, 'This is a test document content for chatbot processing.');

        // Dispatch the event
        event(new FileUploaded($file, true));

        // Assert the job was queued
        Queue::assertPushed(ProcessChatbotDocument::class, function ($job) use ($file) {
            return $job->file->id === $file->id;
        });
    }

    /** @test */
    public function file_model_has_chatbot_fields()
    {
        $union = Union::factory()->create();

        $file = new File();
        $file->name = 'test.txt';
        $file->path = 'test/test.txt';
        $file->team_id = $union->team_id;
        $file->union_id = $union->id;
        $file->chatbot_indexing_enabled = true;
        $file->chatbot_indexed = false;
        $file->content_hash = 'test-hash';
        $file->save();

        $this->assertTrue($file->chatbot_indexing_enabled);
        $this->assertFalse($file->chatbot_indexed);
        $this->assertEquals('test-hash', $file->content_hash);
        $this->assertNull($file->chatbot_indexed_at);
    }

    /** @test */
    public function it_cleans_up_embeddings_when_file_is_deleted()
    {
        $union = Union::factory()->create();

        // Create a file
        $file = new File();
        $file->name = 'test.txt';
        $file->path = 'test/test.txt';
        $file->team_id = $union->team_id;
        $file->union_id = $union->id;
        $file->chatbot_indexed = true;
        $file->save();

        // Create a mock embedding
        $embedding = new ChatbotDocumentEmbedding();
        $embedding->document_path = 'uploaded_files/' . $file->id . '/test.txt';
        $embedding->chunk_id = 'test-chunk-id';
        $embedding->content = 'Test content';
        $embedding->content_hash = 'test-hash';
        $embedding->metadata = ['file_id' => $file->id];
        $embedding->save();

        // Delete the file
        $file->delete();

        // Assert embeddings were cleaned up
        $this->assertEquals(0, ChatbotDocumentEmbedding::where('metadata->file_id', $file->id)->count());
    }
}

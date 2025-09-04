<?php

namespace Condoedge\Chatbot\Listeners;

use App\Events\FileUploaded;
use Condoedge\Chatbot\Jobs\ProcessChatbotDocument;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class HandleFileUpload implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * Create the event listener.
     */
    public function __construct()
    {
        
    }

    /**
     * Handle the event.
     */
    public function handle(FileUploaded $event): void
    {
        if (!$event->chatbotIndexingRequested) {
            return;
        }

        try {
            ProcessChatbotDocument::dispatch($event->file)
                //->onQueue('chatbot')
                ->delay(now()->addSeconds(10)); // Small delay to ensure file is fully written

            Log::info("Dispatched chatbot processing job for file {$event->file->id}: {$event->file->name}");

        } catch (\Exception $e) {
            Log::error("Failed to dispatch chatbot processing job for file {$event->file->id}: {$e->getMessage()}", [
                'exception' => $e,
                'file' => $event->file->toArray()
            ]);
        }
    }
}
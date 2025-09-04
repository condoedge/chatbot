<?php

### MAX PUT THIS IN api.php ###
// Guest chatbot endpoint (no authentication required)
//Route::post('/chatbot/message', [Condoedge\Chatbot\Http\Controllers\API\ChatbotController::class, 'message']);

### MAX PUT THESE IN web.php ###
// Authenticated chatbot endpoints with proper session support
//Route::post('/api/chatbot/internal/message', [Condoedge\Chatbot\Http\Controllers\API\ChatbotController::class, 'message']);
//Route::get('/api/chatbot/internal/user-context', [Condoedge\Chatbot\Http\Controllers\API\ChatbotController::class, 'getUserContext']);
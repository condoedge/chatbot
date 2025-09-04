<?php

namespace Condoedge\Chatbot\Kompo\Chatbot;

use Kompo\Form;
use Illuminate\Support\Facades\Auth;

class ChatbotWidget extends Form
{
    // Temporarily remove Vue component to test basic Kompo rendering
    // public $vueComponent = 'VlChatbotWidget';

    public function render()
    {
        return [
            _Html('<div style="position:fixed;bottom:20px;right:20px;background:red;color:white;padding:10px;z-index:9999;">KOMPO TEST: Basic rendering works!</div>')
        ];
    }
}

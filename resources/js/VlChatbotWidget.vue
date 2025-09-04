<template>
    <div style="position: fixed !important; bottom: 16px !important; right: 16px !important; z-index: 9999 !important; width: auto !important; height: auto !important; display: block !important;">
        <button @click="toggleChatbot" style="background-color: #3b82f6 !important; color: white !important; border-radius: 50% !important; padding: 16px !important; box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1) !important; border: none !important; cursor: pointer !important; width: 60px !important; height: 60px !important; display: flex !important; align-items: center !important; justify-content: center !important; position: relative !important;" @mouseover="$event.target.style.backgroundColor='#2563eb'" @mouseout="$event.target.style.backgroundColor='#3b82f6'">
            {{ translations.chat_button || 'Chat' }}
        </button>
        <div v-if="isOpen" class="w-96 h-auto bg-white rounded-lg shadow-lg p-4 mb-4">
            <div class="chatbot-messages" ref="messagesContainer">
                <div v-for="(message, index) in messages" :key="index" :class="['message', `message-author-${message.author}`]">
                    {{ message.text }}
                </div>
                <!-- Thinking indicator -->
                <div v-if="isThinking" class="message message-author-bot thinking-indicator">
                    <div class="thinking-dots">
                        <span></span>
                        <span></span>
                        <span></span>
                    </div>
                </div>
            </div>

            <!-- Show options as buttons if available -->
            <div v-if="currentOptions && currentOptions.length > 0" class="mb-2">
                <div class="text-sm text-gray-600 mb-2">{{ translations.select_option }}</div>
                <div class="flex flex-wrap gap-2">
                    <button
                        v-for="option in currentOptions"
                        :key="option"
                        @click="selectOption(option)"
                        class="bg-gray-200 hover:bg-gray-300 text-gray-800 px-3 py-1 rounded text-sm"
                    >
                        {{ option }}
                    </button>
                </div>
            </div>

            <input
                v-model="currentMessage"
                @keypress.enter="sendMessage"
                :placeholder="translations.type_message_placeholder"
                class="w-full p-2 border border-gray-300 rounded mb-2"
                :disabled="currentOptions && currentOptions.length > 0"
            />
            <button @click="sendMessage" class="w-full bg-blue-500 text-white p-2 rounded hover:bg-blue-600" :disabled="currentOptions && currentOptions.length > 0">
                {{ translations.send_button }}
            </button>
        </div>
    </div>
</template>

<script>
export default {
    name: 'VlChatbotWidget',
    props: {
        locale: {
            type: String,
            default: 'en'
        },
        translations: {
            type: Object,
            default: () => ({
                chat_button: 'Chat',
                send_button: 'Send',
                type_message_placeholder: 'Type your message...',
                select_option: 'Please select an option:'
            })
        },
        isAuthenticated: {
            type: [Boolean, String, Number],
            default: false
        }
    },
    data() {
        return {
            isOpen: false,
            sessionId: null,
            messages: [],
            currentMessage: '',
            currentOptions: [],
            isThinking: false
        };
    },
    mounted() {
        // Ensure proper styling after component mounts
        this.$nextTick(() => {
            const element = this.$el;
            if (element) {
                element.style.cssText = 'position: fixed !important; bottom: 16px !important; right: 16px !important; z-index: 9999 !important; width: auto !important; height: auto !important; display: block !important;';
            }
        });
    },
    computed: {
        apiEndpoint() {
            // Handle different data types that might come from Kompo
            const isAuth = Boolean(this.isAuthenticated) && this.isAuthenticated !== 'false' && this.isAuthenticated !== '0';
            return isAuth ? '/api/chatbot/internal/message' : '/api/chatbot/message';
        }
    },
    methods: {
        toggleChatbot() {
            this.isOpen = !this.isOpen;
            if (this.isOpen && !this.sessionId) {
                this.startConversation();
            }
        },
        startConversation() {
            this.isThinking = true;
            const config = this.getRequestConfig();
            axios.post(this.apiEndpoint, { 
                session_id: null, 
                message: 'start',
                locale: this.locale 
            }, config)
                .then(response => {
                    this.isThinking = false;
                    this.sessionId = response.data.session_id;
                    this.displayMessages(response.data.messages);
                    this.currentOptions = response.data.options || [];
                })
                .catch(error => {
                    this.isThinking = false;
                    console.error('Chatbot error:', error);
                    this.displayMessage({ 
                        author: 'bot', 
                        text: 'Sorry, I\'m having trouble connecting. Please try again later.' 
                    });
                });
        },
        sendMessage() {
            const message = this.currentMessage;
            this.currentMessage = '';

            if (!message) return;

            this.displayMessage({ author: 'user', text: message });
            this.currentOptions = [];
            this.isThinking = true;

            const config = this.getRequestConfig();
            axios.post(this.apiEndpoint, { 
                session_id: this.sessionId, 
                message: message,
                locale: this.locale 
            }, config)
                .then(response => {
                    this.isThinking = false;
                    this.displayMessages(response.data.messages);
                    this.currentOptions = response.data.options || [];
                })
                .catch(error => {
                    this.isThinking = false;
                    console.error('Chatbot error:', error);
                    this.displayMessage({ 
                        author: 'bot', 
                        text: 'Sorry, I encountered an error. Please try again.' 
                    });
                });
        },
        selectOption(option) {
            this.displayMessage({ author: 'user', text: option });
            this.currentOptions = [];
            this.isThinking = true;

            const config = this.getRequestConfig();
            axios.post(this.apiEndpoint, { 
                session_id: this.sessionId, 
                message: option,
                locale: this.locale 
            }, config)
                .then(response => {
                    this.isThinking = false;
                    this.displayMessages(response.data.messages);
                    this.currentOptions = response.data.options || [];
                })
                .catch(error => {
                    this.isThinking = false;
                    console.error('Chatbot error:', error);
                    this.displayMessage({ 
                        author: 'bot', 
                        text: 'Sorry, I encountered an error. Please try again.' 
                    });
                });
        },
        displayMessages(messages) {
            messages.forEach(message => {
                this.displayMessage(message);
            });
            this.$nextTick(() => {
                this.$refs.messagesContainer.scrollTop = this.$refs.messagesContainer.scrollHeight;
            });
        },
        displayMessage(message) {
            this.messages.push(message);
        },
        getRequestConfig() {
            const isAuth = Boolean(this.isAuthenticated) && this.isAuthenticated !== 'false' && this.isAuthenticated !== '0';
            
            // For authenticated users, include CSRF token
            if (isAuth) {
                const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
                return {
                    headers: {
                        'X-CSRF-TOKEN': token,
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                };
            }
            
            return {};
        }
    }
};
</script>

<style scoped>
/* Add some basic styling for the chatbot */
.fixed {
    position: fixed;
}
.bottom-0 {
    bottom: 0;
}
.right-0 {
    right: 0;
}
.m-4 {
    margin: 1rem;
}
.z-50 {
    z-index: 50;
}
.hidden {
    display: none;
}
.w-96 {
    width: 24rem; /* 384px */
}
.h-auto {
    height: auto;
}
.bg-white {
    background-color: #fff;
}
.rounded-lg {
    border-radius: 0.5rem;
}
.shadow-lg {
    box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
}
.p-4 {
    padding: 1rem;
}
.chatbot-messages {
    height: 200px; /* Or a suitable fixed height */
    overflow-y: auto;
    border: 1px solid #eee;
    padding: 10px;
    margin-bottom: 10px;
}
.message {
    margin-bottom: 5px;
}
.message-author-user {
    text-align: right;
    color: blue;
}
.message-author-bot {
    text-align: left;
    color: green;
}
.thinking-indicator {
    display: flex;
    align-items: center;
    padding: 8px 0;
}
.thinking-dots {
    display: flex;
    gap: 4px;
}
.thinking-dots span {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background-color: #9CA3AF;
    animation: thinking 1.4s infinite ease-in-out both;
}
.thinking-dots span:nth-child(1) { animation-delay: -0.32s; }
.thinking-dots span:nth-child(2) { animation-delay: -0.16s; }
.thinking-dots span:nth-child(3) { animation-delay: 0s; }

@keyframes thinking {
    0%, 80%, 100% {
        transform: scale(0);
        opacity: 0.5;
    }
    40% {
        transform: scale(1);
        opacity: 1;
    }
}
</style>

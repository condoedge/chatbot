let sessionId = null;

function toggleChatbot() {
    const chatbotWindow = document.getElementById('chatbot-window');
    chatbotWindow.classList.toggle('hidden');
    if (!chatbotWindow.classList.contains('hidden')) {
        if (!sessionId) {
            startConversation();
        }
    }
}

function startConversation() {
    axios.post('/api/chatbot/message', { session_id: null, message: 'start' })
        .then(response => {
            sessionId = response.data.session_id;
            displayMessages(response.data.messages);
        });
}

function sendMessage() {
    const input = document.getElementById('chatbot-input');
    const message = input.value;
    input.value = '';

    displayMessage({ author: 'user', text: message });

    axios.post('/api/chatbot/message', { session_id: sessionId, message: message })
        .then(response => {
            displayMessages(response.data.messages);
        });
}

function displayMessages(messages) {
    messages.forEach(message => {
        displayMessage(message);
    });
}

function displayMessage(message) {
    const messagesContainer = document.getElementById('chatbot-messages');
    const messageElement = document.createElement('div');
    messageElement.classList.add('message', `message-author-${message.author}`);
    messageElement.innerText = message.text;
    messagesContainer.appendChild(messageElement);
    messagesContainer.scrollTop = messagesContainer.scrollHeight;
}

window.toggleChatbot = toggleChatbot;
window.sendMessage = sendMessage;

document.addEventListener('DOMContentLoaded', () => {
    const toggleButton = document.getElementById('chatbot-toggle-button');
    if (toggleButton) {
        toggleButton.addEventListener('click', toggleChatbot);
    }

    const sendButton = document.getElementById('chatbot-send');
    if (sendButton) {
        sendButton.addEventListener('click', sendMessage);
    }

    const inputField = document.getElementById('chatbot-input');
    if (inputField) {
        inputField.addEventListener('keypress', (e) => {
            if (e.key === 'Enter') {
                sendMessage();
            }
        });
    }
});

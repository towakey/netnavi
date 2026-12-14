<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\ServiceFactory;
use App\Core\View;
use App\Repositories\ConversationRepository;
use App\Repositories\MessageRepository;
use App\Repositories\ModelSettingsRepository;
use App\Repositories\PersonalityRepository;

final class ChatController
{
    public function __construct(private readonly App $app)
    {
    }

    public function show(): void
    {
        $auth = ServiceFactory::auth($this->app);
        $auth->requireLogin();
        $user = $auth->user();

        $conversationRepository = new ConversationRepository($this->app->db());
        $messageRepository = new MessageRepository($this->app->db());
        $conversations = $conversationRepository->listByUser((int)$user['id']);

        $activeConversation = null;
        if (isset($_GET['conversation']) && ctype_digit((string)$_GET['conversation'])) {
            $activeConversation = $conversationRepository->findForUser((int)$_GET['conversation'], (int)$user['id']);
            if ($activeConversation === null) {
                set_flash('指定された会話が見つかりません。', 'error');
                redirect('chat.php');
            }
        } elseif (!isset($_GET['new'])) {
            $activeConversation = $conversationRepository->latestForUser((int)$user['id']);
        }

        $messages = $activeConversation === null
            ? []
            : $messageRepository->listByConversation((int)$activeConversation['id']);

        View::render($this->app, 'chat', [
            'title' => 'Chat',
            'user' => $user,
            'conversations' => $conversations,
            'activeConversation' => $activeConversation,
            'messages' => $messages,
            'chatModel' => (new ModelSettingsRepository($this->app->db()))->forPurpose('chat'),
            'personality' => (new PersonalityRepository($this->app->db()))->active(),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\ServiceFactory;
use App\Core\View;
use App\Repositories\ImprovementFeedbackRepository;

final class FeedbackController
{
    private const OPERATION_LABELS = [
        'chat' => 'Chat',
        'agent' => 'Agent',
        'unknown' => '不明',
    ];

    public function __construct(private readonly App $app)
    {
    }

    public function handle(): void
    {
        $auth = ServiceFactory::auth($this->app);
        $auth->requireLogin();
        $user = $auth->user();

        View::render($this->app, 'feedback', [
            'title' => 'Feedback',
            'user' => $user,
            'items' => (new ImprovementFeedbackRepository($this->app->db()))->latestForUser((int)$user['id']),
            'operationLabels' => self::OPERATION_LABELS,
        ]);
    }
}

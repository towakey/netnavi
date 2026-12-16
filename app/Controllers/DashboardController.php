<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\ServiceFactory;
use App\Core\View;
use App\Repositories\ApiUsageRepository;
use App\Repositories\ConversationRepository;
use App\Repositories\MessageRepository;
use App\Repositories\ModelSettingsRepository;
use App\Repositories\PersonalityRepository;
use App\Repositories\ScheduleRepository;
use App\Repositories\ScheduledTaskRepository;
use App\Repositories\SystemSettingRepository;

final class DashboardController
{
    public function __construct(private readonly App $app)
    {
    }

    public function index(): void
    {
        $auth = ServiceFactory::auth($this->app);
        $auth->requireLogin();
        $user = $auth->user();

        $conversations = new ConversationRepository($this->app->db());
        $messages = new MessageRepository($this->app->db());
        $usage = new ApiUsageRepository($this->app->db());
        $models = new ModelSettingsRepository($this->app->db());
        $personality = new PersonalityRepository($this->app->db());
        $schedules = new ScheduleRepository($this->app->db());
        $tasks = new ScheduledTaskRepository($this->app->db());
        $upcomingSchedules = $schedules->listForUser((int)$user['id'], 'upcoming', 'active', '', date('Y-m-d H:i:s'));

        View::render($this->app, 'dashboard', [
            'title' => 'Dashboard',
            'user' => $user,
            'conversationCount' => $conversations->countByUser((int)$user['id']),
            'messageCount' => $messages->countByUser((int)$user['id']),
            'usageTotals' => $usage->totalsByUser((int)$user['id']),
            'chatModel' => $models->forPurpose('chat'),
            'personality' => $personality->active(),
            'ftsEnabled' => $this->ftsEnabled(),
            'upcomingSchedules' => array_slice($upcomingSchedules, 0, 5),
            'upcomingScheduleCount' => count($upcomingSchedules),
            'tasks' => $tasks->listForUser((int)$user['id']),
        ]);
    }

    private function ftsEnabled(): bool
    {
        return (new SystemSettingRepository($this->app->db()))->get('memory_fts_enabled', '0') === '1';
    }
}

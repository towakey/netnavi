<?php

declare(strict_types=1);

namespace App\Core;

use App\Repositories\AgentRunRepository;
use App\Repositories\ApiUsageRepository;
use App\Repositories\ConversationRepository;
use App\Repositories\ImprovementFeedbackRepository;
use App\Repositories\LoginAttemptRepository;
use App\Repositories\McpServerRepository;
use App\Repositories\MemoryRepository;
use App\Repositories\MessageRepository;
use App\Repositories\ModelSettingsRepository;
use App\Repositories\NotificationRepository;
use App\Repositories\PermissionRepository;
use App\Repositories\PersonalityRepository;
use App\Repositories\ScheduleRepository;
use App\Repositories\ScheduledTaskRepository;
use App\Repositories\SkillRepository;
use App\Repositories\SystemSettingRepository;
use App\Repositories\ToolRepository;
use App\Repositories\UserRepository;
use App\Search\BraveSearchProvider;
use App\Search\HtmlSearchProvider;
use App\Services\AgentService;
use App\Services\ConversationService;
use App\Services\MarketplaceService;
use App\Services\McpService;
use App\Services\MemoryService;
use App\Services\NotificationService;
use App\Services\OpenRouterService;
use App\Services\PermissionManager;
use App\Services\SchedulerService;
use App\Services\ScheduleService;
use App\Services\SearchService;
use App\Services\PageFetcher;
use App\Services\SecretManager;
use App\Services\SkillLoader;
use App\Services\SkillService;
use App\Services\ToolService;
use App\Tools\DatetimeTool;
use App\Tools\MemorySaveTool;
use App\Tools\MemorySearchTool;
use App\Tools\ScheduleCreateTool;
use App\Tools\CalculatorTool;
use App\Tools\FileDeleteTool;
use App\Tools\FileListTool;
use App\Tools\FileReadTool;
use App\Tools\FileWriteTool;
use App\Tools\ImprovementFeedbackTool;
use App\Tools\ReadUrlTool;
use App\Tools\WikipediaTool;
use App\Tools\WeatherTool;
use App\Tools\ScheduleSearchTool;
use App\Tools\WebSearchTool;

final class ServiceFactory
{
    public static function auth(App $app): Auth
    {
        return new Auth(
            new UserRepository($app->db()),
            new LoginAttemptRepository($app->db()),
            (int)$app->config('security.login_max_attempts', 5),
            (int)$app->config('security.login_window_minutes', 15)
        );
    }

    public static function conversationService(App $app): ConversationService
    {
        $llm = new OpenRouterService(self::openRouterConfig($app));
        $memoryService = new MemoryService(
            new MemoryRepository($app->db()),
            new ModelSettingsRepository($app->db()),
            new ApiUsageRepository($app->db()),
            $llm,
            $app->logger()
        );

        return new ConversationService(
            $app->db(),
            new ConversationRepository($app->db()),
            new MessageRepository($app->db()),
            new AgentRunRepository($app->db()),
            $memoryService,
            (int)$app->config('chat.max_message_length', 8000)
        );
    }

    public static function skillService(App $app): SkillService
    {
        return new SkillService(
            new SkillRepository($app->db()),
            new SkillLoader(),
            $app->root('storage/skills')
        );
    }

    public static function scheduleService(App $app): ScheduleService
    {
        return new ScheduleService(new ScheduleRepository($app->db()));
    }

    public static function notificationService(App $app): NotificationService
    {
        return new NotificationService(new NotificationRepository($app->db()));
    }

    public static function schedulerService(App $app): SchedulerService
    {
        return new SchedulerService(
            new ScheduledTaskRepository($app->db()),
            new ScheduleRepository($app->db()),
            self::notificationService($app),
            new UserRepository($app->db())
        );
    }

    public static function marketplaceService(App $app): MarketplaceService
    {
        return new MarketplaceService(
            (array)$app->config('marketplace.github_repos', ['anthropics/skills']),
            $app->root('storage/cache/marketplace')
        );
    }

    public static function searchService(App $app): SearchService
    {
        $settings = new SystemSettingRepository($app->db());
        $braveKey = '';
        $encrypted = $settings->get('brave_api_key_encrypted', '');
        if ($encrypted !== '') {
            try {
                $decrypted = self::secretManager($app)->decrypt($encrypted);
                if (is_string($decrypted)) {
                    $braveKey = $decrypted;
                }
            } catch (\Throwable $e) {
                $app->logger()->error('brave api key decrypt failed', ['error' => $e->getMessage()]);
            }
        }
        $default = $settings->get('search_provider', 'html');

        return new SearchService(
            [
                'html' => new HtmlSearchProvider(),
                'brave' => new BraveSearchProvider($braveKey),
            ],
            in_array($default, ['html', 'brave'], true) ? $default : 'html',
            new PageFetcher()
        );
    }

    public static function toolService(App $app): ToolService
    {
        $memories = new MemoryRepository($app->db());
        $schedules = new ScheduleRepository($app->db());

        $tools = [
            new DatetimeTool(),
            new MemorySearchTool($memories),
            new MemorySaveTool($memories),
            new ImprovementFeedbackTool(new ImprovementFeedbackRepository($app->db())),
            new ScheduleSearchTool($schedules),
            new ScheduleCreateTool($schedules, new ScheduleService($schedules)),
            new WebSearchTool(self::searchService($app)),
            new WeatherTool(null, $app->root('storage/cache/geocode-cache.json')),
            new CalculatorTool(),
            new WikipediaTool(),
            new ReadUrlTool(),
            new FileReadTool($app->root('storage/workspace')),
            new FileWriteTool($app->root('storage/workspace')),
            new FileListTool($app->root('storage/workspace')),
            new FileDeleteTool($app->root('storage/workspace')),
        ];
        foreach (self::mcpService($app)->proxies() as $proxy) {
            $tools[] = $proxy;
        }

        return new ToolService(
            new ToolRepository($app->db()),
            $tools
        );
    }

    public static function mcpService(App $app): McpService
    {
        return new McpService(
            new McpServerRepository($app->db()),
            new ToolRepository($app->db()),
            new SystemSettingRepository($app->db()),
            self::secretManager($app),
            null,
            self::permissionManager($app)
        );
    }

    public static function permissionManager(App $app): PermissionManager
    {
        return new PermissionManager(
            new PermissionRepository($app->db()),
            new ToolRepository($app->db())
        );
    }

    public static function agentService(App $app): AgentService
    {
        $llm = new OpenRouterService(self::openRouterConfig($app));
        $models = new ModelSettingsRepository($app->db());
        $usage = new ApiUsageRepository($app->db());
        $memoryService = new MemoryService(
            new MemoryRepository($app->db()),
            $models,
            $usage,
            $llm,
            $app->logger()
        );

        $toolService = self::toolService($app);
        // 新規追加ツールが未登録だと権限解決で安全側（要承認）に倒れるため、
        // 実行経路の入口で必ず定義を同期する。
        $toolService->sync();

        return new AgentService(
            new AgentRunRepository($app->db()),
            $toolService,
            $models,
            $usage,
            $llm,
            new PersonalityRepository($app->db()),
            $memoryService,
            self::skillService($app),
            (int)$app->config('agent.max_steps', 8),
            (int)$app->config('agent.time_budget_seconds', 100),
            new MessageRepository($app->db()),
            (int)$app->config('chat.history_limit', 30),
            self::permissionManager($app)
        );
    }

    public static function secretManager(App $app): SecretManager
    {
        return new SecretManager($app->root('storage/app.key'));
    }

    public static function openRouterConfig(App $app): array
    {
        $config = $app->config('openrouter', []);
        $config['cache_dir'] = $app->root('storage/cache');
        $encrypted = (new SystemSettingRepository($app->db()))->get('openrouter_api_key_encrypted', '');
        if ($encrypted !== '') {
            try {
                $apiKey = self::secretManager($app)->decrypt($encrypted);
                if (is_string($apiKey) && $apiKey !== '') {
                    $config['api_key'] = $apiKey;
                }
            } catch (\Throwable $e) {
                $app->logger()->error('openrouter api key decrypt failed', ['error' => $e->getMessage()]);
            }
        }

        return $config;
    }
}

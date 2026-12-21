<?php

declare(strict_types=1);

namespace App\Tools;

use App\Repositories\ImprovementFeedbackRepository;

final class ImprovementFeedbackTool implements ToolInterface
{
    public function __construct(private readonly ImprovementFeedbackRepository $feedback)
    {
    }

    public function key(): string
    {
        return 'improvement_feedback';
    }

    public function name(): string
    {
        return '改善フィードバックの記録';
    }

    public function description(): string
    {
        return 'チャット/Agentの動作が明確にうまくいかなかった場合だけ、改善用に事象と推定原因を記録します。成功時や単なる不明瞭な依頼では使わないでください。秘密情報は書かないでください。';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'operation' => ['type' => 'string', 'description' => '発生場所', 'enum' => ['chat', 'agent', 'unknown'], 'maxLength' => 20],
                'observed_issue' => ['type' => 'string', 'description' => '何がうまくいかなかったか。期待動作と実際の動作を簡潔に記録', 'maxLength' => 1000],
                'suspected_cause' => ['type' => 'string', 'description' => '推定される原因。分からなければ不明と書く', 'maxLength' => 1000],
            ],
            'required' => ['observed_issue', 'suspected_cause'],
        ];
    }

    public function permissionLevel(): string
    {
        return 'safe';
    }

    public function dangerous(): bool
    {
        return false;
    }

    public function execute(array $input, int $userId): array
    {
        $id = $this->feedback->create(
            $userId,
            (string)($input['operation'] ?? 'unknown'),
            (string)($input['observed_issue'] ?? ''),
            (string)($input['suspected_cause'] ?? '')
        );

        return ['recorded' => true, 'feedback_id' => $id];
    }
}

<?php

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Lab\Lab;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Exceptions\ApprovalMismatchException;
use Laravel\Ai\Promptable;
use Laravel\Ai\Tools\Request;

require dirname(__DIR__, 2).'/vendor/autoload.php';

final class ApprovalAgent implements Agent, Conversational, HasTools
{
    use Promptable, RemembersConversations;

    public function __construct(private readonly Tool $tool) {}

    public function instructions(): string
    {
        return 'Record a synthetic approval receipt when asked.';
    }

    public function tools(): iterable
    {
        return [$this->tool];
    }
}

final class AppendApprovalReceipt implements Approvable, Tool
{
    use InteractsWithApprovals;

    public function __construct(
        private readonly string $directory,
        private readonly string $request,
        private readonly ?string $operation,
    ) {}

    public function description(): string
    {
        return 'Append a receipt to the experiment ledger.';
    }

    public function handle(Request $request): string
    {
        DB::table('approval_attempts')->insert(['request' => $this->request, 'pid' => getmypid()]);
        $ledger = DB::table('approval_receipts');
        $receipt = ['request' => $this->request, 'pid' => getmypid(), 'operation' => $this->operation];

        if ($this->operation === null) {
            $id = $ledger->insertGetId($receipt);
        } else {
            // The application chooses the operation before asking the model to run the tool.
            $ledger->insertOrIgnore($receipt);
            $id = $ledger->where('operation', $this->operation)->value('id');
        }

        if ($this->request === 'first') {
            fwrite(STDERR, "First receipt committed.\n");
            $release = $this->directory.'/finish-first';
            $deadline = microtime(true) + 12;

            do {
                usleep(10_000);
                clearstatcache(true, $release);
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('The first approval was not released.');
                }
            } while (! is_file($release));
        }

        return 'Receipt '.$id.' recorded.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}

[, $directory, $request, $mode, $elapsedSeconds] = $argv;
$database = $directory.'/approval.sqlite';
$model = 'openai/gpt-oss-20b';

// Each process reads the same simulated clock unless the test advances a retry.
Carbon::setTestNow(Carbon::parse('2026-11-23T12:00:00Z')->addSeconds((int) $elapsedSeconds));

putenv('LAB_DATABASE='.$database);
putenv('LAB_STORAGE='.$directory.'/storage');
putenv('LAB_AI_URL=http://127.0.0.1:1');

$app = Lab::app();
$app['config']->set('cache.stores.file.lock_path', $directory.'/storage/framework/cache/data');

Http::preventStrayRequests();
Http::fake(['http://127.0.0.1:1/primary/chat/completions' => function (HttpRequest $incoming) use ($model) {
    $afterTool = $incoming['messages'][array_key_last($incoming['messages'])]['role'] === 'tool';

    return Http::response([
        'id' => 'synthetic-completion',
        'object' => 'chat.completion',
        'model' => $model,
        'choices' => [[
            'index' => 0,
            'message' => $afterTool ? ['role' => 'assistant', 'content' => 'Done.'] : [
                'role' => 'assistant',
                'content' => null,
                'tool_calls' => [[
                    'id' => 'call_receipt',
                    'type' => 'function',
                    'function' => ['name' => 'AppendApprovalReceipt', 'arguments' => '{}'],
                ]],
            ],
            'finish_reason' => $afterTool ? 'stop' : 'tool_calls',
        ]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
    ]);
}]);

$participant = (object) ['id' => 1];
$operation = in_array($mode, ['idempotent', 'locked-idempotent'], true) ? 'send-invoice-1042' : null;
$agent = new ApprovalAgent(new AppendApprovalReceipt($directory, $request, $operation));

if ($request === 'seed') {
    touch($database);
    $migration = require dirname(__DIR__, 2).'/vendor/laravel/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php';
    $migration->up();
    Schema::create('approval_receipts', function (Blueprint $table): void {
        $table->id();
        $table->string('request');
        $table->integer('pid');
        $table->string('operation')->nullable()->unique();
    });
    Schema::create('approval_attempts', function (Blueprint $table): void {
        $table->id();
        $table->string('request');
        $table->integer('pid');
    });

    $paused = $agent->forUser($participant)->prompt('Record a receipt.', provider: 'primary', model: $model);
    echo json_encode([
        'conversation' => $paused->conversationId,
        'calls' => $paused->pendingApprovals->pluck('id')->all(),
    ], JSON_THROW_ON_ERROR);

    exit;
}

[, , , , , $conversation, $call] = $argv;
$resume = fn () => $agent->continue($conversation, as: $participant)
    ->prompt(Decisions::from([$call => true]), provider: 'primary', model: $model);

try {
    $response = in_array($mode, ['locked', 'locked-idempotent'], true)
        ? Cache::lock('approval:'.$conversation, 30)->get($resume)
        : $resume();

    $outcome = $response === false ? 'busy' : 'completed';
} catch (ApprovalMismatchException) {
    $outcome = 'already answered';
}

echo json_encode($outcome, JSON_THROW_ON_ERROR);

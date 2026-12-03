<?php

namespace Lab\Tests;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

final class ApprovalResumeTest extends ExperimentTestCase
{
    #[DataProvider('approvalModes')]
    public function testConcurrentResumesOfTheSameApproval(
        string $mode,
        string $firstOutcome,
        string $secondOutcome,
        array $expectedRequests,
        int $secondAt = 0,
    ): void
    {
        $directory = self::logDirectory('approval-'.$mode.'-'.bin2hex(random_bytes(4)));
        $seed = self::runApproval($directory, 'seed', $mode);
        self::assertNotEmpty($seed['conversation']);
        self::assertSame(['call_receipt'], $seed['calls']);
        $approval = [$seed['conversation'], $seed['calls'][0]];

        $ledger = new PDO('sqlite:'.$directory.'/approval.sqlite');
        self::assertSame([], self::receipts($ledger), 'Pausing for approval does not run the tool.');
        $first = self::approvalProcess($directory, 'first', $mode, $approval);

        try {
            self::waitForFirstReceipt($first);
            self::assertSame(['first'], array_column(self::receipts($ledger), 'request'));

            self::assertSame($secondOutcome, self::runApproval($directory, 'second', $mode, $approval, $secondAt));
            self::assertTrue($first->isRunning(), 'The first process is still inside the tool.');
            $receipts = self::receipts($ledger);
            self::assertSame($expectedRequests, array_column($receipts, 'request'));
            $attempts = self::attempts($ledger);
            $expectedAttempts = $secondOutcome === 'busy' ? ['first'] : ['first', 'second'];
            self::assertSame($expectedAttempts, array_column($attempts, 'request'));
            self::assertCount(count($expectedAttempts), array_unique(array_column($attempts, 'pid')));

            touch($directory.'/finish-first');
            self::assertSame($firstOutcome, self::outcome($first));

            self::assertSame('already answered', self::runApproval($directory, 'retry', $mode, $approval, $secondAt));
            self::assertSame($receipts, self::receipts($ledger));
            self::assertSame($attempts, self::attempts($ledger));
            self::assertStoredReceipt($ledger, 'Receipt '.$receipts[array_key_last($receipts)]['id'].' recorded.');
        } finally {
            touch($directory.'/finish-first');
            $first->stop(0.2);
        }
    }

    public static function approvalModes(): iterable
    {
        yield 'unlocked control' => ['unlocked', 'already answered', 'completed', ['first', 'second']];
        yield 'one conversation lock' => ['locked', 'completed', 'busy', ['first'], 29];
        yield 'same lock after its lease expires' => ['locked', 'already answered', 'completed', ['first', 'second'], 30];
        yield 'expired lock with a stable operation key' => ['locked-idempotent', 'already answered', 'completed', ['first'], 30];
    }

    #[DataProvider('receiptModes')]
    public function testRetryAfterACommitAndProcessDeath(string $mode, array $expectedRequests, string $storedReceipt, int $retryAt = 0): void
    {
        $directory = self::logDirectory('approval-crash-'.$mode.'-'.bin2hex(random_bytes(4)));
        $seed = self::runApproval($directory, 'seed', $mode);
        $approval = [$seed['conversation'], $seed['calls'][0]];
        $ledger = new PDO('sqlite:'.$directory.'/approval.sqlite');
        $first = self::approvalProcess($directory, 'first', $mode, $approval);

        try {
            self::waitForFirstReceipt($first);
            self::assertSame(['first'], array_column(self::receipts($ledger), 'request'));
            $first->signal(SIGKILL);
            $first->wait();
            self::assertSame(SIGKILL, $first->getTermSignal());

            $pending = $ledger->query("SELECT status, steps FROM agent_conversation_messages WHERE role = 'assistant'")->fetch(PDO::FETCH_ASSOC);
            self::assertSame('paused', $pending['status']);
            self::assertArrayNotHasKey('result', json_decode($pending['steps'], true, flags: JSON_THROW_ON_ERROR)[0]['tool_calls'][0]);

            if ($retryAt > 0) {
                self::assertSame('busy', self::runApproval($directory, 'early-retry', $mode, $approval, $retryAt - 1));
                self::assertSame(['first'], array_column(self::attempts($ledger), 'request'));
            }

            self::assertSame('completed', self::runApproval($directory, 'retry', $mode, $approval, $retryAt));
            self::assertSame(['first', 'retry'], array_column(self::attempts($ledger), 'request'));
            self::assertSame($expectedRequests, array_column(self::receipts($ledger), 'request'));
            self::assertStoredReceipt($ledger, $storedReceipt);
        } finally {
            touch($directory.'/finish-first');
            $first->stop(0.2);
        }
    }

    public static function receiptModes(): iterable
    {
        yield 'no operation key' => ['unlocked', ['first', 'retry'], 'Receipt 2 recorded.'];
        yield 'stable operation key' => ['idempotent', ['first'], 'Receipt 1 recorded.'];
        yield 'lock and stable key after the lease expires' => ['locked-idempotent', ['first'], 'Receipt 1 recorded.', 30];
    }

    private static function waitForFirstReceipt(Process $first): void
    {
        $first->start();
        $entered = $first->waitUntil(fn (string $type, string $chunk): bool => $type === Process::ERR
            && str_contains($chunk, 'First receipt committed.'));
        self::assertTrue($entered, $first->getOutput().$first->getErrorOutput());
    }

    private static function approvalProcess(string $directory, string $request, string $mode, array $approval = [], int $elapsedSeconds = 0): Process
    {
        return new Process(
            [PHP_BINARY, __DIR__.'/fixtures/approval-resume.php', $directory, $request, $mode, (string) $elapsedSeconds, ...$approval],
            timeout: 18,
        );
    }

    private static function runApproval(string $directory, string $request, string $mode, array $approval = [], int $elapsedSeconds = 0): mixed
    {
        $process = self::approvalProcess($directory, $request, $mode, $approval, $elapsedSeconds);
        $process->start();

        return self::outcome($process);
    }

    private static function outcome(Process $process): mixed
    {
        self::assertSame(0, $process->wait(), $process->getOutput().$process->getErrorOutput());

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function receipts(PDO $ledger): array
    {
        return $ledger->query('SELECT id, request, pid FROM approval_receipts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function attempts(PDO $ledger): array
    {
        return $ledger->query('SELECT request, pid FROM approval_attempts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function assertStoredReceipt(PDO $ledger, string $receipt): void
    {
        $completed = $ledger->query("SELECT status, steps FROM agent_conversation_messages WHERE role = 'assistant'")->fetch(PDO::FETCH_ASSOC);
        self::assertSame('completed', $completed['status']);
        self::assertSame($receipt, json_decode($completed['steps'], true, flags: JSON_THROW_ON_ERROR)[0]['tool_calls'][0]['result']);
    }
}

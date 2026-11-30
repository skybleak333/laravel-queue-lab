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
    ): void
    {
        $directory = self::logDirectory('approval-'.$mode.'-'.bin2hex(random_bytes(4)));
        $seed = self::runApproval($directory, 'seed', $mode);
        self::assertNotEmpty($seed['conversation']);
        self::assertSame(['call_receipt'], $seed['calls']);
        $approval = [$seed['conversation'], $seed['calls'][0]];

        $ledger = new PDO('sqlite:'.$directory.'/approval.sqlite');
        self::assertSame([], self::receipts($ledger), 'Pausing for approval does not run the tool.');
        $first = self::approvalProcess($directory, 'first', $mode, ...$approval);

        try {
            self::waitForFirstReceipt($first);
            self::assertSame(['first'], array_column(self::receipts($ledger), 'request'));

            self::assertSame($secondOutcome, self::runApproval($directory, 'second', $mode, ...$approval));
            $receipts = self::receipts($ledger);
            self::assertSame($expectedRequests, array_column($receipts, 'request'));
            self::assertCount(count($expectedRequests), array_unique(array_column($receipts, 'pid')));

            touch($directory.'/finish-first');
            self::assertSame($firstOutcome, self::outcome($first));

            self::assertSame('already answered', self::runApproval($directory, 'retry', $mode, ...$approval));
            self::assertSame($receipts, self::receipts($ledger));
        } finally {
            touch($directory.'/finish-first');
            $first->stop(0.2);
        }
    }

    public static function approvalModes(): iterable
    {
        yield 'unlocked control' => ['unlocked', 'already answered', 'completed', ['first', 'second']];
        yield 'one conversation lock' => ['locked', 'completed', 'busy', ['first']];
    }

    #[DataProvider('receiptModes')]
    public function testRetryAfterACommitAndProcessDeath(string $mode, array $expectedRequests, string $storedReceipt): void
    {
        $directory = self::logDirectory('approval-crash-'.$mode.'-'.bin2hex(random_bytes(4)));
        $seed = self::runApproval($directory, 'seed', $mode);
        $approval = [$seed['conversation'], $seed['calls'][0]];
        $ledger = new PDO('sqlite:'.$directory.'/approval.sqlite');
        $first = self::approvalProcess($directory, 'first', $mode, ...$approval);

        try {
            self::waitForFirstReceipt($first);
            self::assertSame(['first'], array_column(self::receipts($ledger), 'request'));
            $first->signal(SIGKILL);
            $first->wait();
            self::assertSame(SIGKILL, $first->getTermSignal());

            $pending = $ledger->query("SELECT status, steps FROM agent_conversation_messages WHERE role = 'assistant'")->fetch(PDO::FETCH_ASSOC);
            self::assertSame('paused', $pending['status']);
            self::assertArrayNotHasKey('result', json_decode($pending['steps'], true, flags: JSON_THROW_ON_ERROR)[0]['tool_calls'][0]);

            self::assertSame('completed', self::runApproval($directory, 'retry', $mode, ...$approval));
            self::assertSame($expectedRequests, array_column(self::receipts($ledger), 'request'));

            $completed = $ledger->query("SELECT status, steps FROM agent_conversation_messages WHERE role = 'assistant'")->fetch(PDO::FETCH_ASSOC);
            self::assertSame('completed', $completed['status']);
            self::assertSame($storedReceipt, json_decode($completed['steps'], true, flags: JSON_THROW_ON_ERROR)[0]['tool_calls'][0]['result']);
        } finally {
            touch($directory.'/finish-first');
            $first->stop(0.2);
        }
    }

    public static function receiptModes(): iterable
    {
        yield 'no operation key' => ['unlocked', ['first', 'retry'], 'Receipt 2 recorded.'];
        yield 'stable operation key' => ['idempotent', ['first'], 'Receipt 1 recorded.'];
    }

    private static function waitForFirstReceipt(Process $first): void
    {
        $first->start();
        $entered = $first->waitUntil(fn (string $type, string $chunk): bool => $type === Process::ERR
            && str_contains($chunk, 'First receipt committed.'));
        self::assertTrue($entered, $first->getOutput().$first->getErrorOutput());
    }

    private static function approvalProcess(string $directory, string $request, string $mode, string ...$approval): Process
    {
        return new Process(
            [PHP_BINARY, __DIR__.'/fixtures/approval-resume.php', $directory, $request, $mode, ...$approval],
            timeout: 18,
        );
    }

    private static function runApproval(string $directory, string $request, string $mode, string ...$approval): mixed
    {
        $process = self::approvalProcess($directory, $request, $mode, ...$approval);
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
        return $ledger->query('SELECT request, pid FROM approval_receipts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }
}

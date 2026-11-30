<?php

namespace Lab\Tests;

use Fedoseev\Hindsight\Hindsight;
use Illuminate\Support\Str;
use Lab\EventLog;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class MemoryRetainRetryTest extends ExperimentTestCase
{
    private const DOCUMENT = 'shipment-log';

    private const LINE = 'Container CB-403 is staged in dock D7.';

    /** @return array<string, array{bool, bool, int}> */
    public static function interruptions(): array
    {
        return [
            'truncated reply with the same operation ID' => [false, false, 1],
            'truncated reply without an operation ID' => [false, true, 2],
            'SIGKILL before the reply with the same operation ID' => [true, false, 1],
        ];
    }

    #[DataProvider('interruptions')]
    public function testWorkerRetriesAMemoryAppendAfterHindsightAcceptsIt(bool $killWorker, bool $omitOperationId, int $expectedAppends): void
    {
        $upstream = $this->hindsightUpstream();
        $bank = 'queue-lab-retry-'.bin2hex(random_bytes(8));
        $dir = self::logDirectory($bank);
        $database = self::sqliteQueue($dir);
        $queue = new PDO('sqlite:'.$database);
        $hindsight = new Hindsight($upstream, timeout: 5);
        self::createLogBank($hindsight, $bank);

        $relayLog = $dir.'/retain-relay.jsonl';
        $release = $dir.'/release-receipt';
        [$relay, $relayUrl] = self::serveFixture('tests/fixtures/hindsight-relay.php', $dir.'/relay.out', [
            'LAB_HINDSIGHT_UPSTREAM' => $upstream,
            'LAB_HINDSIGHT_BANK' => $bank,
            'LAB_HINDSIGHT_RELAY_LOG' => $relayLog,
            'LAB_HINDSIGHT_OMIT_OPERATION_ID' => $omitOperationId ? '1' : '0',
            'LAB_HINDSIGHT_RELEASE_RECEIPT' => $killWorker ? $release : '',
            'LAB_HINDSIGHT_KEEP_RECEIPTS' => '0',
        ]);
        $retryAfter = 3;
        $env = [
            'LAB_DATABASE' => $database,
            'LAB_HINDSIGHT_RELAY' => $relayUrl,
            'LAB_DATABASE_RETRY_AFTER' => (string) $retryAfter,
        ];
        $worker = ['artisan', 'queue:work', 'database', '--queue=memory', '--once'];
        $firstWorker = null;

        try {
            self::lab(['retain-memory', 'memory', $bank, self::DOCUMENT, self::LINE], $dir.'/dispatch.jsonl', $env);
            $initial = $queue->query('SELECT id, payload FROM jobs')->fetch(PDO::FETCH_ASSOC);
            $this->assertIsArray($initial);

            if ($killWorker) {
                $firstWorker = self::start($worker, $dir.'/first-worker.jsonl', $dir.'/first-worker.out', $env);
                $deadline = microtime(true) + 8;
                while (! is_file($relayLog)) {
                    if (! proc_get_status($firstWorker)['running'] || microtime(true) >= $deadline) {
                        throw new RuntimeException("Hindsight did not accept the first request, see {$dir}/relay.out");
                    }
                    usleep(20_000);
                    clearstatcache(true, $relayLog);
                }

                $reserved = $queue->query('SELECT id, attempts, reserved_at FROM jobs')->fetch(PDO::FETCH_ASSOC);
                $this->assertIsArray($reserved);
                $this->assertSame($initial['id'], $reserved['id']);
                $this->assertSame(1, $reserved['attempts']);
                $this->assertGreaterThan(0, $reserved['reserved_at']);
                $this->assertTrue(proc_get_status($firstWorker)['running']);
                $this->assertTrue(proc_terminate($firstWorker, SIGKILL));
                $deadline = microtime(true) + 2;
                while (($state = proc_get_status($firstWorker))['running'] && microtime(true) < $deadline) {
                    usleep(20_000);
                }
                $this->assertTrue($state['signaled']);
                $this->assertSame(SIGKILL, $state['termsig']);
                proc_close($firstWorker);
                $firstWorker = null;
                touch($release);
                $this->assertSame($reserved, $queue->query('SELECT id, attempts, reserved_at FROM jobs')->fetch(PDO::FETCH_ASSOC));
                $this->assertSame([], self::events(EventLog::read($dir.'/first-worker.jsonl'), 'process.exit'));

                while (time() < $reserved['reserved_at'] + $retryAfter) {
                    usleep(20_000);
                }
            } else {
                self::lab($worker, $dir.'/first-worker.jsonl', $env);
            }
            $this->assertSame(
                [['payload' => $initial['payload'], 'attempts' => 1]],
                $queue->query('SELECT payload, attempts FROM jobs')->fetchAll(PDO::FETCH_ASSOC),
            );

            $first = EventLog::read($relayLog);
            $this->assertCount(1, $first);
            $this->assertTrue($first[0]['receipt_lost']);
            $this->assertIsString($first[0]['accepted_id']);
            $hindsight->waitForOperation($bank, $first[0]['accepted_id'], timeout: 25);
            $this->assertSame(self::LINE, $hindsight->getDocument($bank, self::DOCUMENT)['original_text']);

            self::lab($worker, $dir.'/retry-worker.jsonl', $env);
            $retryLog = EventLog::read($dir.'/retry-worker.jsonl');
            $firstAttempt = self::events(EventLog::read($dir.'/first-worker.jsonl'), 'memory.attempt');
            $retryAttempt = self::events($retryLog, 'memory.attempt');
            $this->assertSame([1], array_column($firstAttempt, 'attempt'));
            $this->assertSame([2], array_column($retryAttempt, 'attempt'));
            $this->assertNotSame($firstAttempt[0]['pid'], $retryAttempt[0]['pid']);
            if ($killWorker) {
                $this->assertSame((string) $initial['id'], $firstAttempt[0]['job_id']);
                $this->assertSame((string) $initial['id'], $retryAttempt[0]['job_id']);
            }
            $requests = EventLog::read($relayLog);
            $this->assertSame([true, false], array_column($requests, 'receipt_lost'));
            $workerId = $first[0]['worker_id'];
            $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $workerId);
            $this->assertSame([$workerId, $workerId], array_column($requests, 'worker_id'));
            $expectedId = $omitOperationId ? null : $workerId;
            $this->assertSame([$expectedId, $expectedId], array_column($requests, 'forwarded_id'));
            $this->assertIsString($requests[1]['accepted_id']);
            $this->assertStoredAppends($hindsight, $bank, $requests, $expectedAppends);
            $this->assertSame(0, (int) $queue->query('SELECT COUNT(*) FROM jobs')->fetchColumn());
            $this->assertSame([], self::events($retryLog, 'exception'));

            $label = $killWorker ? 'SIGKILL' : ($omitOperationId ? 'ID omitted' : 'same ID');
            fwrite(STDERR, "\nmemory-retain ({$label}): 2 HTTP requests, {$expectedAppends} completed retain(s), {$expectedAppends} stored line(s).\n");
        } finally {
            if ($firstWorker !== null) {
                proc_terminate($firstWorker, SIGKILL);
                proc_close($firstWorker);
            }
            proc_terminate($relay);
            proc_close($relay);
        }
    }

    /** @return array<string, array{bool, int}> */
    public static function duplicateDispatches(): array
    {
        return [
            'fresh UUID for each job' => [false, 2],
            'one stored event UUID for both jobs' => [true, 1],
        ];
    }

    #[DataProvider('duplicateDispatches')]
    public function testTwoIndependentJobsCanShareOneRetainOperation(bool $shareOperationId, int $expectedAppends): void
    {
        $upstream = $this->hindsightUpstream();
        $bank = 'queue-lab-duplicate-'.bin2hex(random_bytes(8));
        $dir = self::logDirectory($bank);
        $database = self::sqliteQueue($dir);
        $queue = new PDO('sqlite:'.$database);
        $hindsight = new Hindsight($upstream, timeout: 5);
        self::createLogBank($hindsight, $bank);

        $relayLog = $dir.'/retain-relay.jsonl';
        [$relay, $relayUrl] = self::serveFixture('tests/fixtures/hindsight-relay.php', $dir.'/relay.out', [
            'LAB_HINDSIGHT_UPSTREAM' => $upstream,
            'LAB_HINDSIGHT_BANK' => $bank,
            'LAB_HINDSIGHT_RELAY_LOG' => $relayLog,
            'LAB_HINDSIGHT_OMIT_OPERATION_ID' => '0',
            'LAB_HINDSIGHT_KEEP_RECEIPTS' => '1',
        ]);
        $env = ['LAB_DATABASE' => $database, 'LAB_HINDSIGHT_RELAY' => $relayUrl];
        $dispatch = ['retain-memory', 'memory', $bank, self::DOCUMENT, self::LINE];
        $operationId = $shareOperationId ? (string) Str::uuid() : null;
        if ($operationId !== null) {
            $dispatch[] = $operationId;
        }

        try {
            self::lab($dispatch, $dir.'/first-dispatch.jsonl', $env);
            self::lab($dispatch, $dir.'/second-dispatch.jsonl', $env);
            $jobs = $queue->query('SELECT id FROM jobs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
            $this->assertCount(2, $jobs);
            $this->assertNotSame($jobs[0], $jobs[1]);

            $pids = [];
            foreach ($jobs as $jobId) {
                $log = $dir.'/worker-'.$jobId.'.jsonl';
                self::lab(['artisan', 'queue:work', 'database', '--queue=memory', '--once'], $log, $env);
                $events = EventLog::read($log);
                $attempts = self::events($events, 'memory.attempt');
                $this->assertSame([(string) $jobId], array_column($attempts, 'job_id'));
                $this->assertSame([1], array_column($attempts, 'attempt'));
                $this->assertSame([], self::events($events, 'exception'));
                $pids[] = $attempts[0]['pid'];
            }
            $this->assertNotSame($pids[0], $pids[1]);

            $requests = EventLog::read($relayLog);
            $this->assertSame([false, false], array_column($requests, 'receipt_lost'));
            $ids = array_column($requests, 'forwarded_id');
            $this->assertCount($expectedAppends, array_unique($ids));
            $this->assertSame(array_column($requests, 'worker_id'), $ids);
            if ($operationId !== null) {
                $this->assertSame([$operationId, $operationId], $ids);
            }
            $this->assertStoredAppends($hindsight, $bank, $requests, $expectedAppends);
            $this->assertSame(0, (int) $queue->query('SELECT COUNT(*) FROM jobs')->fetchColumn());

            $label = $operationId === null ? 'fresh IDs' : 'shared event ID';
            fwrite(STDERR, "\nduplicate-dispatch ({$label}): 2 jobs, 2 HTTP requests, {$expectedAppends} completed retain(s), {$expectedAppends} stored line(s).\n");
        } finally {
            proc_terminate($relay);
            proc_close($relay);
        }
    }

    private function hindsightUpstream(): string
    {
        $upstream = getenv('LAB_HINDSIGHT_UPSTREAM');
        if ($upstream === false || $upstream === '') {
            $this->markTestSkipped('Set LAB_HINDSIGHT_UPSTREAM to a disposable local Hindsight 1.3 server.');
        }
        $this->assertMatchesRegularExpression('~^http://127\.0\.0\.1:[1-9][0-9]{0,4}$~D', $upstream);

        return $upstream;
    }

    private static function createLogBank(Hindsight $hindsight, string $bank): void
    {
        $hindsight->createBank($bank);
        $hindsight->updateBankConfig($bank, [
            'retain_extraction_mode' => 'verbatim',
            'store_document_text' => true,
            'enable_observations' => false,
        ]);
    }

    /** @param list<array<string, mixed>> $requests */
    private function assertStoredAppends(Hindsight $hindsight, string $bank, array $requests, int $expectedAppends): void
    {
        $acceptedIds = array_unique(array_column($requests, 'accepted_id'));
        $this->assertCount($expectedAppends, $acceptedIds);
        foreach ($acceptedIds as $operationId) {
            $this->assertIsString($operationId);
            $hindsight->waitForOperation($bank, $operationId, timeout: 25);
        }
        $operations = $hindsight->listOperations($bank, status: 'completed')['operations'];
        $batches = array_filter($operations, static fn (array $operation): bool => $operation['operation_type'] === 'batch_retain');
        $this->assertEqualsCanonicalizing($acceptedIds, array_column($batches, 'operation_id'));
        $this->assertSame(
            implode("\n", array_fill(0, $expectedAppends, self::LINE)),
            $hindsight->getDocument($bank, self::DOCUMENT)['original_text'],
        );
    }
}

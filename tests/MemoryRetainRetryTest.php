<?php

namespace Lab\Tests;

use Fedoseev\Hindsight\Hindsight;
use Lab\EventLog;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

final class MemoryRetainRetryTest extends ExperimentTestCase
{
    private const DOCUMENT = 'shipment-log';

    private const LINE = 'Container CB-403 is staged in dock D7.';

    /** @return array<string, array{bool, int}> */
    public static function operationIds(): array
    {
        return [
            'same operation ID' => [false, 1],
            'no operation ID' => [true, 2],
        ];
    }

    #[DataProvider('operationIds')]
    public function testWorkerRetriesAMemoryAppendAfterHindsightAcceptsIt(bool $omitOperationId, int $expectedAppends): void
    {
        $upstream = getenv('LAB_HINDSIGHT_UPSTREAM');
        if ($upstream === false || $upstream === '') {
            $this->markTestSkipped('Set LAB_HINDSIGHT_UPSTREAM to a disposable local Hindsight 1.3 server.');
        }
        $this->assertMatchesRegularExpression('~^http://127\.0\.0\.1:[1-9][0-9]{0,4}$~D', $upstream);

        $bank = 'queue-lab-retry-'.bin2hex(random_bytes(8));
        $dir = self::logDirectory($bank);
        $database = self::sqliteQueue($dir);
        $queue = new PDO('sqlite:'.$database);
        $hindsight = new Hindsight($upstream, timeout: 5);
        $hindsight->createBank($bank);
        $hindsight->updateBankConfig($bank, [
            'retain_extraction_mode' => 'verbatim',
            'store_document_text' => true,
            'enable_observations' => false,
        ]);

        $relayLog = $dir.'/retain-relay.jsonl';
        [$relay, $relayUrl] = self::serveFixture('tests/fixtures/hindsight-relay.php', $dir.'/relay.out', [
            'LAB_HINDSIGHT_UPSTREAM' => $upstream,
            'LAB_HINDSIGHT_BANK' => $bank,
            'LAB_HINDSIGHT_RELAY_LOG' => $relayLog,
            'LAB_HINDSIGHT_OMIT_OPERATION_ID' => $omitOperationId ? '1' : '0',
        ]);
        $env = ['LAB_DATABASE' => $database, 'LAB_HINDSIGHT_RELAY' => $relayUrl];
        $worker = ['artisan', 'queue:work', 'database', '--queue=memory', '--once'];

        try {
            self::lab(['retain-memory', 'memory', $bank, self::DOCUMENT, self::LINE], $dir.'/dispatch.jsonl', $env);
            $payload = $queue->query('SELECT payload FROM jobs')->fetchColumn();
            $this->assertIsString($payload);

            self::lab($worker, $dir.'/first-worker.jsonl', $env);
            $this->assertSame(
                [['payload' => $payload, 'attempts' => 1]],
                $queue->query('SELECT payload, attempts FROM jobs')->fetchAll(PDO::FETCH_ASSOC),
            );

            $first = EventLog::read($relayLog);
            $this->assertCount(1, $first);
            $this->assertTrue($first[0]['receipt_lost']);
            $this->assertIsString($first[0]['accepted_id']);
            $hindsight->waitForOperation($bank, $first[0]['accepted_id'], timeout: 25);
            $this->assertSame(self::LINE, $hindsight->getDocument($bank, self::DOCUMENT)['original_text']);

            self::lab($worker, $dir.'/retry-worker.jsonl', $env);
            $requests = EventLog::read($relayLog);
            $this->assertSame([true, false], array_column($requests, 'receipt_lost'));
            $workerId = $first[0]['worker_id'];
            $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $workerId);
            $this->assertSame([$workerId, $workerId], array_column($requests, 'worker_id'));
            $expectedId = $omitOperationId ? null : $workerId;
            $this->assertSame([$expectedId, $expectedId], array_column($requests, 'forwarded_id'));
            $this->assertIsString($requests[1]['accepted_id']);
            $acceptedIds = array_unique(array_column($requests, 'accepted_id'));
            $this->assertCount($expectedAppends, $acceptedIds);
            $hindsight->waitForOperation($bank, $requests[1]['accepted_id'], timeout: 25);

            $operations = $hindsight->listOperations($bank, status: 'completed')['operations'];
            $batches = array_filter($operations, static fn (array $operation): bool => $operation['operation_type'] === 'batch_retain');
            $this->assertEqualsCanonicalizing($acceptedIds, array_column($batches, 'operation_id'));
            $this->assertSame(
                implode("\n", array_fill(0, $expectedAppends, self::LINE)),
                $hindsight->getDocument($bank, self::DOCUMENT)['original_text'],
            );
            $this->assertSame(0, (int) $queue->query('SELECT COUNT(*) FROM jobs')->fetchColumn());
            $this->assertSame([], self::events(EventLog::read($dir.'/retry-worker.jsonl'), 'exception'));

            $label = $omitOperationId ? 'ID omitted' : 'same ID';
            fwrite(STDERR, "\nmemory-retain ({$label}): 2 HTTP requests, {$expectedAppends} completed retain(s), {$expectedAppends} stored line(s).\n");
        } finally {
            proc_terminate($relay);
            proc_close($relay);
        }
    }
}

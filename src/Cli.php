<?php

namespace Lab;

use Fedoseev\Hindsight\Hindsight;
use Fedoseev\Hindsight\Laravel\Jobs\RetainMemory;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Throwable;

/**
 * bin/lab push <queue> <job>...   push jobs, job = name[:seconds], e.g. A:150 B C
 * bin/lab size <queue>            print the number of ready messages
 * bin/lab artisan <command> ...   run an Artisan command, e.g. artisan queue:work rabbitmq --queue=q
 * bin/lab debounce <seconds> <ms> dispatch DebouncedJob to the database queue every <ms> ms
 * bin/lab max-exceptions <queue>  dispatch MaxExceptionsJob "timeout" and "throw" to the database queue
 * bin/lab agent-failover <queue> [invoice-id]  use the invoice outbox when an ID is supplied
 * bin/lab deliver-invoice <queue> <invoice-id>  dispatch the outbox delivery job
 * bin/lab retain-memory <queue> <bank-id> <document-id> <line> [operation-id]  dispatch an async memory append
 */
final class Cli
{
    /**
     * @param  list<string>  $argv
     */
    public static function run(array $argv): int
    {
        $app = Lab::app();

        if (($argv[1] ?? '') === 'debounce') {
            $end = microtime(true) + (float) ($argv[2] ?? 60);
            $interval = (int) ($argv[3] ?? 500);

            while (microtime(true) < $end) {
                // The pending dispatch takes the debounce lock and sets the delay when it is
                // destroyed, so it is unset before the delay is read.
                $pending = DebouncedJob::dispatch(microtime(true))->onConnection('database')->onQueue('debounce');
                $job = $pending->getJob();
                unset($pending);

                EventLog::write('debounce.dispatch', ['dispatched_at' => $job->dispatchedAt, 'forced' => $job->delay === 0]);

                usleep($interval * 1000);
            }

            return 0;
        }

        if (($argv[1] ?? '') === 'agent-failover') {
            $invoiceId = $argv[3] ?? null;
            if ($invoiceId !== null && trim($invoiceId) === '') {
                fwrite(STDERR, "Provide a non-empty invoice ID.\n");

                return 2;
            }
            AgentJob::dispatch($invoiceId)->onConnection('database')->onQueue($argv[2] ?? 'default');

            return 0;
        }

        if (($argv[1] ?? '') === 'deliver-invoice') {
            if (trim($argv[2] ?? '') === '' || trim($argv[3] ?? '') === '') {
                fwrite(STDERR, "Provide a queue and an invoice ID.\n");

                return 2;
            }
            DeliverInvoiceEmail::dispatch($argv[3])->onConnection('database')->onQueue($argv[2]);

            return 0;
        }

        if (($argv[1] ?? '') === 'retain-memory') {
            if (! in_array(count($argv), [6, 7], true) || in_array('', array_map('trim', array_slice($argv, 2)), true)
                || ! $app->bound(Hindsight::class)) {
                fwrite(STDERR, "Provide a queue, bank ID, document ID, line and LAB_HINDSIGHT_RELAY.\n");

                return 2;
            }

            $pending = RetainMemory::dispatch($argv[3], $argv[5], documentId: $argv[4], updateMode: 'append')
                ->onConnection('database')
                ->onQueue($argv[2]);
            if (isset($argv[6])) {
                $pending->getJob()->operationId = $argv[6];
            }

            return 0;
        }

        if (($argv[1] ?? '') === 'max-exceptions') {
            foreach (['timeout', 'throw'] as $mode) {
                MaxExceptionsJob::dispatch($mode, $mode)->onConnection('database')->onQueue($argv[2] ?? 'default');
            }

            return 0;
        }

        switch ($argv[1] ?? '') {
            case 'push':
                $queue = $app['queue']->connection('rabbitmq');

                foreach (array_slice($argv, 3) as $spec) {
                    [$name, $seconds] = array_pad(explode(':', $spec, 2), 2, '0');

                    $queue->push(new SlowJob($name, (int) $seconds), '', $argv[2]);
                }

                return 0;

            case 'size':
                echo $app['queue']->connection('rabbitmq')->size($argv[2]), PHP_EOL;

                return 0;

            case 'artisan':
                $kernel = $app->make(Kernel::class);
                $input = new ArgvInput(array_merge(['artisan'], array_slice($argv, 2)));
                $output = new ConsoleOutput;

                try {
                    $status = $kernel->handle($input, $output);
                } catch (Throwable $e) {
                    // Testbench's console kernel rethrows what a command throws. The kernel of a
                    // Laravel application reports it, prints it and returns 1, and so does the lab.
                    $handler = $app->make(ExceptionHandler::class);
                    $handler->report($e);
                    $handler->renderForConsole($output, $e);
                    $status = 1;
                }

                EventLog::write('process.exit', ['status' => $status]);
                $kernel->terminate($input, $status);

                return $status;

            default:
                fwrite(STDERR, "usage: bin/lab push <queue> <job>... | size <queue> | artisan <command> ... | debounce <seconds> <ms> | max-exceptions <queue> | agent-failover <queue> [invoice-id] | deliver-invoice <queue> <invoice-id> | retain-memory <queue> <bank-id> <document-id> <line> [operation-id]\n");

                return 2;
        }
    }
}

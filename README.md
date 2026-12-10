# laravel-queue-lab

[![experiments](https://github.com/skybleak333/laravel-queue-lab/actions/workflows/experiments.yml/badge.svg)](https://github.com/skybleak333/laravel-queue-lab/actions/workflows/experiments.yml)

Reproducible experiments with Laravel workers and AI agents. The PHPUnit tests run real Laravel processes, record what they do and check the result so you can reproduce it on your own versions. CI reruns them every week.

What the experiments found, with `queue:work` and `rabbitmq:consume` from [vyuldashev/laravel-queue-rabbitmq](https://github.com/vyuldashev/laravel-queue-rabbitmq):

- **[A job outlives RabbitMQ's acknowledgement timeout.](#experiment-1-a-job-that-outlives-rabbitmqs-acknowledgement-timeout)** The workers don't hang: they exit with code 0, and the job runs twice. With `rabbitmq:consume` and the default prefetch, the jobs already in the client buffer run twice too.
- **[The broker stops answering.](#experiment-2-a-broker-that-stops-answering)** With the default timeouts, `queue:work` waits until the broker is back, even with heartbeats on, and `--timeout` doesn't help. `rabbitmq:consume` doesn't notice at all.
- **[A worker is paused or the app is in maintenance mode.](#experiment-3-a-worker-that-is-paused-or-in-maintenance-mode)** `rabbitmq:consume` ignores SIGTERM and `queue:restart` until the pause ends, then runs one more job before it stops. While it is paused, it holds messages that other workers can't take, and it ignores `queue:pause`. `queue:work` stops at once on SIGTERM and within `--sleep` on `queue:restart`.

And two about Laravel's own queue, on the database driver:

- **[Debounce with `maxWait` under steady dispatches.](#experiment-4-debounce-with-maxwait-under-steady-dispatches)** On Laravel 13.37 the job that `maxWait` forces to run is discarded as superseded when the next dispatch comes first. With a dispatch every 0.5 s and `maxWait: 6`, the job didn't run once in 60 s.
- **[`maxExceptions` with a timeout, when the worker isn't killed.](#experiment-5-maxexceptions-and-a-timeout-without-killing-the-worker)** With `Worker::$killOnTimeout = false`, one timeout counts as two exceptions: a job with `maxExceptions = 2` fails after its first timeout.

Seven more cover side effects and resource lifetime in AI workloads:

- **[An agent's tool after a provider failover.](#experiment-6-an-agents-tool-after-a-provider-failover)** With the Laravel AI SDK 1.4.0, an agent that has run a tool and then gets a 429 from its primary provider starts over on the backup, and the tool runs a second time. The job succeeds, so the queue shows nothing.
- **[An invoice outbox through a worker crash and failover.](#experiment-7-an-invoice-outbox-through-a-worker-crash-and-failover)** The first worker queues an invoice email and is killed before acknowledging its job. Another worker retries the same job and the AI SDK switches providers. Three tool calls leave one durable email intent in SQLite.
- **[An invoice email after a lost provider response.](#experiment-8-an-invoice-email-after-a-lost-provider-response)** The email provider accepts the request and closes the connection early. Two HTTP requests with the same idempotency key recover one provider receipt.
- **[An agent memory append after a lost Hindsight response.](#experiment-9-an-agent-memory-append-after-a-lost-hindsight-response)** Hindsight stores the line once when Laravel resends the same operation ID, including after the first worker is killed. The control with the ID omitted stores it twice.
- **[Two jobs for one memory event.](#experiment-10-two-jobs-for-one-memory-event)** Two independently dispatched jobs finish on their first attempts. A stored event UUID makes both requests resolve to one retain operation.
- **[Two requests for one tool approval.](#experiment-11-two-requests-for-one-tool-approval)** Concurrent Laravel AI resumes execute the same approved tool twice. A shared conversation lock prevents overlap, and a stored operation key lets a retry recover the existing receipt after a process dies.
- **[A long-lived uploader keeps request history.](#experiment-12-a-long-lived-uploader-keeps-request-history)** With 64 file descriptors available, hindsight-php 0.19.1 runs out before 100 uploads finish. Version 0.19.2 finishes all 100 and closes its input files even while the HTTP history stays in memory.

## Experiment 1: a job that outlives RabbitMQ's acknowledgement timeout

RabbitMQ closes a channel with `PRECONDITION_FAILED` (406) when a delivery stays unacknowledged for longer than [`consumer_timeout`](https://www.rabbitmq.com/docs/consumers#acknowledgement-timeout), 30 minutes by default. What do `php artisan queue:work` and `php artisan rabbitmq:consume` from [vyuldashev/laravel-queue-rabbitmq](https://github.com/vyuldashev/laravel-queue-rabbitmq) do when a job runs longer than that?

[Issue #664](https://github.com/vyuldashev/laravel-queue-rabbitmq/issues/664) in the package reports that the worker stays alive and stops consuming. On the versions below the worker exits instead, and some jobs run twice.

### Setup

- RabbitMQ 3.13.3 with `consumer_timeout = 60000` ([`rabbitmq/ack-timeout.conf`](rabbitmq/ack-timeout.conf)). The broker checks the timeout about once a minute, so it closes the channel 60–120 s after the delivery.
- One queue per scenario: job A, which sleeps 150 s on its first delivery, then quick jobs B and C.
- Workers run with `--timeout=600`, so Laravel's own job timeout stays out of the way, and `--max-time=420`, so a worker that hangs shows up as a long run.
- After a worker exits, `queue:work --stop-when-empty` drains its queue and records which messages were delivered again.

### Result

| Scenario | What happens after A finishes | Exit code | Delivered again |
|---|---|---|---|
| `queue:work` | The next `pop()` gets the 406 and the one after it `Lost connection: Channel connection is closed.` The worker stops with reason `LostConnection` 4 s later | 0 | A |
| `rabbitmq:consume` | B and C, already in the client buffer, run on the closed channel. Then the 406 arrives from `wait()`, the consume loop ends and the process exits without `WorkerStopping` | 0 | A, B and C |
| `rabbitmq:consume --prefetch-count=1` | The 406 arrives from `wait()` and the process exits | 0 | A |

<img src="docs/ack-timeout.png" alt="Timeline of one run: job A finishes after the broker has closed the channel, then the workers exit and the jobs are delivered again" width="480">

Nothing hangs. The cost is duplicate work: the ack sent when A finishes goes to a channel the broker has already closed, so A runs again. With the default prefetch, B and C run twice as well.

### Why

- On a `basic.consume` channel the broker returns the unacknowledged messages to the queue as soon as the timeout fires, while the client is still running A ([`rabbit_channel.erl`](https://github.com/rabbitmq/rabbitmq-server/blob/v3.13.3/deps/rabbit/src/rabbit_channel.erl), `handle_exception` and `notify_queues`). With `basic_get`, which `queue:work` uses, the message goes back once the client answers the channel close.
- The client learns about the closed channel only on its next read. php-amqplib then marks the channel closed and clears its consumer callbacks, which ends the `rabbitmq:consume` loop. `queue:work` keeps the closed channel object: the next `basic_get` fails with `Channel connection is closed`, the package reports it as `Lost connection: …`, and Laravel stops the worker.

### What helps

- Keep `consumer_timeout` above your longest job. Since RabbitMQ 3.12 it can be set per queue with the `x-consumer-timeout` argument or the `consumer-timeout` policy.
- Make long jobs idempotent, or split them.
- Use a low `--prefetch-count` for `rabbitmq:consume` workers that run long jobs.
- Both commands exit with code 0 here. supervisord with its default `autorestart=unexpected` doesn't restart such a process; `autorestart=true`, as in the [Laravel docs](https://laravel.com/docs/queues#supervisor-configuration), does.

### Limits

- Classic queues on RabbitMQ 3.13. Starting with RabbitMQ 4.3 the delivery acknowledgement timeout applies to quorum queues only.
- Until [PR #680](https://github.com/vyuldashev/laravel-queue-rabbitmq/pull/680) is released, the package is installed from its branch: with v15.0.2, `rabbitmq:consume` doesn't process jobs on Laravel 13.31+ ([#671](https://github.com/vyuldashev/laravel-queue-rabbitmq/issues/671)).
- Last checked with PHP 8.4, Laravel 13.37, php-amqplib 3.7.5. The same behavior was seen with package versions v14.1.0, v14.4.0 and v14.5.3 on Laravel 11.

## Experiment 2: a broker that stops answering

AMQP heartbeats exist so that a client notices a broker that has gone silent. What do `queue:work` and `rabbitmq:consume` do when RabbitMQ stops answering but the TCP connection stays up? [Issue #673](https://github.com/vyuldashev/laravel-queue-rabbitmq/issues/673) in the package explains why `rabbitmq:consume` doesn't notice.

### Setup

- `docker compose pause` freezes the broker processes for 100 s. TCP stays up: Docker's port forwarding and the kernel keep accepting what the client sends, but nothing comes back. A client sees the same when a broker process hangs on a host that still accepts TCP, or behind a TCP proxy. A suspended VM or a network that drops packets is a different case, see the limits below.
- Every worker connects with `heartbeat => 15`. The other connection options keep the defaults that the package takes from php-amqplib: read and write timeouts of 3 s, `connection_timeout` of 3 s, `channel_rpc_timeout` of 0. The package's own default for the heartbeat is 0, which turns it off.
- Three scenarios set `channel_rpc_timeout` to 10 s. php-amqplib doesn't accept an RPC timeout above the read and write timeout, so these scenarios raise those to 10 s as well. One of them also turns the heartbeat off.
- Each worker has its own queue with one quick job, so it is idle when the broker freezes. Workers run with `--sleep=3 --timeout=60`, the Laravel defaults. A worker without its own `--max-time` gets `--max-time=600` as a safety net.

### Result

Times are seconds after the broker froze. After the broker is back, the test watches the workers for 20 s more.

| Scenario | While the broker is frozen | After it is back |
|---|---|---|
| `queue:work` | Waits. Nothing is reported. | `Lost connection: Missed server heartbeat` at once. Stops with `LostConnection` 4 s later, exit code 0 |
| `queue:work --max-time=60` | The same: `--max-time` doesn't fire | The same |
| `queue:work`, `channel_rpc_timeout` 10 s | `AMQPTimeoutException` at 10 s and 24 s, `Lost connection: Missed server heartbeat` at 38 s. Stops with `LostConnection` at 42 s, exit code 0 | — |
| `queue:work`, `channel_rpc_timeout` 10 s, no heartbeat | `AMQPTimeoutException` every 14 s, keeps running | Keeps running |
| `rabbitmq:consume` | Keeps running. Nothing is reported. | Keeps running |
| `rabbitmq:consume --max-time=60` | `WorkerStopping` with `MaxTimeExceeded` at 58 s, but the process doesn't exit | Exits at once, exit code 0 |
| `rabbitmq:consume --max-time=60`, `channel_rpc_timeout` 10 s | `MaxTimeExceeded` at 58 s. 13 s later, `AMQPHeartbeatMissedException` while closing the connection, exit code 1 | — |

<img src="docs/frozen-broker.png" alt="Timeline of one run: five of seven workers are still waiting or running when the broker comes back after 100 seconds" width="480">

Heartbeats alone don't help, and neither does the timeout alone: `queue:work` notices the frozen broker only with both. `rabbitmq:consume` doesn't notice it even then.

### Why

php-amqplib has two checks for missed heartbeats:

- On every read and before every wait ([`AbstractIO::check_heartbeat()`](https://github.com/php-amqplib/php-amqplib/blob/v3.7.5/PhpAmqpLib/Wire/IO/AbstractIO.php)). It compares the time since the last read *or write* with twice the heartbeat timeout. The same method sends the client's own heartbeat every half timeout, so a client that keeps sending heartbeats never fails this check.
- When a wait with a timeout expires ([`AbstractConnection::wait_channel()`](https://github.com/php-amqplib/php-amqplib/blob/v3.7.5/PhpAmqpLib/Connection/AbstractConnection.php)). It compares the time since the last frame from the broker with twice the heartbeat timeout.

What that means for the workers:

- `queue:work` asks for the next job with `basic_get` and waits for the reply up to `channel_rpc_timeout` seconds. 0 means no timeout ([`AMQPIOReader::wait()`](https://github.com/php-amqplib/php-amqplib/blob/v3.7.5/PhpAmqpLib/Wire/AMQPIOReader.php)). The first check runs once, before the wait, and the wait doesn't end while the broker is silent. When the broker is back, the first read finds nothing read or written for 100 s and throws.
- Laravel's `--timeout` doesn't cover this wait. Since Laravel 6.13 ([laravel/framework#31198](https://github.com/laravel/framework/pull/31198)), `Worker::daemon()` sets the alarm after `getNextJob()` returns and clears it at the end of each loop, so no alarm runs while the worker waits for the next job. `--max-time` is checked only after `pop()` returns.
- With `channel_rpc_timeout`, every `basic_get` gives up after 10 s, and the second check runs. Once the last frame is more than 30 s old, php-amqplib throws `AMQPHeartbeatMissedException`. The package rethrows it as `Lost connection: …`, so that Laravel's lost connection check stops the worker. Laravel sleeps 1 s after a failed `pop()` and then 3 s for `--sleep`: hence the stop at 42 s.
- Without a heartbeat neither check runs. A `basic_get` that times out is just an error: Laravel reports it, sleeps and asks again.
- `rabbitmq:consume` polls the channel with a non-blocking `wait()`. The first check runs on every poll, but the client keeps sending its heartbeats and the frozen side accepts them, so it never fails. A non-blocking wait never times out, so the second check never runs. This is what #673 describes.
- `--max-time` ends the consume loop. Then the package closes the connection on `WorkerStopping` ([`RabbitMQConnector`](https://github.com/vyuldashev/laravel-queue-rabbitmq/blob/92ebf0754b3906eae3e84d81c97770171e8ad094/src/Queue/Connectors/RabbitMQConnector.php)). Closing a channel waits for the broker's reply up to `channel_rpc_timeout` seconds: without a timeout, until the broker is back. With 10 s, the channel close gives up, and the connection close waits `connection_timeout` (3 s) and throws `AMQPHeartbeatMissedException`. The command fails with exit code 1.

### What helps

- Turn on heartbeats and set `channel_rpc_timeout`, with `read_timeout` and `write_timeout` at least as long. Leave headroom: any channel RPC that takes longer than the timeout, such as a slow queue declaration, fails with `AMQPTimeoutException`.
- After a lost connection, `queue:work` exits with code 0. As in experiment 1, supervisord's default `autorestart=unexpected` doesn't restart it; `autorestart=true` does.
- No option makes `rabbitmq:consume` notice the frozen broker yet. `--max-time` with `channel_rpc_timeout` limits how long a stuck worker lives; it then exits with code 1, and supervisord restarts it. [PR #674](https://github.com/vyuldashev/laravel-queue-rabbitmq/pull/674), still open, switches the loop to a blocking wait with a timeout, so that the second check runs.

### Limits

- One kind of failure: a broker that stops answering behind an open TCP connection. Not covered: a suspended VM or a network that drops packets, where nothing acknowledges what the client sends. With unacknowledged data in flight, Linux gives up on such a connection after about 15 minutes by default ([`tcp_retries2`](https://docs.kernel.org/networking/ip-sysctl.html)); this isn't tested here. Also not covered: a broker that closes the connection. php-amqplib has an open report about missed heartbeats when the network is cut: [php-amqplib#1227](https://github.com/php-amqplib/php-amqplib/issues/1227).
- The seconds come from local runs with PHP 8.4. The test checks what happens in each scenario, not the exact times. The charts are drawn from the event logs of one local run: the logs are in [`docs/data`](docs/data), the scripts in [`docs/charts`](docs/charts) (Python 3 and `rsvg-convert`).
- The same versions as experiment 1.

## Experiment 3: a worker that is paused or in maintenance mode

Laravel pauses a worker while the application is in maintenance mode (`php artisan down`, unless the worker runs with `--force`) and after SIGUSR2 until SIGCONT. It also skips the queues paused with `php artisan queue:pause`. What does `rabbitmq:consume` do in these cases? [Issue #587](https://github.com/vyuldashev/laravel-queue-rabbitmq/issues/587) in the package reports that `queue:restart` doesn't restart it.

### Setup

- Six situations: maintenance mode, then SIGTERM; SIGUSR2, then SIGTERM; `queue:restart` on idle workers; maintenance mode, then `queue:restart` and three new jobs Y1–Y3; a queue paused with `queue:pause`, then a new job Z; and a `rabbitmq:consume` in maintenance mode that shares its queue with a `queue:work` that isn't, then jobs H1–H3.
- Each situation has a storage directory of its own, so its maintenance flag and the restart and pause flags in the file cache reach only its own workers.
- The workers are held for 7 s. Then they get the stop signal or the new jobs and 15 s to react. Then the hold ends (`artisan up`, SIGCONT, `queue:resume`), and they get 15 s more. The times below come from the event logs.
- Workers run with `--sleep=3`. Heartbeats are off, as in the package's default configuration, and the broker's `consumer_timeout` is 60 s: see the limits.

### Result

| Situation | `queue:work` | `rabbitmq:consume` |
|---|---|---|
| Maintenance mode, then SIGTERM | Stops at once (`Interrupted`) | Keeps running. Stops about 6 s after `artisan up`. With `--force` it stops at once |
| Paused with SIGUSR2, then SIGTERM | Stops at once | Keeps running. Stops about 3 s after SIGCONT |
| Idle, then `queue:restart` | Stops within one `--sleep` (`ReceivedRestartSignal`) | The same |
| Maintenance mode, then `queue:restart` and Y1–Y3 | Stops within one `--sleep` and leaves Y1–Y3 in the queue | Keeps running. After `artisan up` it runs Y1, then stops; Y2 and Y3 go back to the queue and are delivered again |
| `queue:pause`, then Z | Takes Z only after `queue:resume` | Runs Z at once |
| Maintenance mode, then H1–H3 | — | Holds H1–H3: the `queue:work` on the same queue keeps asking for jobs and gets none. Runs all three after `artisan up` |

Every worker that stopped exited with code 0. `rabbitmq:consume` drops the worker's exit status (`ConsumeCommand::handle()` returns nothing), so it exits with 0 unless an exception escapes.

On these versions `queue:restart` does restart an idle `rabbitmq:consume`, so #587 doesn't reproduce in the simple case. While the worker is paused, the restart waits until the pause ends.

<img src="docs/paused-worker.png" alt="Timeline of one run: queue:work stops at once on SIGTERM in maintenance mode, rabbitmq:consume only after artisan up" width="480">

### Why

- When the application is down or the worker is paused, `Worker::daemon()` in Laravel calls `pauseWorker()`. It sleeps `--sleep` seconds (at least 1) and returns what `stopIfNecessary()` decides, and the daemon stops on it. SIGTERM cuts the sleep short, so `queue:work` stops at once; a restart is seen at the end of the sleep. By the code, `--max-time` and the memory limit work the same way.
- `Consumer::daemon()` in the package also calls `pauseWorker()`, but drops the result ([`Consumer.php`](https://github.com/vyuldashev/laravel-queue-rabbitmq/blob/92ebf0754b3906eae3e84d81c97770171e8ad094/src/Consumer.php#L147)). The call dates from [#289](https://github.com/vyuldashev/laravel-queue-rabbitmq/pull/289) (2019), when Laravel 6 and 7 stopped the process inside `pauseWorker()` itself. Since Laravel 8, `pauseWorker()` returns the decision instead. The package's pause branch has dropped it since v11.0.0 (September 2020); v11.1.2 ([#409](https://github.com/vyuldashev/laravel-queue-rabbitmq/pull/409), March 2021) fixed the same problem in the main loop only.
- So the consumer acts on a stop signal only after the pause and one more `wait()`. A paused consumer keeps its subscription, and the broker keeps sending it messages, up to the prefetch count (1000 by default). The next `wait()` runs one of them. Then the loop stops, the connection closes, and the rest go back to the queue.
- Laravel applies `queue:pause` in `Worker::getNextJob()`, which `rabbitmq:consume` never calls.
- `--force` keeps the worker out of the pause in maintenance mode.

### What it means

- A stop that comes while the application is down waits for `artisan up` or for SIGKILL. supervisord sends SIGKILL after `stopwaitsecs`: 10 s by default, 3600 s in the [Laravel docs example](https://laravel.com/docs/13.x/queues#supervisor-configuration). Kubernetes sends it after `terminationGracePeriodSeconds`, 30 s by default.
- If a deploy runs `queue:restart` while the application is down, `rabbitmq:consume` restarts only after `artisan up`, and the old process runs one more job first. That process keeps the configuration and the classes it loaded before the deploy.
- While a server is down, its paused `rabbitmq:consume` holds up to `--prefetch-count` messages that the workers of other servers can't take. With the default file driver, `artisan down` affects only the server it runs on; with the cache driver, every server that shares the cache.
- `queue:pause` doesn't stop `rabbitmq:consume`.

### What helps

- Stop `rabbitmq:consume` workers before `php artisan down` and start them after `php artisan up`. Or use `queue:work`.
- `--force` makes the worker handle signals in maintenance mode, but it also keeps the worker running jobs while the application is down.
- A low `--prefetch-count` limits how many messages a paused consumer holds.
- In the package, the fix is to stop on what `pauseWorker()` returns, as `Worker::daemon()` does, and to pass the start time: without it, `--max-time` would fire at the first pause. It isn't in the package yet.

### Limits

- Heartbeats are off, and the hold is shorter than the broker's `consumer_timeout` (60 s here, 30 minutes by default). A paused process does no AMQP reads or writes, so it sends no heartbeats. By the code and the AMQP rules, with heartbeats on the broker closes the connection after two missed heartbeats, and with a pause longer than `consumer_timeout` it closes the channel. Either way the held messages go back to the queue, and the old process fails on its next `wait()` instead of running one of them. This isn't tested here.
- Maintenance mode with the default file driver.
- The same versions as experiments 1 and 2. #587 was reported on Laravel 9 with package 13.3.5; those versions weren't tested.

## Experiment 4: debounce with maxWait under steady dispatches

Laravel 13 can debounce a job: `#[DebounceFor(2, maxWait: 6)]` runs it once dispatches stop for 2 s, and `maxWait` should make it run at least every 6 s while they keep coming. The [docs](https://laravel.com/docs/13.x/queues#debounced-jobs) use it for a search index update after product changes, and `maxWait` to "cap how long a frequently re-dispatched job can be deferred". Does the cap hold?

### Setup

- One debounced job, dispatched every 0.5 s for 60 s, to the database queue (SQLite) with the file cache. One `queue:work --sleep=3`, Laravel's default sleep. The job itself takes 0.3 s.
- The dispatcher logs whether `maxWait` forced each dispatch (Laravel queues a forced job with no delay). The worker logs every run and every `JobDebounced` event.
- No broker is involved.

### Result

| | Laravel 13.37 | With the fix |
|---|---|---|
| Dispatches forced by `maxWait` | 9 | 10 |
| Forced jobs discarded as superseded | 9 | 0 |
| Runs while dispatching | 0 | 9 |
| Longest wait without a run | 60 s | 7 s |

<img src="docs/debounce.png" alt="Timeline: on Laravel 13.37 all nine forced jobs are discarded and the job runs only after dispatching stops; with the fix it runs every 6 to 7 seconds" width="540">

"With the fix" is the same run with the change from [`fix/debounce-forced-job`](https://github.com/skybleak333/framework/tree/fix/debounce-forced-job) applied to `vendor/`. It isn't in Laravel. An earlier run on a fresh `laravel/laravel` app with `#[DebounceFor(10, maxWait: 30)]` and a dispatch every second for 5 minutes gave the same picture: 3 runs and a longest wait of 124 s, against 9 runs and 33 s with the fix.

### Why

- Every dispatch of a debounced job writes a new owner token to the cache and queues the job with a delay. When the job runs, it compares its token with the current one, and if they differ it is deleted as superseded (`JobDebounced`).
- When `maxWait` has passed since the first dispatch of the window, the job is queued with no delay instead. But it still waits for the worker like any other job: up to `--sleep` on an empty queue, or behind the jobs ahead of it. If another dispatch comes in meanwhile, the token changes, and the forced job is discarded like the others. The window starts again, and the same thing happens next time.
- So the cap only works when dispatches are rarer than the worker picks up jobs, which is exactly when you don't need it.

### What helps

- The fix in the branch marks a forced job and skips the superseded check on its first attempt. A retry is still checked, so an old retry can't run after a newer dispatch.
- Until that is in Laravel: a scheduled job that does the work every N seconds is a cap that holds. A shorter `--sleep` makes discards rarer but doesn't remove them.

### Limits

- The database driver with SQLite and the file cache, one worker. The mechanism doesn't depend on the driver: the check is in `CallQueuedHandler`, and a run on Redis with Horizon showed it too.
- Laravel 13.37 with Testbench. The CI test checks the released behaviour: when Laravel fixes it, the test will fail and say so.

## Experiment 5: maxExceptions and a timeout, without killing the worker

By default a job that runs past its timeout kills the worker. Since [laravel/framework#61591](https://github.com/laravel/framework/pull/61591) (13.x, September 2026), `Worker::$killOnTimeout = false` keeps the worker alive and throws a `TimeoutExceededException` into the job instead. How does that count against `maxExceptions`?

### Setup

- One job with `$tries = 5`, `$maxExceptions = 2` and `$timeout = 1`, in two variants: "timeout" sleeps 3 s on every attempt, "throw" throws a `RuntimeException` on every attempt.
- One `queue:work --stop-when-empty` with `Worker::$killOnTimeout = false`, on the database queue. No broker.

### Result

| | Laravel 13.37 | With the fix |
|---|---|---|
| "throw" fails after | 2 attempts | 2 attempts |
| "timeout" fails after | 1 attempt | 2 attempts |

"With the fix" is the change from [`fix/timeout-exception-count`](https://github.com/skybleak333/framework/tree/fix/timeout-exception-count) applied to `vendor/`. It isn't in Laravel.

### Why

The worker's SIGALRM handler counts the timeout against `maxExceptions` and then, with `killOnTimeout` off, throws the exception into the job. The exception comes out of the job, and the worker's usual exception handling counts it again. So the second "exception" is the same timeout.

### What helps

- Set `maxExceptions` one higher than you mean, for jobs that may time out under `killOnTimeout = false`, or count timeouts with `tries` instead.
- The fix in the branch counts the timeout only once, in the worker's exception handling. The path that kills the worker doesn't change.

### Limits

- Laravel 13.37, the database driver. The double count is in `Worker`, so it doesn't depend on the driver.
- A job or a middleware that catches the `TimeoutExceededException` itself (like `ThrottlesExceptions`) isn't covered.

## Experiment 6: an agent's tool after a provider failover

The [Laravel AI SDK](https://github.com/laravel/ai) takes a list of providers: with `prompt('...', provider: ['primary', 'backup'])` an agent moves to the next provider when one fails with a rate limit or an overload. Agents usually run in queued jobs, and their tools often have side effects: an email, a payment, a row in a database. What happens when the provider fails after the agent has already run a tool?

### Setup

- laravel/ai 1.4.0. An agent with one tool, `SendInvoiceEmail`, that records each run ([`src/SendInvoiceEmail.php`](src/SendInvoiceEmail.php)). It runs in a queued job with `$tries = 1` ([`src/AgentJob.php`](src/AgentJob.php)), through `queue:work --stop-when-empty` on the database queue.
- Both providers use the `groq` driver, pointed at a fake OpenAI-compatible server ([`bin/fake-ai-provider.php`](bin/fake-ai-provider.php)). The primary answers the first step with a call of the tool and the second with 429. The backup answers with a call of the tool, then with the final text. No real model and no API key.

### Result

| | laravel/ai 1.4.0 | With the fix |
|---|---|---|
| `SendInvoiceEmail` runs | 2 | 1 |
| Requests to the primary / the backup | 2 / 2 | 2 / 0 |
| The job | succeeds with the backup's answer | fails with `RateLimitedException` |

"With the fix" is the change from [`fix/no-failover-after-tools`](https://github.com/skybleak333/ai/tree/fix/no-failover-after-tools) applied to `vendor/`. It isn't in laravel/ai.

The job succeeds, so the queue and the failed jobs table show nothing, and the rate limit isn't reported to the exception handler: the only trace of the second invoice is the `AgentFailedOver` event.

### Why

`Promptable::prompt()` runs through `withModelFailover()`, which catches the `RateLimitedException` of the second step and starts the whole prompt over on the next provider. The new run knows nothing of the tool call of the first one, so the model asks for the tool again. `stream()` already refuses to fail over once it has sent output (`hasYielded()` in `Promptable::streamPrompt()`); `prompt()` has no such check.

### What helps

- Make tools with side effects idempotent: key the email or the payment by something a repeated run gives again, such as the order and the invoice number. A retry of the queued job runs the agent from the start as well, so this is needed for retries anyway.
- Or give an agent whose tools have side effects one provider, so that a failure ends the run and the job's retry policy decides.
- The fix in the branch stops the failover once the attempt has run a tool; a failure before the first tool still moves to the backup. It also blocks the failover after a read-only tool, since the SDK can't tell which tools are safe to repeat.

### Limits

- laravel/ai 1.4.0 on Laravel 13, the `groq` driver. The failover is in `Promptable`, so the driver doesn't matter.
- `stream()`, sub-agents and the SDK's own `->queue()` aren't covered here. The branch's tests also check a sub-agent that ran a tool.

## Experiment 7: an invoice outbox through a worker crash and failover

The job gives `SendInvoiceEmail` an invoice ID from the application. In outbox mode the tool uses that ID as the SQLite primary key and inserts the email intent with `ON CONFLICT (invoice_id) DO NOTHING`. The provider gives each tool call a different ID. The invoice ID stays the same across providers and worker attempts. [Tool source](src/SendInvoiceEmail.php)

1. The first worker reserves the job, calls the tool and commits the outbox row. The fake primary provider holds the next HTTP request so the test can verify that the row is committed and the job is still reserved. The test kills that worker with `SIGKILL`.
2. After `retry_after`, a new worker picks up the same job ID. The primary calls the tool and returns a 429 on the next step. The backup also calls the tool, then returns the final answer. Both calls find the original invoice intent.

| Worker | Tool calls | Outbox inserts | Result |
|---|---:|---:|---|
| First | 1 | 1 | Killed with the job still reserved |
| Second | 2 | 0 | Completes after provider failover |

The test compares the original and final outbox rows, including their timestamps. A different invoice gets its own row. The experiment measures **one queued email intent**. Experiment 8 follows that intent to the email provider. [Test](tests/AgentFailoverTest.php) · [Laravel queue retry timing](https://laravel.com/framework/docs/13.x/queues#job-expirations-and-timeouts)

```sh
vendor/bin/phpunit tests/AgentFailoverTest.php
```

The test creates the SQLite database and starts both workers and the fake provider on loopback. The messages and invoice IDs are synthetic.

## Experiment 8: an invoice email after a lost provider response

The agent writes the email intent to SQLite. A separate Laravel job sends it to a local HTTP fixture with an `Idempotency-Key` derived from the invoice ID. That key stays the same across worker attempts. The provider tracks accepted messages in its own database and returns the original message ID for a repeated key. This is the client-request-token pattern used by AWS, and email APIs such as Resend expose it through a request header. [AWS Builders' Library](https://aws.amazon.com/builders-library/making-retries-safe-with-idempotent-APIs/) · [Resend idempotency keys](https://resend.com/docs/dashboard/emails/idempotency-keys)

| Worker step | Email provider | Invoice outbox |
| --- | --- | --- |
| First delivery | Commits the acceptance and closes the connection before returning the complete receipt | Receipt stays empty. Laravel releases the job for retry. |
| Retry on another worker | Receives the same key and returns the original message ID | Saves the receipt and removes the completed job from the queue. |
| Duplicate dispatch after success | Receives no request | Keeps the saved receipt. |

The test observes **two HTTP requests and one accepted message**. It checks the provider's database independently of the outbox. A real integration also needs to respect the provider's key retention period. For example, Resend retains keys for 24 hours. [Test](tests/InvoiceDeliveryTest.php) · [Provider fixture](tests/fixtures/email-provider.php) · [Resend key retention](https://resend.com/docs/dashboard/emails/idempotency-keys#how-it-works)

```bash
vendor/bin/phpunit tests/InvoiceDeliveryTest.php
```

## Experiment 9: an agent memory append after a lost Hindsight response

A Laravel database worker runs the `RetainMemory` job from `hindsight-php`. Hindsight accepts an async append and the loopback relay cuts the response short. Laravel releases the job with its original payload and a second worker sends the same `operation_id`. In the control run the relay removes that ID from both requests, leaving the job and document unchanged. [Test](tests/MemoryRetainRetryTest.php) · [Relay](tests/fixtures/hindsight-relay.php) · [Hindsight retry contract](https://hindsight.vectorize.io/developer/api/retain#safe-retries-with-operation_id)

In the crash run, the relay holds the first response after Hindsight accepts the append. The test sends `SIGKILL` while the SQLite job is still reserved. Once `retry_after` expires, a different worker reserves the same queue job ID for attempt two and sends the same operation ID.

| Interruption and operation ID | HTTP requests | Completed retain batches | Copies in the document |
| --- | ---: | ---: | ---: |
| Truncated reply, same ID | 2 | 1 | 1 |
| Truncated reply, ID omitted | 2 | 2 | 2 |
| Worker killed before the reply, same ID | 2 | 1 | 1 |

Measured with PHP 8.4.26, Laravel 13.37.0, `hindsight-php` 0.18.0 and Hindsight 1.3.0. The test waits for each accepted operation to complete and reads the stored document. It uses append mode because the saved text then exposes a repeat write directly. A fresh dispatch generates a new operation ID.

Run a disposable Hindsight 1.3.0 instance in one terminal. This setup uses embedded PostgreSQL and local ONNX embeddings. The first launch may need to download the model and database binaries. [Hindsight installation](https://hindsight.vectorize.io/developer/installation)

```bash
scratch="$(mktemp -d)"
python3.12 -m venv "$scratch/venv"
"$scratch/venv/bin/pip" install 'hindsight-api-slim[local-onnx,embedded-db]==1.3.0'
PG0_HOME="$scratch/pg0" PG0_INSTALLATION_DIR="$scratch/pg-install" \
HINDSIGHT_API_DATABASE_URL=pg0://queue-lab \
HINDSIGHT_API_LLM_PROVIDER=none HINDSIGHT_API_EMBEDDINGS_PROVIDER=onnx \
HINDSIGHT_API_KB_EMBEDDINGS_PROVIDER=text HINDSIGHT_API_RERANKER_PROVIDER=rrf \
HINDSIGHT_API_HOST=127.0.0.1 HINDSIGHT_API_PORT=38491 \
"$scratch/venv/bin/hindsight-api"
```

Once the server is listening, run the test from this repository in another terminal.

```bash
LAB_HINDSIGHT_UPSTREAM=http://127.0.0.1:38491 \
  vendor/bin/phpunit tests/MemoryRetainRetryTest.php --filter testWorkerRetriesAMemoryAppendAfterHindsightAcceptsIt
```

The test creates three fresh banks with synthetic data and leaves them in the disposable database for inspection. It accepts an unauthenticated IPv4 loopback URL and is skipped when `LAB_HINDSIGHT_UPSTREAM` is unset. The Hindsight memory retries job in the experiments workflow starts that server for CI. [Workflow](.github/workflows/experiments.yml)

## Experiment 10: two jobs for one memory event

Two independent dispatches create two SQLite queue rows for the same event. A different Laravel worker handles each row on its first attempt and receives a complete Hindsight response. The test checks both HTTP requests, the completed retain operations and the stored document.

| Operation IDs sent by the two jobs | Completed retain batches | Copies in the document |
| --- | ---: | ---: |
| Fresh UUID per job | 2 | 2 |
| Same stored event UUID | 1 | 1 |

Generate and persist a UUID with the event before it is sent to a listener. Pass that UUID to every dispatch for the same retain. The lab's `retain-memory` command takes it as an optional final argument. [Test](tests/MemoryRetainRetryTest.php) · [Hindsight retry contract](https://hindsight.vectorize.io/developer/api/retain#safe-retries-with-operation_id)

Use the same disposable Hindsight server as in experiment 9. The test creates two banks with synthetic data.

```bash
LAB_HINDSIGHT_UPSTREAM=http://127.0.0.1:38491 \
  vendor/bin/phpunit tests/MemoryRetainRetryTest.php --filter testTwoIndependentJobsCanShareOneRetainOperation
```

## Experiment 11: two requests for one tool approval

Laravel AI pauses an agent when its tool needs approval. Two PHP processes then resume the same stored SQLite conversation with the same explicit tool-call ID. The first process commits a synthetic receipt and waits inside the tool, before Laravel AI can save the tool result. The model's HTTP responses are faked, while the tool and conversation store run normally. [Laravel AI issue #1176](https://github.com/laravel/ai/issues/1176) · [Test](tests/ApprovalResumeTest.php)

| Scenario | What the caller sees | Tool runs | Receipts in SQLite |
| --- | --- | ---: | ---: |
| Two overlapping resumes | The second completes. The first is rejected after writing its receipt. | 2 | 2 |
| Second resume before the lock expires | The second reports that a resume is in progress. The first completes. | 1 | 1 |
| Lock expires while the first tool is still running | The second completes. The first is rejected after writing its receipt. | 2 | 2 |
| Same expiry with a stable operation key | The second completes with the original receipt. | 2 | 1 |
| Process killed after writing the receipt | The conversation is still paused. Retrying saves receipt 2. | 2 | 2 |
| Same crash with a stable operation key | Retrying saves the original receipt. | 2 | 1 |
| Same crash with a lock and stable operation key | The retry at 29 seconds reports busy. The retry at 30 seconds saves the original receipt. | 2 | 1 |

The lock covers the whole resume, including loading the conversation and saving its result. Every caller uses the same cache and lock key. The lease must cover the operation or be renewed while the owner is still working. In this fixture the lease lasts 30 seconds. After expiry, the tool can be entered again. The approval ID identifies the pending call. The application-owned operation key identifies the side effect, and an atomic unique insert recovers the committed receipt when the tool runs twice. [Fixture](tests/fixtures/approval-resume.php) · [Laravel atomic locks](https://laravel.com/framework/docs/13.x/cache#atomic-locks)

Run the seven scenarios with SQLite and the file cache. The test changes the cache clock in the second PHP process to cross the lease expiry without waiting 30 seconds. In the crash scenarios it kills only the synthetic PHP process it started. Measured with Laravel AI 1.4.0, Laravel 13.37.0 and PHP 8.4.26. The test uses `prompt()`.

```bash
vendor/bin/phpunit tests/ApprovalResumeTest.php
```

## Experiment 12: a long-lived uploader keeps request history

Guzzle's request history keeps each multipart request alive. In hindsight-php 0.19.1 that also keeps its input file open after the upload has finished. The lab sends synthetic files to a real loopback PHP HTTP receiver and gives the uploader a limit of 64 file descriptors. Every successful upload is checked by size and SHA-256. [Runner and setup](experiments/upload-resources/) · [SDK fix](https://github.com/skybleak333/hindsight-php/releases/tag/v0.19.2)

| Scenario | 0.19.1 | 0.19.2 |
| --- | --- | --- |
| 100 uploads, history kept | 54 completed, 55 input files left open | 100 completed, none left open |
| 100 uploads, history discarded | 100 completed, none left open | 100 completed, none left open |
| 64 MiB file, PHP memory limit 32 MiB | Completed, 6 MiB peak PHP memory, one input file left open | Completed, 6 MiB peak PHP memory, none left open |

These numbers are from PHP 8.4.26 with Guzzle 7.16.1. The exact exhaustion point can differ. Both versions already stream large files; the fix closes SDK-owned files after the call. The receiver verifies HTTP bytes, not Hindsight indexing. The standalone experiment needs no Laravel, broker, Hindsight server or API key. CI runs it against the two pinned SDK releases on PHP 8.2–8.5 and saves the JSON measurements.

## Run it

Requirements include PHP 8.3+ with `curl`, `pcntl`, `sockets` and `pdo_sqlite`, plus Composer. Experiments 1–3 use RabbitMQ in Docker. Experiments 4–8 and 11 run with `vendor/bin/phpunit tests/DebounceMaxWaitTest.php tests/MaxExceptionsTimeoutTest.php tests/AgentFailoverTest.php tests/InvoiceDeliveryTest.php tests/ApprovalResumeTest.php`. Experiments 9 and 10 use the disposable Hindsight instance shown above.

Experiment 12 has its own [two dependency projects and Python runner](experiments/upload-resources/README.md); it can run independently with PHP 8.2+.

```bash
docker compose up -d --wait   # RabbitMQ on 127.0.0.1:5672
composer update
composer test                 # about 7 minutes
docker compose down -v
```

`LAB_AMQP_PORT` changes the port. Experiment 2 freezes the broker with `docker compose pause rabbitmq`, so it needs the broker from `compose.yaml`. The workers write one JSON event per line to a temporary directory; experiments 2 and 3 also write their timings to `results.json` there. Every experiment gives its workers a storage directory of their own (`LAB_STORAGE`) for the maintenance flag and the file cache. If you stop a run with Ctrl+C, the experiments kill their workers; should one survive, `pkill -f 'bin/lab artisan'` stops it. [`tests/AckTimeoutTest.php`](tests/AckTimeoutTest.php), [`tests/FrozenBrokerTest.php`](tests/FrozenBrokerTest.php), [`tests/PausedWorkerTest.php`](tests/PausedWorkerTest.php), [`tests/DebounceMaxWaitTest.php`](tests/DebounceMaxWaitTest.php), [`tests/MaxExceptionsTimeoutTest.php`](tests/MaxExceptionsTimeoutTest.php) and [`tests/AgentFailoverTest.php`](tests/AgentFailoverTest.php) show what is checked. `LAB_HEARTBEAT`, `LAB_IO_TIMEOUT`, `LAB_RPC_TIMEOUT` and `LAB_STORAGE` set the connection options and the storage directory of a process run by hand; the experiments set their own. `bin/lab artisan` treats a failing command like `php artisan` in an application: the exception is reported and printed, and the exit code is 1. To run a worker by hand:

```bash
export LAB_EVENT_LOG=/tmp/events.jsonl
bin/lab push demo A:150 B C
bin/lab artisan rabbitmq:consume rabbitmq --queue=demo --timeout=600
```

## Contributing

A different result on your versions is useful, see [CONTRIBUTING.md](CONTRIBUTING.md).

## License

[MIT](LICENSE)

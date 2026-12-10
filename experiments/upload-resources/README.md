# Upload files without exhausting a long-lived worker

This experiment sends real multipart HTTP requests through hindsight-php and Guzzle to a local PHP receiver. It compares releases 0.19.1 and 0.19.2 with the same synthetic inputs. It needs PHP 8.2+ with `curl`, Composer, Python 3 and Linux or macOS. Laravel, RabbitMQ, Hindsight, API keys and paid providers are not needed.

From the repository root:

```bash
composer --working-dir=experiments/upload-resources/baseline update --prefer-dist
composer --working-dir=experiments/upload-resources/fixed update --prefer-dist
python3 experiments/upload-resources/run.py --verify-package-references \
  --output experiments/upload-resources/results.json
```

The two small Composer projects pin the releases separately through the SDK's Git repository. The runner checks the loaded `Hindsight.php` by SHA-256. With `--verify-package-references`, it also requires the exact package version and source commit. CI uses both checks on PHP 8.2–8.5 and uploads each JSON report as an artifact.

The probes are:

1. **Keep the request history.** A fresh PHP process gets a soft file-descriptor limit of 64 and attempts 100 uploads. The baseline must fail after successful uploads while holding at least 40 input files open. The fixed version must finish all 100, retaining all requests and no input files.
2. **Discard the history.** The same limit and 100 uploads, but the history is cleared after each successful call. Both releases must finish and leave no input files open. This separates retained-request lifetime from a failing receiver.
3. **Stream a large file.** Both versions send a 64 MiB synthetic file under `memory_limit=32M`. The baseline leaves one file open; the fix leaves none. Streaming already worked before the fix.

The receiver checks PHP's upload status and returns the actual uploaded size and SHA-256; the worker verifies both on every successful request. All HTTP stays on `127.0.0.1`, proxies are disabled, and each run starts its own receiver. Temporary inputs and uploaded files are removed when the run ends. The process descriptor limit applies only to the child PHP worker.

One local run on PHP 8.4.26 with Guzzle 7.16.1:

| Probe | 0.19.1 | 0.19.2 |
| --- | --- | --- |
| History kept, limit 64 | 54/100 completed; 55 input files still open | 100/100 completed; no input files open |
| History discarded, limit 64 | 100/100; no input files open | 100/100; no input files open |
| 64 MiB file, 32 MiB PHP memory limit | Completed; 6 MiB peak PHP memory; one input file open | Completed; 6 MiB peak PHP memory; no input files open |

The exhaustion point depends on the runtime and its other open descriptors; the runner does not require exactly 54 completed uploads. Peak PHP memory excludes the receiver and OS buffers. This receiver only verifies transport bytes: it does not index documents on Hindsight or establish the memory use of an ingestion server.

To reuse existing dependencies during SDK development, pass separate `--baseline /path/to/autoload.php` and `--fixed /path/to/autoload.php`. Without the package-reference option, only the loaded SDK file hashes are checked; JSON still reports the actual Composer metadata and Guzzle version. This allows a source override without presenting it as a clean dependency installation.

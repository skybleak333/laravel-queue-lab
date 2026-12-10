"""Compare real multipart uploads before and after SDK file-handle cleanup."""

import argparse
import json
import resource
import socket
import subprocess
import sys
import tempfile
import time
from pathlib import Path
from urllib.request import ProxyHandler, build_opener


ROOT = Path(__file__).resolve().parent
SOURCES = {
    "baseline": {
        "version": "0.19.1",
        "commit": "f534f4e8d1c00f4f8aad550a5f0d88dbaaa1887e",
        "hindsight_file_sha256": "fd61c504b3c8988f39db1af86083f7b96d4938b020f8d3c5e6f72e16e8f68031",
    },
    "fixed": {
        "version": "0.19.2",
        "commit": "e8de3a972457beefea0f6dfbf40a7622aed28dcd",
        "hindsight_file_sha256": "8d04e99e38f43064a03e17de4526a0d2a3bc03c4a0d2499531ce7c456aede1bc",
    },
}


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def limit_descriptors():
    _, hard = resource.getrlimit(resource.RLIMIT_NOFILE)
    resource.setrlimit(resource.RLIMIT_NOFILE, (64, hard))


def wait_for_receiver(process, url):
    opener = build_opener(ProxyHandler({}))
    deadline = time.monotonic() + 10
    while time.monotonic() < deadline:
        require(process.poll() is None, "The local PHP receiver exited before readiness.")
        try:
            with opener.open(url + "/health", timeout=0.2) as response:
                if response.read() == b"upload-resource-fixture":
                    return
        except OSError:
            pass
        time.sleep(0.05)
    raise RuntimeError("The local PHP receiver did not become ready within 10 seconds.")


def run_version(label, autoload, files, directory, verify_package_references):
    with socket.socket() as reservation:
        reservation.bind(("127.0.0.1", 0))
        port = reservation.getsockname()[1]

    url = f"http://127.0.0.1:{port}"
    results = {}
    with (directory / f"{label}-receiver.log").open("w") as log:
        server = subprocess.Popen(
            ["php", "-d", "upload_max_filesize=80M", "-d", "post_max_size=81M",
             "-d", f"upload_tmp_dir={directory}", "-S", f"127.0.0.1:{port}",
             str(ROOT / "receiver.php")],
            stdout=log, stderr=subprocess.STDOUT,
        )
        try:
            wait_for_receiver(server, url)
            for mode, path in files.items():
                process = subprocess.run(
                    ["php", "-d", "memory_limit=32M", "-d", "display_errors=stderr",
                     str(ROOT / "worker.php"), url, mode, str(path), str(autoload)],
                    preexec_fn=limit_descriptors if mode.startswith("loop") else None,
                    capture_output=True, text=True, timeout=120,
                )
                require(process.returncode in (0, 2),
                        f"{label}/{mode} worker failed: {process.stderr[-2000:]}")
                data = json.loads(process.stdout)
                require(data["sdk_hindsight_file_sha256"] == SOURCES[label]["hindsight_file_sha256"],
                        f"{label}: wrong SDK source; use the pinned release in its own dependency project.")
                if verify_package_references:
                    require(data["sdk_package_reference"] == SOURCES[label]["commit"]
                            and data["sdk_package_version"].lstrip("v") == SOURCES[label]["version"],
                            f"{label}: Composer package metadata does not match the pinned release.")
                if mode == "loop-without-history":
                    require(data["retained_requests"] == 0, "The no-history control retained requests.")
                else:
                    require(data["retained_requests"] >= data["completed"], "Request history was not retained.")
                if label == "baseline" and mode == "loop":
                    require(process.returncode == 2 and 0 < data["completed"] < data["expected"],
                            "The baseline did not reproduce descriptor exhaustion.")
                    require(data["open_upload_files"] >= 40 and data["error"] is not None,
                            "The baseline failed without retaining open upload files.")
                else:
                    require(process.returncode == 0 and data["completed"] == data["expected"]
                            and data["error"] is None, f"{label}/{mode} did not finish: {data}")
                if label == "fixed" or mode == "loop-without-history":
                    require(data["open_upload_files"] == 0, f"{mode}: upload files remained open.")
                elif mode == "large":
                    require(data["open_upload_files"] == 1, "The baseline large-upload control changed.")
                if mode == "large":
                    require(data["file_bytes"] == 64 * 1024 * 1024
                            and data["peak_php_memory"] < 32 * 1024 * 1024,
                            "The 64 MiB streaming control exceeded its 32 MiB memory budget.")
                results[mode] = data
        finally:
            server.terminate()
            try:
                server.wait(timeout=5)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait(timeout=5)
    return {"source": SOURCES[label], "probes": results}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--baseline", type=Path, default=ROOT / "baseline/vendor/autoload.php")
    parser.add_argument("--fixed", type=Path, default=ROOT / "fixed/vendor/autoload.php")
    parser.add_argument("--output", type=Path)
    parser.add_argument("--verify-package-references", action="store_true",
                        help="Also require the exact Composer package version and source commit (used in CI).")
    args = parser.parse_args()
    for path in (args.baseline, args.fixed):
        require(path.is_file(), f"Missing {path}; install the two experiment dependency projects first.")
    hard_limit = resource.getrlimit(resource.RLIMIT_NOFILE)[1]
    require(hard_limit == resource.RLIM_INFINITY or hard_limit >= 64,
            "The process hard descriptor limit must permit 64 descriptors.")

    with tempfile.TemporaryDirectory(prefix="queue-lab-upload-") as temporary:
        directory = Path(temporary)
        small = directory / "synthetic-manual.txt"
        small.write_bytes(b"Synthetic Queue Lab manual.\n" * 32)
        large = directory / "synthetic-large-manual.txt"
        with large.open("wb") as file:
            file.truncate(64 * 1024 * 1024)
        files = {"loop": small, "loop-without-history": small, "large": large}
        report = {
            "experiment": "knowledge-upload-resources",
            "conditions": {
                "http_receiver": "loopback PHP multipart fixture; not a Hindsight indexing server",
                "history": "Guzzle request history retained for every attempt",
                "loop": "100 uploads, worker RLIMIT_NOFILE=64",
                "control": "same 100 uploads and descriptor limit, request history discarded after each success",
                "large": "64 MiB synthetic file, PHP memory_limit=32M",
                "source_check": "SHA-256 of the loaded SDK Hindsight.php matches the pinned source",
                "composer_package_references_verified": args.verify_package_references,
            },
            "versions": {},
        }
        for label, autoload in (("baseline", args.baseline), ("fixed", args.fixed)):
            report["versions"][label] = run_version(
                label, autoload.resolve(), files, directory, args.verify_package_references,
            )

    encoded = json.dumps(report, indent=2) + "\n"
    if args.output:
        args.output.write_text(encoded)
    print(encoded, end="")


if __name__ == "__main__":
    try:
        main()
    except (OSError, RuntimeError, ValueError, subprocess.TimeoutExpired) as error:
        print(f"Experiment failed: {error}", file=sys.stderr)
        sys.exit(1)

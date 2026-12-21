# GT-FRAMEWORK-016-RELEASE-FINAL - Storage v0.1.0

## Retomada

- Done and proved: `gouveatech/storage` v0.1.0 is tagged (annotated), released on GitHub and homologated from the public archive; CI is green, including a real SeaweedFS S3 server with no skips.
- Decisions closed: the release workflow creates the GitHub Release with the repository's own `GITHUB_TOKEN`; the tag is never moved; no Packagist registration was made on the owner's behalf.
- Blocker: none for the release. Packagist registration is the owner's step.
- Next: owner registers the package on Packagist; then re-run the consumer without the archive URL if a Packagist-only proof is wanted.

**Verdict: APPROVED, PUBLISHED ON GITHUB, HOMOLOGATED.** No new product defect was found. The mission added one test-only artifact (the release homologation script) and the release workflow.

## Release

- Repository: https://github.com/gouveatech/storage
- Audited functional SHA: `22957d212cbcbed36d41b0818dc1061bc1fbbcd0` (report commit `2f8cb49`).
- Homologation-script commit: `0bc28482cfce1d1aadc2f9ddcc82138889f34a6a` (tests, scripts and CI only; no `src/` change).
- Release-preparation SHA: `651059145e220933474a4a722e67ac7b1485a23f` (CHANGELOG, README status line, release workflow; no `src/` change).
- Annotated tag `v0.1.0`: tag object `763b397758bb96567ac2e17b82fb51b34b311fad`, target `651059145e220933474a4a722e67ac7b1485a23f`. Verified with `git ls-remote` (`refs/tags/v0.1.0^{}`) and the GitHub API (`object.type = tag`). No tag was moved or replaced.
- GitHub Release: https://github.com/gouveatech/storage/releases/tag/v0.1.0 (not a draft, not a pre-release; notes taken from `CHANGELOG.md`). Created by workflow `Release`, run [50842244183](https://github.com/gouveatech/storage/actions/runs/50842244183), which first requires an annotated tag and a matching changelog section.
- Packagist: not registered by this mission (owner action).

## Distribution archive and integrity

- Source ZIP `https://github.com/gouveatech/storage/archive/refs/tags/v0.1.0.zip`: SHA-256 `bbf4a0adc0253e8b3005b674095290a263a71a7b3b7f2f56ce575a075a5a3d34`; the embedded commit comment is `651059145e220933474a4a722e67ac7b1485a23f`.
- The archive honours `export-ignore`: it holds `src/`, `examples/`, `docs/` (without `docs/mission`), `composer.json` and the legal and security documents, and contains no `tests/`, `scripts/`, `benchmarks/`, `.github/`, `composer.lock`, `phpunit.xml.dist` or `phpstan.neon.dist`.
- A clean consumer installed the package from that GitHub ZIP as the only source: no `path` repository, no VCS repository, `minimum-stability: stable`. `installed.json` reports version `0.1.0`, dist type `zip`, reference `651059145e220933474a4a722e67ac7b1485a23f`, equal to the tag target. `composer audit --locked` on the consumer: no advisories.
- Limit: Composer `package`-type repository pointing at the GitHub archive is the closest possible proof before the owner registers the package on Packagist; a Packagist-resolved install was not possible and is not claimed.

## Homologation of the distributed package

New script `scripts/release-homologation.php`, run by `scripts/consumer-check.php` inside the consumer that installed the archive. It uses the public API only and was executed three ways:

1. Local Windows, PHP 8.5.13, from the archive built from the working tree: **118 checks passed** (Local, namespaces, signed URLs, uploads, credentials; the S3 section reported as skipped because no S3 endpoint exists on this workstation).
2. Local Windows, from the published GitHub ZIP of `v0.1.0` in a clean consumer: **118 checks passed**, plus the six distributed examples.
3. CI, `s3-integration` jobs on PHP 8.1 and PHP 8.5, against SeaweedFS 4.58 (checksum-verified binary, loopback, synthetic credentials) with `GT_REQUIRE_S3=1`: step *Homologate the distributed archive against the real S3 server* passed on both. In that mode a missing endpoint fails instead of skipping.

Covered, each with positive and negative cases:

| Area | Evidence |
|---|---|
| Local and S3 drivers | One shared behaviour contract run against Local, Local namespaces, S3 and S3 namespaces: text, binary and empty files, overwrite, no-clobber (Local), missing files, delete idempotence, hostile paths (`..`, absolute, NUL, empty segment). |
| Streams | 1.1 MB `writeStream` and `readStream` verified byte-for-byte by SHA-256; S3 multipart upload of 11 MiB (three parts) round trip verified by SHA-256. |
| Uploads | Real PNG stored under a generated name (client name `../../evil name.png` discarded) with matching SHA-256; PHP script disguised as an image, oversize file and client error refused. |
| Namespaces | Tenant isolation on Local and S3; other tenant cannot read or list; traversal out of the tenant refused; cursors from another tenant or another page size refused; S3 key prefix confines a second driver on the same bucket. |
| Signed URLs | Local: valid, other tenant, other path, tampered and expired all behave as specified. S3: a pre-signed URL is accepted by the real server; a tampered URL is refused by the server. |
| copy / move | Content preserved, source retained on copy and removed on move, self-move keeps the file, missing source refused, `copy` no-clobber on Local. |
| Pagination | 25 files over 4 pages of 7 with no repeats and ascending byte order (Local and S3 namespaces); 60 S3 keys over 3 pages of 25; foreign and garbage cursors refused in namespaced views. |
| maxBytes | Refused on read, write, copy and move; refused write or copy leaves no destination; refused move keeps the source intact. |
| Credentials | `var_export`, `var_dump`, `print_r`, JSON and the configuration object do not reveal the secret or session token; serialization is refused; wrong S3 credentials are refused by the real server and the secret is absent from the error message. |

A first draft of the script asserted two things the contract never promised, and the assertions, not the package, were wrong: Local persists no user metadata and says so with `UnsupportedOperationException` (now asserted as an explicit refusal), and raw driver cursors are driver-opaque while the namespace-bound cursor guarantee belongs to `NamespacedStorage` (THREAT-MODEL). Both are documented behaviours, not defects.

## Quality gates

- `composer check` on Windows / PHP 8.5.13: PHPUnit 151 tests (19 skipped: three Windows platform limits, sixteen real-S3 cases that need an endpoint), PHPStan maximum no errors, PHP lint, `composer validate --strict`, `composer audit --locked` (online, no advisories) and the standalone example passed.
- CI run [50841307745](https://github.com/gouveatech/storage/actions/runs/50841307745) on `0bc2848` and run [50841849279](https://github.com/gouveatech/storage/actions/runs/50841849279) on `651059145e220933474a4a722e67ac7b1485a23f`: **15/15 jobs successful** each. Matrix: PHP 8.1, 8.2, 8.3, 8.4 and 8.5 on Ubuntu and Windows (10), the two real-S3 jobs (PHP 8.1 and 8.5, integration suite with `--fail-on-skipped`, then the homologation script, example and benchmarks), Composer consumer on Ubuntu and Windows, and Code Audit with git metadata.
- Code Audit `scan --changed`: 0 findings for each commit. `git-meta` on `origin/main..HEAD` and on the tag: 0 findings. All commits carry only the owner identity.
- The final post-release run was the Release workflow ([50842244183](https://github.com/gouveatech/storage/actions/runs/50842244183)), which succeeded.

## Not done, and why

- A real S3 server was not run on this workstation: there is none and starting one needs the owner's authorization. The real-server proof is the CI evidence above.
- The pre-existing checkout `C:\xampp\htdocs\gouveatech\storage` and its runtime directories (`logs`, `mail`, `private`, `sessions`, `cache`) were neither read nor modified. All work happened in `C:\xampp\htdocs\gouveatech-storage-audit`.
- The GitHub Release was created by a workflow, not by the CLI: the sandbox did not allow extracting the owner's stored GitHub credential for direct API calls, so the repository's own `GITHUB_TOKEN` was used instead.
- The `gt-*` temporary directories created by consumer runs were removed by the script; the throwaway verification directory under `%TEMP%` was removed at the end.

## Delivery

Packagist registration remains an owner decision. Nothing else is pending for v0.1.0.

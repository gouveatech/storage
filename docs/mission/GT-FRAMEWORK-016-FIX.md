# GT-FRAMEWORK-016-FIX — Storage audit corrections

> **Retomada**
> - Done and proved: cursor scoping, bounded S3 copy/move, credential export redaction; local checks and public CI are green.
> - Decisions: S3 bounded operations use HEAD plus ETag conditions; no tag, release or Packagist publication.
> - Blocker: none. CI run [50824845739](https://github.com/gouveatech/storage/actions/runs/50824845739) completed 15/15 jobs successfully.
> - Next: report commit only; the original runtime checkout and its data remain untouched.

**Verdict: APPROVED.** The three reported defects were corrected, regressions passed, and the complete CI matrix passed on the pushed functional commit. No tag, GitHub Release or Packagist publication was created.

## Scope and repository safety

- Repository: `gouveatech/storage`, isolated checkout `C:\xampp\htdocs\gouveatech-storage-audit`.
- Functional commit: `22957d212cbcbed36d41b0818dc1061bc1fbbcd0`.
- The pre-existing checkout `C:\xampp\htdocs\gouveatech\storage` was not used for edits or tests. Its runtime directories were not inspected, moved, deleted or permission-modified.
- No real S3 credentials were used. SeaweedFS CI used its committed synthetic loopback credentials.

## Corrections

1. **Namespaced pagination.** `NamespacedStorage` now wraps driver cursors without parsing them as paths. The wrapper binds the inner opaque cursor to the storage namespace, logical prefix, recursion flag and page limit. Malformed, raw and mismatched cursors are rejected. The original driver cursor is passed through unchanged, including S3 `NextContinuationToken` values. The server-side namespace is still applied to every list request.
2. **S3 `maxBytes`.** Bounded `copy()` and `move()` perform a HEAD request before copying, reject an oversized object, and require a valid ETag. `CopyObject` uses `x-amz-copy-source-if-match`; no full object download is needed. Missing objects and HEAD failures propagate without starting a copy. A failed copy never triggers source deletion. A bounded move conditionally deletes the observed ETag; if the provider rejects the condition or the source has changed after the copy, the source is retained and an exception is returned. The destination copy may already exist in that case because S3 move is not transactional. Moving an S3 object to the same key is now a no-op after confirming the source exists.
3. **Credential inspection.** `S3Credentials` stores the secret and session token in a closure-backed field. Direct `var_export()` no longer reveals those values; debug output redacts fields and PHP serialization remains refused. The public access key ID can appear in `var_export()` because it is a non-secret identifier. Reflection, debuggers and arbitrary code in the same process can still inspect memory; the implementation does not claim protection against those mechanisms.
4. **Local move option consistency.** Local `move()` checks `maxBytes` from `lstat()` before rename/link operations, rejects links and non-regular sources, and preserves the source when the check fails.

## Regression and quality evidence

- `composer check` on Windows / PHP 8.5.13: passed. PHPUnit: **151 tests, 1,790 assertions, 19 skipped**. Three skips are Windows platform limitations (symlink creation and POSIX mode bits); 16 S3 integration cases were skipped because this workstation had no S3 endpoint configured.
- PHPStan maximum: no errors. PHP lint, `composer validate --strict`, `composer audit --locked`: passed; no advisories.
- Distributed Composer consumer: passed locally; all six examples ran from the installed archive. CI consumer jobs passed on Ubuntu and Windows.
- Local Code Audit `scan --changed --fail-on low`: 13 files scanned, **0 findings**. Local `git-meta`: **0 findings**.
- CI: [run 50824845739](https://github.com/gouveatech/storage/actions/runs/50824845739), **15/15 jobs successful**. This includes PHP 8.1–8.5 on Ubuntu and Windows, Composer consumers on both operating systems, and Code Audit/Git metadata.
- Real S3 CI used SeaweedFS **4.58**, checksum verified, with `--fail-on-skipped`: PHP 8.1 **27 tests / 449 assertions**, PHP 8.5 **27 tests / 1,406 assertions**. Both S3 example and benchmark steps passed.

## Limits

- The local Windows environment did not have a configured S3 endpoint, so the local run could not execute real S3 integration. The required real-server coverage was completed in CI on both supported S3 integration versions.
- ETags are provider-defined validators, not universal version IDs or guaranteed cryptographic content hashes. Bounded-copy race protection depends on the provider honoring the ETag conditions. A bounded S3 move remains a non-atomic copy followed by conditional delete and can leave both source and destination when deletion fails.
- Cursor wrappers reject ordinary reuse across namespaces and list filters. They are pagination state, not authorization credentials; even a manually forged wrapper cannot change the trusted namespace prefix applied by the server-side decorator.

## Delivery

- Functional SHA pushed to `main`: `22957d212cbcbed36d41b0818dc1061bc1fbbcd0`.
- Code changes and regressions are in commit `22957d2`; this mission report is recorded separately after CI approval.
- No tag or release was created and the package was not published to Packagist.

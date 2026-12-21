# Benchmarks

`benchmarks/run.php` measures the package on the machine that runs it. The numbers describe that machine and configuration; they are not a comparison with any other library.

## Method

- Command: `php benchmarks/run.php --iterations=200` (add `--json` for machine-readable output). With `GT_S3_ENDPOINT` set it adds S3 transfers against that server (iterations / 4 for per-object cases).
- Time source: `hrtime(true)`; each case runs once after a `gc_collect_cycles()`.
- Cases: 4 KiB write, read and copy; paginated listing (pages of 100); 64 MiB `writeStream` and `readStream`; URL signing (10 × iterations); S3 4 KiB write and read, 32 MiB multipart upload and download, paginated listing.
- Memory: `peak MiB` is the process high-water mark up to the end of that case (PHP resets it only per process). It proves that streaming does not scale with file size: the 64 MiB transfers do not move it.
- Environment is printed first (PHP version, OS, SAPI, OPcache state, temp directory). Local-disk numbers depend on the filesystem and on `fsync` cost; writes are durable (`fsync`), so they are slower than a plain `file_put_contents`.
- Not measured: network latency to real object stores, concurrency throughput.

## Reference run

Windows 11, PHP 8.5.13 CLI without OPcache, NTFS on a local SSD, 200 iterations, SeaweedFS 4.58 on loopback.

```text
Environment: {"php":"8.5.13","os":"Windows 10.0","sapi":"cli","opcache":"cli-disabled","iterations":200,"tmp":"C:\\Users\\User\\AppData\\Local\\Temp"}

benchmark                                                 ops    seconds        ms/op      MiB/s  peak MiB
local write 4 KiB                                         200     1.0115       5.0576        0.8      1.70
local read 4 KiB                                          200     0.1502       0.7508        5.2      1.70
local copy 4 KiB                                          200     0.9427       4.7134        0.8      1.70
local list (all files, pages of 100)                        1     0.0394      39.4054          -      1.70
local writeStream 64 MiB                                    1     0.2772     277.1820      230.9      2.44
local readStream 64 MiB (drain)                             1     0.0600      60.0103    1,066.5      2.44
sign URL (HMAC-SHA256)                                   2000     0.0192       0.0096          -      2.44
s3 write 4 KiB (local server)                              50     0.2776       5.5527        0.7      2.44
s3 read 4 KiB (local server)                               50     0.1777       3.5535        1.1      2.44
s3 writeStream 32 MiB, multipart (local server)             1     0.7133     713.3244       44.9     32.36
s3 readStream 32 MiB (local server)                         1     0.2678     267.8188      119.5     38.36
s3 list (pages of 100, local server)                        1     0.0096       9.6240          -     38.36
```

Observations (not claims of superiority over anything):

- Local streaming memory is flat: the peak grows by under 1 MiB for a 64 MiB transfer (one 64 KiB buffer plus PHP overhead).
- S3 uploads hold one part (8 MiB by default) plus its signed copy in memory, so the peak is a small multiple of `partSize`, independent of the object size.
- S3 downloads are bounded by the PSR-18 client: `gouveatech/http-client` returns the response body in memory up to `maxResponseBytes`, so a 32 MiB object costs about 32 MiB of peak memory. The driver then copies it into a `php://temp` stream. Set `maxResponseBytes` deliberately; a streaming PSR-18 client would lower this, the driver does not require one.


Read these as orders of magnitude: small writes are dominated by `fsync` and rename on NTFS; large local transfers are bounded by the disk and PHP stream copies; S3 numbers are dominated by the local server and by hashing/signing the payload in PHP.

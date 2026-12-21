# Security Policy

## Reporting a vulnerability

Please report suspected vulnerabilities privately through GitHub's "Report a vulnerability" feature on https://github.com/gouveatech/storage/security, or by e-mail to the maintainers listed on the GouveaTech organization profile. Do not open a public issue for a vulnerability.

Include the affected version, a minimal reproduction (synthetic data only), and the impact you observed. You should receive an acknowledgement within five business days.

## Supported versions

Only the latest released minor version receives security fixes. Before 1.0.0 the API may change between minors; security fixes are never delayed for compatibility reasons.

## Scope

In scope: path confinement bypasses, symlink or junction escapes, tenant isolation failures, signed URL forgery, replay beyond expiry, tenant or operation confusion, SigV4 mistakes, XML handling, upload validation bypass, credential or signed URL leaks in messages and dumps, and unbounded memory use.

Out of scope (see [THREAT-MODEL.md](THREAT-MODEL.md)): a hostile process with write access inside the configured root, a compromised S3 service or its credentials, malware detection, data-at-rest encryption, and misconfiguration such as serving the private root over the web.

## For operators

- Keep the storage root writable only by the application account and outside the web root.
- Keep signing keys and S3 credentials in a secret store; rotate with `SigningKeys` (several verification keys, one active).
- Treat every signed URL as a password until it expires; never log it.

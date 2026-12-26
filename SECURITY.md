# Security Policy

## Supported Versions

Security fixes are applied to the active development line only.

| Version | Supported |
| --- | --- |
| `main` | Yes |
| older tags/branches | No |

## Reporting a Vulnerability

Please do not open public GitHub issues for sensitive vulnerabilities.

Report security issues privately with:

- clear description of the issue
- impact and attack scenario
- steps to reproduce
- affected versions/commits

If no private security channel is configured yet, contact the maintainer directly and request a private disclosure path.

## Scope Notes

This repository is a local demo stand and the documentation of record for the libraries. The stand is not meant
for production: it uses well-known passwords and publishes its ports on 127.0.0.1 only. Vulnerabilities in the
libraries themselves belong to their own repositories. When reporting, include whether the issue affects:

- the stand's scripts, images or default configuration
- guidance in the documentation that would lead to an insecure setup
- dependency or supply-chain concerns


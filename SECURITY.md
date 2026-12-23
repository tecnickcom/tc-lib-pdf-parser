# Security Policy

This document describes the security policy for **tc-lib-pdf-parser**.

---

## Supported Versions

Security fixes are applied only to the **latest stable release** on the `main` branch.

We strongly recommend always running the latest release.

---

## Reporting a Vulnerability

**Please do not open a public GitHub issue for security vulnerabilities.**

If you discover or suspect a security vulnerability, follow responsible disclosure:

1. Report it privately through one of these channels:
   - **GitHub Security (preferred)**: [open a private vulnerability report](https://github.com/tecnickcom/tc-lib-pdf-parser/security/advisories/new).
   - **Email**: write to the maintainer at **[info@tecnick.com](mailto:info@tecnick.com)** with the subject line:  
     `[SECURITY] tc-lib-pdf-parser: <brief description>`
2. Include as much detail as possible (see [What to include](#what-to-include) below).
3. You will receive an acknowledgement as soon as possible.
4. We will work on a fix or mitigation as promptly as the complexity of the issue allows.

If you do not receive a timely response, please follow up by replying in the same GitHub report or email thread.

---

## What to Include

> [!IMPORTANT]
> Please describe the problem, not the solution.
>
> Patches, diffs, and proposed code included in vulnerability reports cannot be used: unsolicited code cannot be merged without a signed CLA, and reading it prevents the change from being implemented independently.
>
> Pull requests are restricted to project collaborators and require a signed CLA, so please keep reports focused on the behaviour you observed.

A high-quality report helps us triage and fix issues faster. Please provide:

- **Description**: a clear summary of the vulnerability and its potential impact.
- **Affected component**: which class, method, or feature is involved.
- **Steps to reproduce**: a minimal, self-contained PHP script or unit test that demonstrates the issue.
- **Expected vs. actual behaviour**: what you expected to happen and what actually happened.
- **Environment**: PHP version, OS, library version (output of `composer show tecnickcom/tc-lib-pdf-parser`).
- **CVE / CWE reference** (optional): if you have already identified a relevant classification.

---

## Security Best Practices for Integrators

Integrators are responsible for sanitising input **before** passing it to the library. We recommend:

- **Validate and sanitise all user-supplied data**. Use a dedicated sanitiser when accepting content from end users.
- **Bound the work per document.** When parsing untrusted PDF documents, limit the upload size and the run time of the process, set `max_memory` to what a worker can afford, and catch `Com\Tecnick\Pdf\Parser\LimitException`.
- **Keep dependencies up to date.** Run `composer update` regularly and monitor advisories via [Packagist Security Advisories](https://packagist.org/packages/tecnickcom/tc-lib-pdf-parser) or tools such as `composer audit`.
- **Pin versions in production.** Use `composer.lock` and review changes on every update.

---

## Contact

| Channel | Details |
|---------|---------|
| Security report (preferred) | <https://github.com/tecnickcom/tc-lib-pdf-parser/security/advisories/new> |
| Security email | [info@tecnick.com](mailto:info@tecnick.com) |
| Project website | <https://tcpdf.org> |
| GitHub repository | <https://github.com/tecnickcom/tc-lib-pdf-parser> |
| Packagist | <https://packagist.org/packages/tecnickcom/tc-lib-pdf-parser> |

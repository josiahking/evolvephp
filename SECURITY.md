# Security Policy

## Supported versions

| Line | Status | Security support |
| --- | --- | --- |
| EvolvePHP 1 / `master` | Legacy, maintenance-only | Security fixes may be considered for verified issues affecting preserved EvolvePHP 1 users. |
| EvolvePHP 2 | Under development, not production-ready | Security design work is active, but EvolvePHP 2 should not be treated as production-ready until a release and support policy says so. |

## Reporting vulnerabilities

Do not disclose security vulnerabilities through public GitHub issues, public discussions or public pull requests.

Report suspected vulnerabilities privately. The maintainer email fallback is the public repository contact currently listed in `composer.json`:

```text
josiahaccounts@gmail.com
```

Prefer GitHub private vulnerability reporting when available for this repository. If that channel is unavailable, use the maintainer email above. Repository settings may change, so availability should be checked when reporting. Do not send undisclosed exploit details through a public channel.

## What to include

Please include as much of the following as possible:

- A clear description of the vulnerability.
- Affected EvolvePHP line or commit SHA.
- Affected file, route, component, helper or configuration.
- Steps to reproduce the issue.
- Proof-of-concept code or request details when safe to share privately.
- Expected impact and likely severity.
- PHP version, server type and database details if relevant.
- Any logs with secrets, credentials, tokens and private data removed.
- Whether the issue appears to affect EvolvePHP 1, planned EvolvePHP 2 work or both.

Identify affected versions or commits, the PHP runtime and relevant extensions, and steps to reproduce with sanitized evidence. Use synthetic data where possible. Do not test systems you do not own or have permission to test, and do not include live credentials or personal information in a report.

## Confidential triage

Maintainers should handle suspected vulnerabilities confidentially, restrict access to reports and evidence, and avoid public discussion while investigating. Record only the evidence needed to assess affected versions, prerequisites, reachable code paths and potential impact. Assess severity, reachability, impact and exploitability from evidence; a reported severity alone does not establish the risk or a framework defect. Keep reporter details, exploit material and sensitive logs out of public changes and release notes.

## Acknowledgement

Maintainers should acknowledge receipt when they are able to review the report. This policy makes no guaranteed response time, no guaranteed remediation time and no service-level agreement. It does not promise production support or continuous coverage.

## Coordinated disclosure

Please allow maintainers reasonable time to investigate, validate and prepare a fix or advisory before public disclosure. Confirm affected and fixed versions from verified evidence before coordinated disclosure; describe unresolved or conditional exposure accurately. Public disclosure should be coordinated so users have a practical path to understand and respond to the issue, without publishing restricted case data or exploit-enabling details prematurely. Published versions and tags are immutable; a fix requires a newly authorized release where applicable.

## Scope

In scope:

- Vulnerabilities in EvolvePHP framework code.
- Vulnerabilities in default configuration and documented framework usage.
- Security problems caused by framework-provided helpers, routing, sessions, views, logging or database foundations.

Out of scope:

- Issues caused only by a user's private application code.
- Reports that require access to systems not owned by the reporter.
- Denial-of-service testing against live services without permission.
- Dependency vulnerabilities already publicly tracked upstream unless there is an EvolvePHP-specific impact or mitigation.

Security fixes will be prioritised according to severity, exploitability and affected supported versions.

## Responsibility boundaries

EvolvePHP is responsible for defects in its framework code, contracts, defaults and documented framework behavior. Upstream dependency maintainers are responsible for their own packages; EvolvePHP assesses whether a dependency issue is reachable through its supported use and whether a framework mitigation or dependency update is needed. PHP runtime, extensions, SAPI and vendor backports belong to their upstreams and operators. Application and operator responsibilities include application authorization, secrets, deployment configuration, host patching and network policy. Composer constraints or a passing framework test do not prove a patched PHP runtime. Security support remains limited to the release lines described above and in RFC 0003; a legacy fix may be considered, while EvolvePHP 2 prerelease fixes remain discretionary.

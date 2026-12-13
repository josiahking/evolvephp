---
title: Evolve Doctor
description: Configured runtime and project environment checks.
sidebar_position: 3
status: experimental
package: evolvephp/core
---

# Evolve Doctor

DoctorRunner executes only the checks explicitly supplied at composition time, in registration order. A DoctorFinding has a stable identifier, a PASS, WARNING or FAIL status, a message and an optional remediation hint. A report is successful unless a FAIL finding exists; warnings still allow success.

Current check implementations cover PHP version, required runtime extensions, Composer-declared ext-* requirements, optional programmatic environment-variable presence checks, and optional writable-path checks. These are separate checks, so the presence of a check class does not mean every application runs it.

The repository skeleton's doctor shell command currently registers only PhpVersionCheck and ComposerRequiredExtensionsCheck against the generated application's composer.json. The command prints each finding and remediation, returns exit 0 for a successful report and exit 1 when the report has a FAIL. It rejects arguments/options with exit 2. It does not automatically add environment-variable or writable-path checks.

Doctor does not solve the full Composer dependency graph, validate Bridge or route ownership, certify persistent workers, or certify production readiness. Run it alongside [Audit](audit.md) and explicit [Adoption Planning](adoption-planning.md), not as a migration pass/fail certificate.

See the [Core Doctor reference](https://github.com/josiahking/evolvephp/blob/2.x/packages/core/README.md) and [skeleton command composition](https://github.com/josiahking/evolvephp/blob/2.x/skeleton/config/commands.php).

## Command and composition

The Core command name is `doctor`. In the repository skeleton, run:

~~~bash
vendor/bin/evolve doctor
~~~

The skeleton currently supplies PHP version and Composer top-level `require` `ext-*` checks. A host may programmatically supply runtime extension, environment-variable presence, and writable-path checks to `DoctorRunner`; these are not automatically part of the default shell command. Each finding is PASS, WARNING, or FAIL. PASS and WARNING reports exit 0; a FAIL report exits 1. Unsupported command arguments exit 2.

## Security advisory evidence

Core also offers an opt-in, read-only `Doctor\Security\AdvisoryCheck`. Applications
may explicitly register checks with local, dated `Advisory` records and `Evidence`
observations for PHP, loaded extensions, or locked Composer dependencies. No
advisories are downloaded and the check does not run Composer or scan the host.
The skeleton does not enable advisory checks because it has no supplied advisory
feed or independently observed web-worker runtime. A passing CLI check says
nothing about the deployed web-worker runtime. The existing PHP minimum-version
check addresses compatibility only.

Advisory results distinguish `vulnerable` and `end_of_life` (FAIL), `patched` and
`not_applicable` (PASS), and `conditional_exposure` and `unknown` (WARNING).
Unknown includes missing, stale, contradictory, or unverifiable evidence.
Security backports require independently verified, advisory-specific vendor
provenance tied to the observed build and version. A fixed version on one branch
does not establish that another branch is unaffected; the caller must supply
branch-specific fix or explicit unaffected-branch evidence. An empty PHP support
matrix or incomplete extension inventory yields UNKNOWN where needed.
Standalone extension observations also need an independent `phpVersion` for PHP
lifecycle checks; an extension version cannot establish PHP support.
An explicit extension observation cannot be absent from a declared complete
inventory. PHP component and version declarations must agree. Verified backport
build identities must contain non-whitespace text and match exactly. Web-worker
results require independently supplied verified web-runtime observation evidence,
a current observation date, and a recognized web SAPI. Missing, stale, or future-
dated observations cannot establish a current web-runtime result. Other SAPIs
cannot be certified by relabeling CLI evidence.
Complex Composer version constraints are outside this bounded
numeric-version evaluator. A locked package assessment does not certify an
installed package when its identity is absent or different.
Lock evidence cannot establish runtime SAPI or extension non-applicability;
unobserved API use remains conditional.

`Doctor\Security\ReportJson::encode($report)` provides a deterministic
machine-readable report for explicitly composed security findings. It includes
classification, assessed target and advisory component, actual observed
component and applicable observed version, observation
date, advisory source/date/severity/confidence, and safe provenance in registration
order. It marks empty, UNKNOWN and
conditional reports `incomplete`; `successful` still follows Doctor's existing
FAIL-only rule and never certifies security. The shell command
keeps its human-readable output and rejects all arguments. Security findings
omit build identity, deployment details, and raw advisory guidance. See the
[Core Doctor reference](https://github.com/josiahking/evolvephp/blob/2.x/packages/core/README.md)
for the evidence fields and classification mapping.
The top-level `component` names the assessed advisory component, while
`evidence.component` names the observed component. A mismatched Composer package
or standalone extension remains UNKNOWN and has a null
`evidence.observed_version` rather than assigning another component's version
to the advisory. When a PHP inventory supplies the assessed extension's version,
`evidence.component` names that extension.

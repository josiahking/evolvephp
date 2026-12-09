---
title: Requirements
description: Requirements for source review and framework development.
sidebar_position: 3
---

# Requirements

EvolvePHP 2 packages target **PHP 8.4 or later**. Official root quality CI currently covers PHP 8.4 and PHP 8.5. The repository development workflow uses **Composer 2** and **Git**. Run Composer with the actual target PHP runtime; the repository does not use a fake platform PHP setting to establish compatibility.

A source-preview contributor also needs the extensions required by the chosen package dependency graph. For example, the current root lockfile includes the MCP SDK, which requires fileinfo; the development environment uses Intl for some optional formatting work. Optional package extensions are not a single global requirement for every Evolve application. Review the relevant package composer.json and Composer's platform check for the composition you are testing.

## Runtime security requirements

PHP 8.4 is a minimum language compatibility baseline, not a security-supported patch level. Official CI coverage of PHP 8.4 and 8.5 tests the current workspace against those runtimes; it does not certify every patch release or deployment. Track upstream PHP security advisories and supported release branches for the PHP minor in use. Apply applicable fixes through a supported upstream or vendor distribution. A version string alone does not prove that the installed binary includes a security fix. Verify the actual installed runtime binaries, their build and distribution provenance, and the relevant security-fix records; vendor security backports require distribution-specific evidence. Composer platform checks do not verify interpreter or native-library patch status.

Check each deployed SAPI separately: PHP CLI, PHP-FPM, Apache module and other deployment SAPIs can use different binaries, builds, INI files and extensions. Review security advisories for required and optional extensions and their bundled native libraries. Disable extensions that the application does not need. For each production SAPI, review production INI settings, error disclosure to clients, session security and extension minimization against the application's deployment model. Do not treat a development CLI check as proof of the web runtime's configuration.

Applications running persistent workers must isolate state between requests, verify request-state cleanup on both success and failure paths, and configure process recycling for state or memory that cannot safely be reset. The deployment operator should verify these behaviors with the actual worker and SAPI configuration; EvolvePHP does not provide a blanket worker-isolation guarantee.

For containers, establish container image provenance, use supported base images, consider digest pinning for reproducible deployments, perform vulnerability assessment of the image and its installed components, run with least privilege, and rebuild after applicable interpreter, extension, native-library or base-image security updates. An old pinned digest remains old until the image is rebuilt and redeployed.

The legacy PHP 7.4 client is isolated in `compat/legacy-http-client`; its compatibility checks do not lower the PHP 8.4 minimum for EvolvePHP 2 Core or establish security support for PHP 7.4. These runtime and deployment checks belong to the application operator and distribution maintainer as appropriate; EvolvePHP only claims implemented behavior supported by its own validation.

The documentation site has its own requirements: Node 20 or later and npm. CI uses Node 24. Node is needed to build this manual, not to run EvolvePHP packages.

The [source-preview guide](source-preview.md) gives repository commands. It is separate from public Beta application installation using the independently published skeleton.

---
title: Architecture
description: Package boundaries, contracts, and modular composition in EvolvePHP 2.
sidebar_position: 1
---

# Architecture

EvolvePHP 2 is organized as Composer packages with explicit namespace ownership. The [package map](../packages/overview.md) shows the current source packages. Applications compose the packages they need; optional infrastructure and integration packages should remain replaceable through contracts.

Dependencies point inward. Core depends on its foundational contracts and selected interoperability standards, not on optional Insight, Observe, Bridge or concrete infrastructure adapters. Production packages do not depend on Testing or DevTools. Bridge is an outward integration boundary: host-specific Laravel, Symfony, PSR and remote implementations remain outside Core.

The application direction is a modular monolith with explicit module and plugin declarations, dependency/capability graph validation, restricted registration and application-controlled enablement. Disabled components remain inert. The repository implements these foundations, while a complete production web runtime and broader application conventions are still deferred.

## Application module boundaries

The minimal skeleton stays empty and `module:new Billing` still produces three starter files. An application can opt into `module:new Billing --profile=modular` to add guidance directories for public contracts, application use cases, domain rules and internal infrastructure. The profile adds README files only. The application must still load trusted descriptors explicitly, declare required dependencies, choose enabled identifiers and compose `ComponentBootstrapper` with `ApplicationKernel`. No generated module is discovered or enabled automatically.

Use a provider module's public contracts for cross-module calls. Keep implementation classes and data ownership within their module. Declare cross-module dependencies in descriptors; Core validates missing dependencies and cycles and determines lifecycle order. Validate untrusted inputs, authorization and tenant isolation at application boundaries, and write negative tests for denial, invalid input, missing dependencies and internal boundary violations. The skeleton's `AGENTS.md` gives application-specific development guidance.

The source-preview `examples/modular-ordering` composes Catalog and Orders through a ProductCatalog contract. Its optional application-owned `architecture:check` runs PHP lint, exact source/namespace inventory, Core graph validation and Deptrac 4.7.3 static dependency analysis. The command returns 0 for its bounded checks, 1 for confirmed policy or graph violations, 2 for incomplete coverage and 3 for operational failures; every nonzero result fails CI. dynamic class references and reflection are unsupported by this static analysis and need separate review. A green structural check is not a security clearance or proof of runtime authorization. The reference example keeps Deptrac in development dependencies; the default skeleton does not acquire it.

The local skeleton integration check exercises both a generated application module and a separately installed Composer library module. The application explicitly loads their definitions, enables their identifiers, and passes them to the Kernel. It checks module-owned namespaced messages, execution-specific locales, explicit migration planning, disabled modules, dependency ordering, and lifecycle failure cleanup. This verifies source-based integration only. The original 34 first-party Beta packages and separately published skeleton are publicly installable; those facts have separate public Composer consumer evidence.

Core's execution model is runtime-neutral. It coordinates an execution without assuming a SAPI, persistent worker, queue broker or ambient current-request global. HTTP, CLI and other consumers can compose that boundary explicitly. Read the [execution model](execution-model.md) and [service lifetimes](service-lifetimes.md) next.

The [accepted RFC index](../project/rfcs.md) explains why these boundaries were chosen. RFCs record architecture; package implementations and tests are the evidence for current behavior.

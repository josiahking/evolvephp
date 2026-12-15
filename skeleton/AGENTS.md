# Application development guidance

This is an application template. Its modules, configuration and business rules belong to the application team. The framework does not discover or enable modules automatically.

Use `module:new Billing` for the minimal three-file starter. Choose `module:new Billing --profile=modular` when the application needs guidance directories for public contracts, application use cases, domain rules and internal infrastructure. The modular profile adds four README files; it does not invent business interfaces or enable the module.

## Composition and ownership

- Load trusted `module.php` definitions explicitly, select enabled component identifiers in `evolve.components.enabled`, and pass definitions to `ComponentBootstrapper` and `ApplicationKernel`.
- Declare a required cross-module dependency in the consuming module descriptor. Depend on the provider's public contracts through constructor injection. Keep another module's internal implementation private.
- Keep configuration, route registration, service registration and lifecycle order explicit. Do not add filesystem discovery or an ambient service locator to business code.
- Keep infrastructure replaceable behind contracts. A module owns its data, migrations and side effects. Do not run migrations during boot.

## Security and tests

- Validate untrusted input at the boundary and enforce authorization and tenant isolation before business operations or data access. Never put credentials in source, fixtures, logs or generated files.
- Add positive behavior tests and negative tests for invalid input, denied access, missing dependencies, cycles and internal cross-module references. Test cleanup after lifecycle failures where the module owns resources.
- A structural architecture check is optional application development tooling. Run PHP lint and exact source/namespace inventory checks alongside static boundary analysis. A green structural result does not prove authorization, tenant isolation or deployment security. Dynamic class names and reflection need separate review.

The [current architecture manual](https://github.com/josiahking/evolvephp/blob/2.x/website/docs/next/concepts/architecture.md) and the source-preview `examples/modular-ordering` show an explicit two-module composition. Public APIs remain experimental.

import pathlib
import re
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
DOCS = ROOT / "docs"

class MkDocsProposalTests(unittest.TestCase):
    def test_config_and_runtime(self):
        config = (ROOT / "mkdocs.yml").read_text(encoding="utf-8")
        self.assertIn("site_name: EvolvePHP", config)
        self.assertIn("site_url: https://josiahking.github.io/evolvephp/", config)
        self.assertIn("name: mkdocs", config)
        self.assertIn("- search", config)
        self.assertIn("next/index.md", config)
        self.assertNotIn("docusaurus", config.lower())
        self.assertNotIn("<<<<<<<", config)

    def test_content_integrity(self):
        pages = list((DOCS / "next").rglob("*.md"))
        self.assertEqual(31, len(pages))
        self.assertTrue((DOCS / "next/packages/oauth-oidc-jwt.md").exists())
        self.assertEqual(1, (ROOT / "mkdocs.yml").read_text(encoding="utf-8").count("next/packages/oauth-oidc-jwt.md"))
        self.assertTrue((DOCS / "next/packages/symfony-rate-limiter.md").exists())
        self.assertEqual(1, (ROOT / "mkdocs.yml").read_text(encoding="utf-8").count("next/packages/symfony-rate-limiter.md"))
        self.assertTrue((DOCS / "next/packages/redis.md").exists())
        self.assertIn("next/packages/redis.md", (ROOT / "mkdocs.yml").read_text(encoding="utf-8"))
        self.assertTrue((DOCS / "next/packages/audit-log.md").exists())
        self.assertIn("next/packages/audit-log.md", (ROOT / "mkdocs.yml").read_text(encoding="utf-8"))
        self.assertIn("next/packages/webhooks.md", (ROOT / "mkdocs.yml").read_text(encoding="utf-8"))
        self.assertTrue((DOCS / "next/index.md").exists())
        self.assertTrue((DOCS / "next/packages/webhooks.md").exists())
        self.assertTrue((DOCS / "next/packages/api-keys.md").exists())
        self.assertIn("next/packages/api-keys.md", (ROOT / "mkdocs.yml").read_text(encoding="utf-8"))
        self.assertTrue((DOCS / "next/packages/symfony-mailer.md").exists())
        self.assertTrue((DOCS / "index.md").exists())
        self.assertTrue((DOCS / "versions/index.md").exists())
        self.assertTrue((DOCS / ".nojekyll").exists())
        for page in pages:
            text = page.read_text(encoding="utf-8")
            self.assertNotIn("npm run docusaurus", text)
            self.assertNotIn("docs:version", text)
            self.assertNotIn("docusaurus", text.lower())
        self.assertIn("McpComponentContribution", (DOCS / "next/packages/mcp.md").read_text(encoding="utf-8"))
        self.assertFalse((DOCS / "versions/2.0.0-alpha.1").exists())

    def test_symfony_mailer_optional_guide(self):
        config = (ROOT / "mkdocs.yml").read_text(encoding="utf-8")
        overview = (DOCS / "next/packages/overview.md").read_text(encoding="utf-8")
        guide = (DOCS / "next/packages/symfony-mailer.md").read_text(encoding="utf-8")
        fixture = ROOT.parent / "tools/fixtures/symfony-mailer-consumer.php"
        validator = ROOT.parent / "tools/validate-symfony-mailer-compatibility.php"

        self.assertEqual(1, config.count("next/packages/symfony-mailer.md"))
        self.assertIn("[Symfony Mailer compatibility](symfony-mailer.md)", overview)
        self.assertIn("optional upstream integration", overview)
        self.assertNotIn("| [symfony-mailer]", overview)
        self.assertIn("symfony/mailer:^7.4", guide)
        self.assertIn("ServiceLifetime::Execution", guide)
        self.assertIn("TwigViewRenderer", guide)
        self.assertIn("null://null", guide)
        self.assertIn("Mail delivery failed.", guide)
        self.assertTrue(fixture.is_file())
        self.assertTrue(validator.is_file())
        self.assertIn("EVOLVE_MAILER_CONSUMER_AUTOLOAD", validator.read_text(encoding="utf-8"))
        self.assertIn("sendNotice($firstMailer, $message)", validator.read_text(encoding="utf-8"))

    def test_symfony_validator_optional_guide(self):
        config = (ROOT / "mkdocs.yml").read_text(encoding="utf-8")
        overview = (DOCS / "next/packages/overview.md").read_text(encoding="utf-8")
        guide_path = DOCS / "next/packages/symfony-validator.md"
        fixture = ROOT.parent / "tools/fixtures/symfony-validator-consumer.php"
        validator = ROOT.parent / "tools/validate-symfony-validator-compatibility.php"
        self.assertTrue(guide_path.is_file())
        self.assertEqual(1, config.count("next/packages/symfony-validator.md"))
        self.assertIn("[Symfony Validator compatibility](symfony-validator.md)", overview)
        self.assertIn("optional upstream integrations", overview)
        self.assertNotIn("| [symfony-validator]", overview)
        guide = guide_path.read_text(encoding="utf-8")
        for required in ("symfony/validator:^7.4.23", "ServiceLifetime::Execution", "#[Valid]", "validation groups", "custom constraint", "HTTP 422", "EVOLVE_VALIDATOR_CONSUMER_AUTOLOAD"):
            self.assertIn(required, guide)
        self.assertTrue(fixture.is_file())
        self.assertTrue(validator.is_file())
        script = validator.read_text(encoding="utf-8")
        for required in ("EVOLVE_VALIDATOR_CONSUMER_AUTOLOAD", "ExecutionScopeUnavailable", "ConstraintViolationListInterface", "sensitive", "finally"):
            self.assertIn(required, script)

    def test_symfony_rate_limiter_optional_guide(self):
        config = (ROOT / "mkdocs.yml").read_text(encoding="utf-8")
        overview = (DOCS / "next/packages/overview.md").read_text(encoding="utf-8")
        guide = (DOCS / "next/packages/symfony-rate-limiter.md").read_text(encoding="utf-8")
        fixture = (ROOT.parent / "tools/fixtures/symfony-rate-limiter-consumer.php").read_text(encoding="utf-8")
        validator = (ROOT.parent / "tools/validate-symfony-rate-limiter-compatibility.php").read_text(encoding="utf-8")
        self.assertEqual(1, config.count("next/packages/symfony-rate-limiter.md"))
        self.assertIn("[Symfony Rate Limiter compatibility](symfony-rate-limiter.md)", overview)
        self.assertNotIn("| [symfony-rate-limiter]", overview)
        for required in ("symfony/rate-limiter:^7.4", "ServiceLifetime::Application", "MiddlewarePipeline", "HttpKernel", "HTTP 429", "Retry-After", "EVOLVE_RATE_LIMITER_CONSUMER_AUTOLOAD", "sequential"):
            self.assertIn(required, guide)
        for required in ("consume(1)", "trusted_tenant_id", "trusted_principal_id", "createResponse(429)", "createResponse(503)"):
            self.assertIn(required, fixture)
        for required in ("EVOLVE_RATE_LIMITER_CONSUMER_AUTOLOAD", "StorageInterface", "ExecutionScopeClosed", "Retry-After"):
            self.assertIn(required, validator)

    def test_brick_money_optional_guide(self):
        config = (ROOT / "mkdocs.yml").read_text(encoding="utf-8")
        overview = (DOCS / "next/packages/overview.md").read_text(encoding="utf-8")
        guide = (DOCS / "next/packages/brick-money.md").read_text(encoding="utf-8")
        fixture = (ROOT.parent / "tools/fixtures/brick-money-consumer.php").read_text(encoding="utf-8")
        validator = (ROOT.parent / "tools/validate-brick-money-compatibility.php").read_text(encoding="utf-8")
        self.assertEqual(1, config.count("next/packages/brick-money.md"))
        self.assertIn("[Brick/Money compatibility](brick-money.md)", overview)
        self.assertIn('37 first-party source packages', overview)
        self.assertNotIn("| [brick-money]", overview)
        for required in ("brick/money:0.15.2", "Money::ofMinor", "RoundingMode", "AllocationMode", "SplitMode", "ServiceLifetime::Execution", "EVOLVE_BRICK_MONEY_CONSUMER_AUTOLOAD"):
            self.assertIn(required, guide)
        for required in ("Money::of(", "Money::ofMinor(", "allocate(", "split("):
            self.assertIn(required, fixture)
        for required in ("InstalledVersions", "CurrencyMismatchException", "RoundingNecessaryException", "ExecutionScopeClosed"):
            self.assertIn(required, validator)
    def test_monolog_optional_guide(self):
        config = (ROOT / "mkdocs.yml").read_text(encoding="utf-8")
        overview = (DOCS / "next/packages/overview.md").read_text(encoding="utf-8")
        guide = (DOCS / "next/packages/monolog.md").read_text(encoding="utf-8")
        fixture = ROOT.parent / "tools/fixtures/monolog-psr3-consumer.php"
        validator = ROOT.parent / "tools/validate-monolog-compatibility.php"
        self.assertEqual(1, config.count("next/packages/monolog.md"))
        self.assertIn("[Monolog PSR-3 compatibility](monolog.md)", overview)
        self.assertIn("optional upstream integrations", overview)
        self.assertNotIn("| [monolog]", overview)
        for required in ("monolog/monolog:^3.0", "psr/log:^3.0", "LoggerInterface", "ServiceLifetime::Execution", "LogCorrelationProvider", "structuredFields()", "registerResetParticipant", "EVOLVE_MONOLOG_CONSUMER_AUTOLOAD", "tools/validate-monolog-compatibility.php"):
            self.assertIn(required, guide)
        self.assertTrue(fixture.is_file())
        self.assertTrue(validator.is_file())
        self.assertIn("EVOLVE_MONOLOG_CONSUMER_AUTOLOAD", validator.read_text(encoding="utf-8"))

    def test_uuid_and_guzzle_optional_guides(self):
        config = (ROOT / "mkdocs.yml").read_text(encoding="utf-8")
        overview = (DOCS / "next/packages/overview.md").read_text(encoding="utf-8")
        for slug, package, variable in (
            ("ramsey-uuid", "ramsey/uuid:4.10.0", "EVOLVE_RAMSEY_UUID_CONSUMER_AUTOLOAD"),
            ("guzzle", "guzzlehttp/guzzle:8.2.0", "EVOLVE_GUZZLE_CONSUMER_AUTOLOAD"),
        ):
            guide = (DOCS / f"next/packages/{slug}.md").read_text(encoding="utf-8")
            fixture = ROOT.parent / f"tools/fixtures/{slug}-consumer.php"
            validator = ROOT.parent / f"tools/validate-{slug}-compatibility.php"
            self.assertEqual(1, config.count(f"next/packages/{slug}.md"))
            self.assertIn(f"({slug}.md)", overview)
            self.assertNotIn(f"| [{slug}]", overview)
            self.assertIn(package, guide)
            self.assertIn(variable, guide)
            self.assertTrue(fixture.is_file())
            self.assertIn(variable, validator.read_text(encoding="utf-8"))

    def test_oauth_oidc_jwt_optional_guide(self):
        overview = (DOCS / "next/packages/overview.md").read_text(encoding="utf-8")
        guide = DOCS / "next/packages/oauth-oidc-jwt.md"
        fixture = ROOT.parent / "tools/fixtures/oauth-oidc-jwt-consumer.php"
        validator = ROOT.parent / "tools/validate-oauth-oidc-jwt-compatibility.php"
        self.assertIn("[OAuth 2.0, OIDC and JWT compatibility](oauth-oidc-jwt.md)", overview)
        self.assertNotIn("| [oauth-oidc-jwt]", overview)
        self.assertTrue(guide.is_file())
        self.assertTrue(fixture.is_file())
        self.assertTrue(validator.is_file())
        text = guide.read_text(encoding="utf-8")
        for value in ("league/oauth2-client:2.10.0", "lcobucci/jwt:5.7.0", "facile-it/php-openid-client:1.0.0", "web-token/jwt-library:4.3.1", "EVOLVE_OAUTH_OIDC_JWT_CONSUMER_AUTOLOAD", "PKCE", "nonce", "issuer", "audience", "Keycloak", "not live"):
            self.assertIn(value, text)
    def test_relative_links(self):
        for page in DOCS.rglob("*.md"):
            text = page.read_text(encoding="utf-8")
            for target in re.findall(r"!?(?:\[[^\]]*\])\(([^)]+)\)", text):
                target = target.split("#", 1)[0]
                if not target or target.startswith(("https://", "http://", "mailto:")):
                    continue
                self.assertTrue((page.parent / target).exists(), f"{page}: {target}")

    def test_no_generated_source(self):
        for path in ("build", ".venv", ".docusaurus", "node_modules"):
            self.assertIn(path + "/", (ROOT / ".gitignore").read_text(encoding="utf-8"))
        self.assertFalse((ROOT / "package.json").exists())

if __name__ == "__main__":
    unittest.main()

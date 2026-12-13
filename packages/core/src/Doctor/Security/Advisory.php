<?php

declare(strict_types=1);

namespace Evolve\Core\Doctor\Security;

use InvalidArgumentException;

/** A caller supplied, local advisory statement; no retrieval is performed. */
final readonly class Advisory
{
    /** @var array<string, string> */
    public array $fixedVersionsByBranch;

    /** @var list<string> */
    public array $unaffectedBranches;

    /**
     * @param array<string, string> $fixedVersionsByBranch
     * @param list<string> $unaffectedBranches
     */
    public function __construct(
        public string $identifier,
        public string $kind,
        public string $component,
        public string $fixedVersion,
        public string $severity,
        public string $source,
        public string $date,
        public string $confidence,
        public string $remediation,
        public ?string $extension = null,
        public ?string $sapi = null,
        public ?string $api = null,
        array $fixedVersionsByBranch = [],
        array $unaffectedBranches = [],
    ) {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $identifier) !== 1
            || ! in_array($kind, ['php', 'extension', 'composer'], true)
            || preg_match('/\A[a-z0-9][a-z0-9._\/-]*\z/', $component) !== 1
            || ! self::validVersion($fixedVersion)
            || ! in_array($severity, ['low', 'medium', 'high', 'critical'], true)
            || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $source) !== 1
            || ! self::validDate($date)
            || ! in_array($confidence, ['confirmed', 'probable', 'limited'], true)
            || trim($remediation) === ''
            || ($extension !== null && preg_match('/\A[a-z0-9_.-]+\z/', $extension) !== 1)
            || ($sapi !== null && preg_match('/\A[a-z0-9_-]+\z/', $sapi) !== 1)
            || ($api !== null && preg_match('/\A[a-z0-9_.-]+\z/', $api) !== 1)
        ) {
            throw new InvalidArgumentException('Malformed security advisory evidence.');
        }

        $primaryBranch = self::branch($fixedVersion);
        $covered = [$primaryBranch => $fixedVersion];
        foreach ($fixedVersionsByBranch as $branch => $fix) {
            if (! self::validBranch($branch) || ! self::validVersion($fix)
                || self::branch($fix) !== $branch || isset($covered[$branch])) {
                throw new InvalidArgumentException('Contradictory branch-specific advisory fixes.');
            }
            $covered[$branch] = $fix;
        }
        foreach ($unaffectedBranches as $branch) {
            if (! self::validBranch($branch) || isset($covered[$branch])) {
                throw new InvalidArgumentException('Contradictory unaffected advisory branch.');
            }
        }
        if (count(array_unique($unaffectedBranches)) !== count($unaffectedBranches)) {
            throw new InvalidArgumentException('Duplicate unaffected advisory branch.');
        }

        $this->fixedVersionsByBranch = $covered;
        $this->unaffectedBranches = $unaffectedBranches;
    }

    public static function branch(string $version): string
    {
        return implode('.', array_slice(explode('.', $version), 0, 2));
    }

    public static function validBranch(string $branch): bool
    {
        return preg_match('/\A(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\z/', $branch) === 1;
    }

    public static function validVersion(string $version): bool
    {
        return preg_match('/\A(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\z/', $version) === 1;
    }

    private static function validDate(string $date): bool
    {
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) !== 1) {
            return false;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $date));

        return checkdate($month, $day, $year);
    }
}

<?php

declare(strict_types=1);

namespace Evolve\Core\Doctor\Security;

use Evolve\Core\Doctor\DoctorReport;
use InvalidArgumentException;

/** Serializes an explicitly composed security-only Doctor report. */
final class ReportJson
{
    public static function encode(DoctorReport $report): string
    {
        $findings = [];
        $incomplete = $report->findings() === [];
        foreach ($report->findings() as $finding) {
            if ($finding->classification() === null || ! str_starts_with($finding->identifier(), 'security.')
                || $finding->evidence() === null || $finding->assessedTarget() === null) {
                throw new InvalidArgumentException('Security JSON reports require only classified security findings.');
            }

            $classification = $finding->classification();
            if (in_array($classification, [Classification::Unknown, Classification::ConditionalExposure], true)) {
                $incomplete = true;
            }

            $advisory = $finding->advisory();
            $evidence = $finding->evidence();
            $observedComponent = $evidence->kind === 'php' ? 'php' : $evidence->component;
            if ($advisory !== null && $advisory->kind === 'extension' && $evidence->kind === 'php' && array_key_exists($advisory->component, $evidence->extensions)) {
                $observedComponent = $advisory->component;
            }
            $assessedComponent = $advisory === null ? $observedComponent : $advisory->component;
            $observedVersion = match (true) {
                $advisory === null => $evidence->version,
                $advisory->kind === 'extension' && $evidence->kind === 'php' => $evidence->extensions[$advisory->component] ?? null,
                $advisory->kind !== $evidence->kind || $advisory->component !== $observedComponent => null,
                default => $evidence->version,
            };

            $findings[] = [
                'identifier' => $finding->identifier(),
                'status' => $finding->status()->value,
                'classification' => $classification->value,
                'message' => $finding->message(),
                'remediation' => $finding->remediation(),
                'target' => $finding->assessedTarget(),
                'component' => $assessedComponent,
                'advisory' => $advisory === null ? null : [
                    'source' => $advisory->source,
                    'date' => $advisory->date,
                    'severity' => $advisory->severity,
                    'confidence' => $advisory->confidence,
                ],
                'evidence' => [
                    'source' => $evidence->observationSource ?? 'caller-supplied',
                    'verified' => $evidence->observationVerified,
                    'context' => $evidence->context,
                    'sapi' => $evidence->sapi,
                    'observation_date' => $evidence->observationDate,
                    'component' => $observedComponent,
                    'observed_version' => $observedVersion,
                    'php_version' => $evidence->kind === 'extension' ? $evidence->phpVersion : ($evidence->kind === 'php' ? $evidence->version : null),
                    'extension_inventory_complete' => $evidence->extensionInventoryComplete,
                    'scope' => $evidence->kind === 'composer' ? 'locked_dependency' : 'runtime',
                    'installed_assessed' => false,
                    'backport_verified' => $finding->backportAccepted(),
                    'backport_reference' => $finding->backportAccepted() ? $evidence->backportVerificationReference : null,
                ],
            ];
        }

        return json_encode([
            'schema_version' => 1,
            'successful' => $report->successful(),
            'security_assessment' => $incomplete ? 'incomplete' : 'bounded',
            'security_certified' => false,
            'findings' => $findings,
        ], JSON_THROW_ON_ERROR);
    }
}

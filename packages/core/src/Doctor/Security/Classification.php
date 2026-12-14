<?php

declare(strict_types=1);

namespace Evolve\Core\Doctor\Security;

enum Classification: string
{
    case Vulnerable = 'vulnerable';
    case Patched = 'patched';
    case EndOfLife = 'end_of_life';
    case ConditionalExposure = 'conditional_exposure';
    case NotApplicable = 'not_applicable';
    case Unknown = 'unknown';
}

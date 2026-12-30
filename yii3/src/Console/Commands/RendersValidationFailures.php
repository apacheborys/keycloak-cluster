<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Keycloak\Validation\InputValidationFailed;
use Symfony\Component\Console\Style\SymfonyStyle;

trait RendersValidationFailures
{
    /**
     * @return list<string>
     */
    private function formatValidationViolations(InputValidationFailed $exception): array
    {
        return $exception->getViolations();
    }

    private function renderValidationFailure(
        SymfonyStyle $io,
        InputValidationFailed $exception,
        string $headline,
    ): void {
        $io->error($headline);
        foreach ($this->formatValidationViolations($exception) as $violationMessage) {
            $io->writeln('  - ' . $violationMessage);
        }
    }
}

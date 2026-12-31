<?php

declare(strict_types=1);

namespace App\Payments\Console;

use App\Payments\ReadModel\PilotFigures;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:payments:figures', description: 'How many renewals are paid quickly and credited without the teacher (counts only)')]
final class PilotFiguresCommand
{
    public function __construct(
        private readonly PilotFigures $figures,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $f = $this->figures->current();
        $io->definitionList(
            ['Teachers with payments on' => $f['teachers']],
            [\sprintf('Renewals paid within %d days of the code', PilotFigures::QUICK_DAYS) => self::share($f['quick'], $f['codes'])],
            ['Payments credited without the teacher' => self::share($f['automatic'], $f['automatic'] + $f['by_teacher'] + $f['waiting'])],
            ['Payments waiting for the teacher' => $f['waiting']],
            ['Credits taken back (check each for a wrong credit)' => $f['undone']],
        );

        return Command::SUCCESS;
    }

    private static function share(int $part, int $all): string
    {
        return 0 === $all ? 'none yet' : \sprintf('%d of %d (%.1f %%)', $part, $all, 100 * $part / $all);
    }
}

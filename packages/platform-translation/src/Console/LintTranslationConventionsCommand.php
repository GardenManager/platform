<?php

declare(strict_types=1);

namespace GardenManager\Platform\Translation\Console;

use GardenManager\Platform\Translation\Lint\TranslationLinter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Translation\Extractor\ExtractorInterface;
use Twig\Environment;

#[AsCommand(name: self::NAME, description: self::DESCRIPTION)]
final class LintTranslationConventionsCommand extends Command
{
    public const string NAME = 'lint:translation-conventions';
    public const string DESCRIPTION = 'Checks the catalogues, the translation keys of the templates and the PHP code, and the text the templates show without a translation';

    public function __construct(
        private readonly Environment $twig,
        private readonly ExtractorInterface $extractor,
        private readonly string $projectDirectory,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $findings = new TranslationLinter($this->twig, $this->extractor)->lint($this->projectDirectory);
        foreach ($findings as $finding) {
            $output->writeln(OutputFormatter::escape((string) $finding));
        }
        if ([] !== $findings) {
            $output->writeln(sprintf('%d breach(es) of the translation conventions', count($findings)));

            return Command::FAILURE;
        }
        $output->writeln('The translations follow the conventions.');

        return Command::SUCCESS;
    }
}

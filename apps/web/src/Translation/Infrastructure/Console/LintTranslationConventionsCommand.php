<?php

declare(strict_types=1);

namespace GardenManager\Web\Translation\Infrastructure\Console;

use GardenManager\Web\Translation\Infrastructure\Lint\TranslationLinter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\Translation\Extractor\ExtractorInterface;
use Twig\Environment;

#[AsCommand(
    name: 'lint:translation-conventions',
    description: 'Checks the catalogues, the translation keys of the templates and the PHP code, and the text the templates show without a translation',
)]
#[When(env: 'dev')]
#[When(env: 'test')]
final class LintTranslationConventionsCommand extends Command
{
    public function __construct(
        private readonly Environment $twig,
        #[Autowire(service: 'translation.extractor')]
        private readonly ExtractorInterface $extractor,
        #[Autowire(param: 'kernel.project_dir')]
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

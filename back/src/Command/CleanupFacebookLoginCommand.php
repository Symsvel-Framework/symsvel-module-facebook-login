<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymSvel\Module\FacebookLogin\Maintenance\FacebookCleanup;

#[AsCommand(name: 'symsvel:facebook-login:cleanup')]
final class CleanupFacebookLoginCommand extends Command
{
    public function __construct(
        private readonly FacebookCleanup $cleanup,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription($this->translator->trans('cleanup.description', [], 'facebook_login'))
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED,
                $this->translator->trans('cleanup.batch', [], 'facebook_login'), '100')
            ->addOption('locale', null, InputOption::VALUE_REQUIRED,
                $this->translator->trans('cleanup.locale', [], 'facebook_login'), 'en');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $language = $input->getOption('locale');
        $locale = is_string($language) && preg_match('/^fr(?:[-_][a-z]{2})?$/iD', $language) ? 'fr' : 'en';
        $size = $input->getOption('batch-size');
        if (!is_string($size) || !preg_match('/^[1-9][0-9]{0,3}$/D', $size) || (int) $size > 1000) {
            $output->writeln('<error>'.$this->translator->trans('cleanup.invalid_batch', [], 'facebook_login', $locale).'</error>');
            return Command::INVALID;
        }
        try {
            $counts = $this->cleanup->run(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), (int) $size);
            $output->writeln($this->translator->trans('cleanup.result', [
                '%attempts%' => $counts['attempts'],
                '%receipts%' => $counts['receipts'],
                '%fences%' => $counts['fences'],
            ], 'facebook_login', $locale));
            if (max($counts) === (int) $size) {
                $output->writeln($this->translator->trans('cleanup.more', [], 'facebook_login', $locale));
            }
            return Command::SUCCESS;
        } catch (\Throwable) {
            // Never disclose a database error, query, digest or provider credentials.
            $output->writeln('<error>'.$this->translator->trans('cleanup.failed', [], 'facebook_login', $locale).'</error>');
            return Command::FAILURE;
        }
    }
}

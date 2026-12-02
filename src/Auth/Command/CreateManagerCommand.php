<?php

declare(strict_types=1);

namespace App\Auth\Command;

use App\Auth\DTO\AccountDetailsInput;
use App\Auth\DTO\CreateManagerInput;
use App\Auth\Exception\IdentityConflict;
use App\Auth\Exception\InvalidIdentityInput;
use App\Auth\Service\ManagerBootstrapService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:create-manager', description: 'Créer le premier responsable de cette installation.')]
final class CreateManagerCommand extends Command
{
    public function __construct(private readonly ManagerBootstrapService $bootstrap)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'Adresse e-mail du responsable.')
            ->addOption('first-name', null, InputOption::VALUE_REQUIRED, 'Prénom.')
            ->addOption('last-name', null, InputOption::VALUE_REQUIRED, 'Nom.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$input->isInteractive()) {
            $io->error('Une saisie interactive sécurisée est nécessaire.');

            return Command::INVALID;
        }
        try {
            $password = $this->hiddenPassword($input, $output, 'Mot de passe (12 caractères minimum) : ');
            $confirmation = $this->hiddenPassword($input, $output, 'Confirmez le mot de passe : ');
            $this->bootstrap->create(new CreateManagerInput(
                (string) $input->getArgument('email'),
                new AccountDetailsInput((string) $input->getOption('first-name'), (string) $input->getOption('last-name'), $password, $confirmation),
            ));
        } catch (InvalidIdentityInput $error) {
            $io->error(array_values($error->errors));

            return Command::INVALID;
        } catch (IdentityConflict $error) {
            $io->error($error->getMessage());

            return Command::FAILURE;
        } catch (RuntimeException) {
            $io->error('Saisie sécurisée impossible. Utilisez un terminal interactif.');

            return Command::INVALID;
        } finally {
            unset($password, $confirmation);
        }

        $io->success('Premier responsable créé.');

        return Command::SUCCESS;
    }

    private function hiddenPassword(InputInterface $input, OutputInterface $output, string $prompt): string
    {
        $question = (new Question($prompt))->setHidden(true)->setHiddenFallback(false)->setTrimmable(false);
        $value = $this->getHelper('question')->ask($input, $output, $question);

        // Discard the terminal's line delimiter while preserving intentional password spaces.
        return is_string($value) ? rtrim($value, "\r\n") : '';
    }
}

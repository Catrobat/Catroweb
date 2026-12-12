<?php

declare(strict_types=1);

namespace App\System\Commands;

use App\Security\DefaultSecretsCheck;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'catrobat:check:secrets', description: 'Reject development secrets before activating a release.')]
class CheckSecretsCommand extends Command
{
  public function __construct(private readonly DefaultSecretsCheck $check)
  {
    parent::__construct();
  }

  #[\Override]
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $names = $this->check->insecureNames();
    if ([] === $names) {
      return Command::SUCCESS;
    }

    $output->writeln('<error>Override development defaults before deployment: '.implode(', ', $names).'</error>');

    return Command::FAILURE;
  }
}
